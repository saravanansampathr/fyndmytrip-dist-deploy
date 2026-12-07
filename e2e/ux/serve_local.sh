#!/bin/bash
# Serves copies of the portal (:8040) and storefront (:8050) that call the
# local API instead of api-demo.fyndmytrip.com, for Lighthouse (which cannot
# reroute requests the way the Playwright checks do).
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
API_URL="${API_URL:-http://127.0.0.1:8010}"
TMP="${LH_DIR:-$(mktemp -d)}"; mkdir -p "$TMP"
rm -rf "$TMP/portal" "$TMP/store"; cp -a "$ROOT/frontend" "$TMP/portal"; cp -a "$ROOT/storefront" "$TMP/store"
grep -rl 'https://api-demo.fyndmytrip.com' "$TMP/portal/assets" "$TMP/store/config.js" | xargs sed -i "s#https://api-demo.fyndmytrip.com#$API_URL#g"
python3 "$ROOT/e2e/spa_server.py" "$TMP/portal" 8040 > "$TMP/portal.log" 2>&1 &
python3 "$ROOT/e2e/spa_server.py" "$TMP/store" 8050 > "$TMP/store.log" 2>&1 &
sleep 1; echo "portal :8040, storefront :8050 (from $TMP)"
