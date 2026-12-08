import os
import sys
import time
import uuid
import requests

API_BASE = "https://api.rentsun.org/api/v1"


def parse_json_response(resp: requests.Response) -> dict:
    ct = resp.headers.get("Content-Type", "").split(";", 1)[0].strip().lower()
    subtype = ct.split("/", 1)[1] if "/" in ct else ""
    if subtype != "json" and not subtype.endswith("+json"):
        raise RuntimeError(f"Non-JSON HTTP {resp.status_code} ({ct}): {resp.text[:200]}")
    return resp.json()


def is_retryable(status: int | None, payload: dict | None) -> bool:
    if status is None:
        return True
    if status == 429 or status >= 500:
        return True
    if status == 409 and (payload or {}).get("error", {}).get("code") == "request_in_progress":
        return True
    return False


def backoff_seconds(resp: requests.Response | None, attempt: int) -> float:
    if resp is not None:
        ra = resp.headers.get("Retry-After", "").strip()
        if ra.isdigit():
            return float(min(30, max(1, int(ra))))
    return float(min(16, 2 ** attempt))


def estimate_chunks(session: requests.Session, sender: str, recipients: list[str]) -> list[int]:
    if not recipients:
        return [int(os.environ.get("ENERGY_AMOUNT", "65000"))]
    resp = session.post(
        f"{API_BASE}/estimate/batch",
        json={"sender": sender, "recipients": recipients},
        timeout=15,
        allow_redirects=False,
    )
    data = parse_json_response(resp)
    if resp.status_code != 200:
        raise RuntimeError(f"Batch estimate failed HTTP {resp.status_code}: {data}")
    print("Batch summary:", data["data"])
    return list(data["data"]["recommended_energy_chunks"])


def rent_energy(session: requests.Session, sender: str, energy: int) -> dict:
    quote_resp = session.get(
        f"{API_BASE}/price",
        params={"energy": energy, "period": "1H", "address": sender},
        timeout=15,
        allow_redirects=False,
    )
    quote_json = parse_json_response(quote_resp)
    if quote_resp.status_code != 200:
        raise RuntimeError(f"Quote failed HTTP {quote_resp.status_code}: {quote_json}")

    total_sun = int(quote_json["data"]["total_price"])
    max_price_trx = f"{total_sun // 1_000_000}.{total_sun % 1_000_000:06d}"

    # Persist idempotency_key + exact saved_payload durably BEFORE POST /orders
    idempotency_key = f"rentsun-{uuid.uuid4()}"
    saved_payload = {
        "address": sender,
        "energy": energy,
        "period": "1H",
        "max_price_trx": max_price_trx,
    }

    order = None
    for attempt in range(5):
        try:
            resp = session.post(
                f"{API_BASE}/orders",
                headers={"Idempotency-Key": idempotency_key},
                json=saved_payload,
                timeout=20,
                allow_redirects=False,
            )
            body = parse_json_response(resp)
            if resp.status_code in (200, 202):
                order = body["data"]
                break
            if not is_retryable(resp.status_code, body) or attempt == 4:
                raise RuntimeError(f"Order rejected HTTP {resp.status_code}: {body}")
            time.sleep(backoff_seconds(resp, attempt))
        except requests.RequestException:
            if attempt == 4:
                raise
            time.sleep(backoff_seconds(None, attempt))

    assert order is not None
    for _ in range(25):
        poll = session.get(f"{API_BASE}/orders/{order['id']}", timeout=15, allow_redirects=False)
        body = parse_json_response(poll)
        if poll.status_code == 200:
            state = body["data"]["status"]
            if state in ("delivered", "released", "rejected"):
                return body["data"]
        time.sleep(4)

    raise TimeoutError(f"Order {order['id']} still pending; keep polling the same ID")


def main() -> int:
    api_key = os.environ["RENTSUN_API_KEY"]
    sender = os.environ["TRON_SENDER_ADDRESS"]
    recipients = [r.strip() for r in os.environ.get("TRON_RECIPIENTS", "").split(",") if r.strip()]

    session = requests.Session()
    session.headers.update({"Authorization": f"Bearer {api_key}", "Accept": "application/json"})

    chunks = estimate_chunks(session, sender, recipients)
    if not chunks:
        print("Sender already holds enough Energy; no rental needed.")
        return 0

    for chunk_energy in chunks:
        result = rent_energy(session, sender, chunk_energy)
        print("Terminal order:", result)
    return 0


if __name__ == "__main__":
    sys.exit(main())
