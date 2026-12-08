#!/usr/bin/env bash
set -euo pipefail

# Public unauthenticated 1-hour reference prices and network burn benchmark
curl -fsS --max-time 15 \
  -H 'Accept: application/json' \
  'https://rentsun.org/prices' | python3 -m json.tool
