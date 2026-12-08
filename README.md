# RentSun TRON Energy API Examples & Spec

Production-ready integration examples, OpenAPI 3.1 contract, and technical guides for renting 1-hour TRON Energy (`10,000..3,000,000` Energy) for USDT (TRC-20) transfers on [RentSun](https://rentsun.org/).

## Key Documentation Links

- **Website & Fee Calculator:** https://rentsun.org/ (`https://rentsun.org/usdt-trc20-fee-calculator`)
- **Interactive REST API v1 Docs:** https://rentsun.org/api/docs
- **OpenAPI 3.1 Schema:** https://rentsun.org/openapi.json (mirrored in [`openapi/openapi.json`](openapi/openapi.json))
- **Markdown API Reference (LLM-friendly):** https://rentsun.org/docs/api.md
- **Public Reference Prices JSON (no auth):** https://rentsun.org/prices
- **AI Discovery Files:** https://rentsun.org/llms.txt and https://rentsun.org/llms-full.txt

## Core REST API v1 Endpoints

Authenticated Base URL: `https://api.rentsun.org/api/v1` (`Authorization: Bearer rs_YOUR_API_KEY`).

All monetary amounts and prices use exact integer `SUN` (`1 TRX = 1,000,000 SUN`). Energy must be delegated to the TRON Base58Check address (`T...`, 34 chars) **sending** the USDT transfer (`YOUR_TRON_SENDER_ADDRESS`).

| Method | Path | Auth | Purpose |
| --- | --- | --- | --- |
| `POST` | `/estimate/batch` | Bearer API key | Estimate 1–200 USDT TRC-20 transfers from one sender via Multicall3 (`50` unique recipients/call), applying TRON dynamic `usdt_energy_factor` and splitting deficit into `recommended_energy_chunks` (`10,000..3,000,000`). Compact summary by default; pass `"include_items": true` for per-transfer breakdown. |
| `GET` | `/price?energy=65000&period=1H&address=...` | Bearer API key | Quote exact integer `data.total_price` in SUN (optional `address` reflects activation). |
| `GET` | `https://rentsun.org/prices` | Public (no auth) | Cached 1-hour reference rates for `65,000` and `131,000` Energy, TRX/USD rate, and cached TRON `network_energy_fee_sun`. |
| `GET` | `/balance` | Bearer API key | Spendable TRX `balance_sun`, `held_sun`, and `deposit_addresses`. |
| `POST` | `/orders` | Bearer API key | Create an idempotent 1-hour Energy order (`Idempotency-Key`, `max_price_trx`). Returns HTTP `202` when queued/pending or `200` on terminal replay. |
| `GET` | `/orders/{id}` | Bearer API key | Poll single order status (`queued`, `pending`, `delivered`, `released`, `rejected`). Confirmation deadline is 60s from acceptance (`order_confirmation_timeout`). |
| `GET` | `/orders?page=1` | Bearer API key | List customer orders (newest first, 20 per page). |

> **Prerequisite:** Before placing orders, create an account on [rentsun.org](https://rentsun.org/), verify email, accept legal terms in the dashboard, fund your deposit address, and generate an API key.

## Safe Order Flow

1. **Optional batch sizing:** Call `POST /estimate/batch` for 1–200 USDT payouts to get `energy_deficit_total` and `recommended_energy_chunks`.
2. **Exact quote:** Call `GET /price?energy=<amount>&period=1H&address=<sender>` and derive `max_price_trx` directly from `data.total_price` (`(total_price / 1_000_000).toFixed(6)`), **never** from `price * energy_amount`.
3. **Persist draft first:** Save `idempotency_key` and the exact JSON request payload durably **before** sending `POST /orders`.
4. **Submit & retry safely:** On network timeout, HTTP `429` (respect `Retry-After`), `5xx`, or `409 request_in_progress`, retry with the **exact same** `Idempotency-Key` and payload. Never mint a new `Idempotency-Key` while an order is `queued` or `pending`, and never retry permanent `4xx` errors (`401`, `402`, `403`, `409 idempotency_conflict`, `409 price_exceeds_limit`, `422`).
5. **Poll until terminal:** Poll `GET /orders/{id}` until `delivered`, `released`, or `rejected`. Wait for `delivered` (and sufficient Bandwidth) before broadcasting USDT.

## Running the Examples

Set environment variables cleanly in your shell (never commit real keys):

```bash
export RENTSUN_API_KEY="rs_YOUR_API_KEY"
export TRON_SENDER_ADDRESS="YOUR_TRON_SENDER_ADDRESS"
export TRON_RECIPIENT_1="TRON_RECIPIENT_1"
export TRON_RECIPIENT_2="TRON_RECIPIENT_2"
```

### cURL
```bash
./examples/curl/01-public-prices.sh
./examples/curl/02-estimate-batch.sh
# Edit ENERGY_AMOUNT or let script derive max_price_trx safely:
./examples/curl/03-quote-order-poll.sh
```

### Node.js (20+, zero dependencies)
```bash
node examples/node/payout-flow.mjs
```

### Python (3.10+)
```bash
pip install -r examples/python/requirements.txt
python3 examples/python/payout_flow.py
```

### PHP (8.2+ with `ext-curl`)
```bash
php examples/php/payout_flow.php
```

### Rust (`tokio` + `reqwest` 0.13)
```bash
cd examples/rust
cargo run --release
```

## Guides & Technical Articles

- [Exact TRON Energy Sizing for 200 USDT TRC-20 Payouts with Multicall3 (EN)](articles/tron-energy-batch-estimation-en.md)
- [Точный расчёт TRON Energy для массовых выплат USDT TRC-20 через Multicall3 (RU)](articles/tron-energy-batch-estimation-ru.md)
- [Directory & Catalog Outreach Templates](outreach/directory-submission-templates.md)
