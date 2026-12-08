#!/usr/bin/env bash
set -euo pipefail

: "${RENTSUN_API_KEY:?Set RENTSUN_API_KEY=rs_...}"
SENDER="${TRON_SENDER_ADDRESS:-YOUR_TRON_SENDER_ADDRESS}"
R1="${TRON_RECIPIENT_1:-TRON_RECIPIENT_1}"
R2="${TRON_RECIPIENT_2:-TRON_RECIPIENT_2}"

# Compact summary by default; add "include_items":true for per-transfer items.
curl -fsS --fail-with-body --max-time 20 \
  -X POST 'https://api.rentsun.org/api/v1/estimate/batch' \
  -H "Authorization: Bearer ${RENTSUN_API_KEY}" \
  -H 'Accept: application/json' \
  -H 'Content-Type: application/json' \
  --data "{\"sender\":\"${SENDER}\",\"recipients\":[\"${R1}\",\"${R2}\",\"${R1}\"]}" | python3 -m json.tool
