#!/usr/bin/env bash
set -euo pipefail

: "${RENTSUN_API_KEY:?Set RENTSUN_API_KEY=rs_...}"
SENDER="${TRON_SENDER_ADDRESS:?Set TRON_SENDER_ADDRESS=T...}"
ENERGY="${ENERGY_AMOUNT:-65000}"

# 1. Fetch exact quote in integer SUN (use total_price, never floor-divided price * energy)
QUOTE_JSON=$(curl -fsS --fail-with-body --max-time 15 \
  -H "Authorization: Bearer ${RENTSUN_API_KEY}" \
  -H 'Accept: application/json' \
  "https://api.rentsun.org/api/v1/price?energy=${ENERGY}&period=1H&address=${SENDER}")

MAX_PRICE_TRX=$(printf '%s' "$QUOTE_JSON" | python3 -c '
import json, sys
total = int(json.load(sys.stdin)["data"]["total_price"])
print(f"{total // 1_000_000}.{total % 1_000_000:06d}")
')

# 2. Generate and store Idempotency-Key + exact payload BEFORE submitting POST /orders
IDEM_KEY="${RENTSUN_IDEMPOTENCY_KEY:-rentsun-$(python3 -c 'import uuid; print(uuid.uuid4())')}"
PAYLOAD="{\"address\":\"${SENDER}\",\"energy\":${ENERGY},\"period\":\"1H\",\"max_price_trx\":\"${MAX_PRICE_TRX}\"}"
printf 'Submitting Idempotency-Key=%s max_price_trx=%s\n' "$IDEM_KEY" "$MAX_PRICE_TRX" >&2

ORDER_JSON=$(curl -fsS --fail-with-body --max-time 20 \
  -X POST 'https://api.rentsun.org/api/v1/orders' \
  -H "Authorization: Bearer ${RENTSUN_API_KEY}" \
  -H "Idempotency-Key: ${IDEM_KEY}" \
  -H 'Accept: application/json' \
  -H 'Content-Type: application/json' \
  --data "$PAYLOAD")

ORDER_ID=$(printf '%s' "$ORDER_JSON" | python3 -c 'import json, sys; print(json.load(sys.stdin)["data"]["id"])')
printf 'Created order %s; polling status...\n' "$ORDER_ID" >&2

# 3. Poll until terminal (delivered, released, or rejected) — never mint a new key while queued/pending
for _ in $(seq 1 20); do
  STATUS_JSON=$(curl -fsS --fail-with-body --max-time 15 \
    -H "Authorization: Bearer ${RENTSUN_API_KEY}" \
    -H 'Accept: application/json' \
    "https://api.rentsun.org/api/v1/orders/${ORDER_ID}")
  STATUS=$(printf '%s' "$STATUS_JSON" | python3 -c 'import json, sys; print(json.load(sys.stdin)["data"]["status"])')
  if [[ "$STATUS" == "delivered" || "$STATUS" == "released" || "$STATUS" == "rejected" ]]; then
    printf '%s\n' "$STATUS_JSON" | python3 -m json.tool
    exit 0
  fi
  sleep 4
done

echo "Timed out polling order ${ORDER_ID}; keep polling with the same order ID (60s confirmation deadline)." >&2
exit 1
