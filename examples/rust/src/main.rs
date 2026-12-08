use reqwest::{header, redirect::Policy, Client, Method};
use serde::Serialize;
use serde_json::Value;
use std::{env, time::Duration};
use tokio::time::sleep;
use uuid::Uuid;

const API_BASE: &str = "https://api.rentsun.org/api/v1";

#[derive(Serialize)]
struct BatchRequest<'a> {
    sender: &'a str,
    recipients: &'a [String],
}

#[derive(Serialize)]
struct OrderRequest<'a> {
    address: &'a str,
    energy: u64,
    period: &'a str,
    max_price_trx: &'a str,
}

fn is_json_content_type(headers: &header::HeaderMap) -> bool {
    let Some(ct) = headers.get(header::CONTENT_TYPE).and_then(|v| v.to_str().ok()) else {
        return false;
    };
    let mime = ct.split(';').next().unwrap_or("").trim().to_ascii_lowercase();
    let Some((_, subtype)) = mime.split_once('/') else {
        return false;
    };
    subtype == "json" || subtype.ends_with("+json")
}

async fn send_json<T: Serialize>(
    client: &Client,
    method: Method,
    url: &str,
    api_key: &str,
    idem_key: Option<&str>,
    body: Option<&T>,
) -> Result<(u16, Option<u64>, Value), (bool, String)> {
    let mut req = client
        .request(method, url)
        .bearer_auth(api_key)
        .header(header::ACCEPT, "application/json");
    if let Some(k) = idem_key {
        req = req.header("Idempotency-Key", k);
    }
    if let Some(payload) = body {
        req = req.json(payload);
    }

    let resp = req.send().await.map_err(|e| {
        let retryable = !e.is_builder();
        (retryable, format!("transport error: {e}"))
    })?;

    let status = resp.status().as_u16();
    if (300..400).contains(&status) {
        return Err((false, format!("unexpected redirect HTTP {status}")));
    }
    let retry_after = resp
        .headers()
        .get(header::RETRY_AFTER)
        .and_then(|v| v.to_str().ok())
        .and_then(|s| s.trim().parse::<u64>().ok());
    let json_mime = is_json_content_type(resp.headers());

    let bytes = resp.bytes().await.map_err(|e| (true, format!("body read error: {e}")))?;
    if !json_mime {
        let preview = String::from_utf8_lossy(&bytes[..bytes.len().min(200)]);
        return Err((false, format!("non-JSON HTTP {status}: {preview}")));
    }

    let val: Value = serde_json::from_slice(&bytes).map_err(|e| {
        let retryable = e.is_eof();
        (retryable, format!("JSON parse error: {e}"))
    })?;
    Ok((status, retry_after, val))
}

#[tokio::main]
async fn main() -> Result<(), Box<dyn std::error::Error>> {
    let api_key = env::var("RENTSUN_API_KEY")?;
    let sender = env::var("TRON_SENDER_ADDRESS")?;
    let recipients: Vec<String> = env::var("TRON_RECIPIENTS")
        .unwrap_or_default()
        .split(',')
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty())
        .collect();

    let client = Client::builder()
        .redirect(Policy::none())
        .connect_timeout(Duration::from_secs(5))
        .timeout(Duration::from_secs(20))
        .build()?;

    let chunks: Vec<u64> = if recipients.is_empty() {
        vec![env::var("ENERGY_AMOUNT").ok().and_then(|s| s.parse().ok()).unwrap_or(65_000)]
    } else {
        let req = BatchRequest { sender: &sender, recipients: &recipients };
        let (st, _, val) = send_json(&client, Method::POST, &format!("{API_BASE}/estimate/batch"), &api_key, None, Some(&req))
            .await
            .map_err(|(_, m)| m)?;
        if st != 200 {
            return Err(format!("batch estimate HTTP {st}: {val}").into());
        }
        println!("Batch summary: {}", val["data"]);
        val["data"]["recommended_energy_chunks"]
            .as_array()
            .ok_or("missing recommended_energy_chunks")?
            .iter()
            .filter_map(|v| v.as_u64())
            .collect()
    };

    if chunks.is_empty() {
        println!("Sender already has enough Energy; no rental needed.");
        return Ok(());
    }

    for energy in chunks {
        let quote_url = format!("{API_BASE}/price?energy={energy}&period=1H&address={sender}");
        let (q_st, _, quote) = send_json::<()>(&client, Method::GET, &quote_url, &api_key, None, None)
            .await
            .map_err(|(_, m)| m)?;
        if q_st != 200 {
            return Err(format!("quote HTTP {q_st}: {quote}").into());
        }
        let total_sun = quote["data"]["total_price"].as_u64().ok_or("missing total_price")?;
        let max_price_trx = format!("{}.{:06}", total_sun / 1_000_000, total_sun % 1_000_000);

        // Persist idempotency_key + exact payload durably BEFORE POST /orders
        let idem_key = format!("rentsun-{}", Uuid::new_v4());
        let saved_payload = OrderRequest {
            address: &sender,
            energy,
            period: "1H",
            max_price_trx: &max_price_trx,
        };

        let mut order_id = String::new();
        for attempt in 0..5u32 {
            match send_json(&client, Method::POST, &format!("{API_BASE}/orders"), &api_key, Some(&idem_key), Some(&saved_payload)).await {
                Ok((st, _, val)) if st == 200 || st == 202 => {
                    order_id = val["data"]["id"].as_str().ok_or("missing order id")?.to_string();
                    break;
                }
                Ok((st, retry_after, val)) => {
                    let code = val["error"]["code"].as_str().unwrap_or("");
                    let retryable = st == 429 || st >= 500 || (st == 409 && code == "request_in_progress");
                    if !retryable || attempt == 4 {
                        return Err(format!("order rejected HTTP {st}: {val}").into());
                    }
                    let wait = retry_after.map(|s| s.clamp(1, 30)).unwrap_or_else(|| (1u64 << attempt).min(16));
                    sleep(Duration::from_secs(wait)).await;
                }
                Err((true, _)) if attempt < 4 => {
                    sleep(Duration::from_secs((1u64 << attempt).min(16))).await;
                }
                Err((_, msg)) => return Err(msg.into()),
            }
        }

        for _ in 0..25 {
            let poll_url = format!("{API_BASE}/orders/{order_id}");
            if let Ok((200, _, val)) = send_json::<()>(&client, Method::GET, &poll_url, &api_key, None, None).await {
                if let Some(state) = val["data"]["status"].as_str() {
                    if matches!(state, "delivered" | "released" | "rejected") {
                        println!("Terminal order: {}", val["data"]);
                        break;
                    }
                }
            }
            sleep(Duration::from_secs(4)).await;
        }
    }

    Ok(())
}
