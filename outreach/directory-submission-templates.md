# Directory & Catalog Outreach Templates

Use these concise submission notes when contacting TRON Energy comparison sites, developer directories, or awesome-tron lists.

---

## 1. Platform Listing Update (e.g., TronGuides / TRON Energy Aggregators)

**Subject:** Add RentSun (rentsun.org) — Automated TRON Energy API with live public `/prices` JSON & Multicall3 batch estimator

Hi,

Could you include **RentSun** (`https://rentsun.org/`) in your TRON Energy rental comparison list?

Quick technical facts for verification:
- **Duration & Range:** 1-hour (`1H`) rentals, `10,000` to `3,000,000` Energy per order, non-custodial prepaid TRX balance with integer SUN accounting (`1 TRX = 1,000,000 SUN`).
- **Live Unauthenticated Price Feed:** `https://rentsun.org/prices` returns current 65k / 131k 1H SUN rates, `updated_at`/`expires_at`, TRX/USD rate, and cached TRON `network_energy_fee_sun` (so trackers can pull live quotes without an account).
- **Developer / B2B API:**
  - Interactive docs: `https://rentsun.org/api/docs`
  - OpenAPI 3.1: `https://rentsun.org/openapi.json`
  - Batch estimator (`POST /api/v1/estimate/batch`, `1–200` USDT TRC-20 payouts via Multicall3 with dynamic `usdt_energy_factor`)
  - Safe ordering: `max_price_trx` ceiling, `Idempotency-Key` recovery, 60-second confirmation deadline (`order_confirmation_timeout` auto-release).
- **Examples Repo:** `https://github.com/RentSun/tron-energy-api-examples`

Best regards,
RentSun Team (`dev@rentsun.org`)

---

## 2. Awesome-TRON / Developer Tooling PR Description

**Title:** Add RentSun TRON Energy Rental API & Multicall3 batch payout estimator

Adds [RentSun](https://rentsun.org/) (`https://rentsun.org/api/docs`) and its official examples repository (`https://github.com/RentSun/tron-energy-api-examples`):
- OpenAPI 3.1 spec (`https://rentsun.org/openapi.json`) & LLM Markdown reference (`https://rentsun.org/docs/api.md`, `https://rentsun.org/llms.txt`)
- `POST /api/v1/estimate/batch`: estimates `1–200` USDT TRC-20 transfers via Multicall3 and splits deficits into order chunks
- Zero-auth public reference rates (`https://rentsun.org/prices`)
