# Exact TRON Energy Sizing for 200 USDT TRC-20 Payouts with Multicall3 and Dynamic `energy_factor`

Estimating Energy before broadcasting a batch of USDT (TRC-20) payouts on TRON is trickier than multiplying `65,000 * N`. Each transfer's actual Energy consumption depends on three live chain facts:

1. **Whether the recipient already holds USDT:** writing a non-zero USDT balance into an uninitialized TRC-20 storage slot roughly doubles Energy cost compared to updating an existing slot.
2. **TRON's dynamic contract `energy_factor`:** USDT's contract (`TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t`) carries a live `contract_state.energy_factor` scaled by `10,000` (for example `34,000` on mainnet).
3. **Sequential state transitions inside a batch:** if your payout batch sends twice to an address that starts with `0 USDT`, the **first** transfer initializes storage (empty tier) and the **second** transfer in the same run updates an already-initialized slot (funded tier).

## The Exact Mainnet Formula

Using current TRON USDT contract parameters:

- Funded recipient base: `14,650` Energy
- Empty (`0 USDT`) recipient base: `29,650` Energy
- Applied formula:

```text
energy = base + floor(base * usdt_energy_factor / 10_000)
```

With `usdt_energy_factor = 34,000`:

- Funded transfer: `14,650 + floor(14,650 * 34,000 / 10,000) = 64,460` Energy
- Empty transfer: `29,650 + floor(29,650 * 34,000 / 10,000) = 130,460` Energy
- Bandwidth per standard TRC-20 transfer: `346` bytes

## Why Multicall3 Beats Naive Per-Recipient RPC Loops

Checking 200 addresses individually via `triggerconstantcontract` consumes 200 serial RPC calls and frequently hits node rate limits. Instead, calling `Multicall3` (`TEazPvZwDjDtFeJupyo7QunvnrnUjPH8ED`, `aggregate3`) on USDT `balanceOf(address)` lets you batch **50 unique recipients per RPC call**, while keeping per-call gas/time well below TronGrid's `OutOfTimeException` threshold observed at ~100 calls.

Verified against TRON mainnet across 10 diverse activated/unactivated and funded/empty addresses, `Multicall3` `balanceOf` tier classification + the formula above matched individual `triggerconstantcontract` simulations `10/10` (`diff = 0`).

## Single-Request Batch Sizing via RentSun API

Instead of maintaining your own TronGrid ABI encoder and chunking logic, `POST /api/v1/estimate/batch` on [RentSun](https://rentsun.org/api/docs) runs the full check for `1..200` payouts in one authenticated call:

```bash
curl -X POST 'https://api.rentsun.org/api/v1/estimate/batch' \
  -H "Authorization: Bearer $RENTSUN_API_KEY" \
  -H 'Accept: application/json' \
  -H 'Content-Type: application/json' \
  --data '{"sender":"YOUR_TRON_SENDER_ADDRESS","recipients":["TRON_RECIPIENT_1","TRON_RECIPIENT_2","TRON_RECIPIENT_1"]}'
```

Compact summary response (add `"include_items": true` if you also want per-transfer `items`):

```json
{
  "data": {
    "sender": "YOUR_TRON_SENDER_ADDRESS",
    "transfers_count": 3,
    "unique_recipients_count": 2,
    "funded_transfers_count": 2,
    "empty_transfers_count": 1,
    "energy_required_total": 259380,
    "energy_available": 12000,
    "energy_deficit_total": 247380,
    "max_order_energy": 3000000,
    "recommended_energy_chunks": [247380],
    "energy_burn_sun": 24738000,
    "network_energy_fee_sun": 100,
    "usdt_energy_factor": 34000,
    "bandwidth_required_total": 1038,
    "bandwidth_available": 600
  }
}
```

## Production-Safe Rental Execution Pattern

Once you have `recommended_energy_chunks` (`10,000..3,000,000` Energy each):

1. Fetch exact quote cost per chunk with `GET /price?energy=<chunk>&period=1H&address=<sender>` and derive `max_price_trx` strictly from integer `data.total_price` (`1 TRX = 1,000,000 SUN`), never from floor-divided `data.price * energy_amount`.
2. Persist `Idempotency-Key` and the exact JSON payload before sending `POST /orders`.
3. Retry **only** transport timeouts, HTTP `429` (`Retry-After`), `5xx`, or `409 request_in_progress` with the **identical** `Idempotency-Key` and payload.
4. Poll `GET /orders/{id}` until terminal (`delivered`, `released`, or `rejected`; unconfirmed holds release cleanly after the 60-second deadline as `order_confirmation_timeout`).

Full working scripts (`cURL`, `Node.js`, `Python`, `PHP`, `Rust`) and the OpenAPI 3.1 schema are available in [RentSun/tron-energy-api-examples](https://github.com/RentSun/tron-energy-api-examples) and at [rentsun.org/api/docs](https://rentsun.org/api/docs).
