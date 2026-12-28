#!/bin/bash
# Dry run on live: changes nothing on the live folders.
# bash ~/walive/check-live.sh ~/fyndmytrip.com/api ~/fyndmytrip.com/site
API="$1"; SITE="$2"; HERE="$(cd "$(dirname "$0")" && pwd)"
php "$HERE/check.php" "$API"
T=~/walive-sitetest; rm -rf "$T"; mkdir -p "$T"
cp -r "$SITE/index.html" "$SITE/seo" "$SITE/assets" "$T/" && for f in "$SITE"/fmt-*.js; do cp "$f" "$T/"; done
python3 "$HERE/site-tools/whatsapp-inbox/patch_whatsapp_inbox.py" "$T" && python3 "$HERE/site-tools/shell_pages.py" "$T" \
  && python3 "$HERE/site-tools/whatsapp-addon/patch_whatsapp_addon.py" "$T" && python3 "$HERE/site-tools/release/name_bundle.py" "$T" && echo SITE-TEST-OK
grep -o 'fmt-whatsapp[^"]*' "$T/seo/shell.html" "$T/index.html"; rm -rf "$T"
grep -c HideSupplierCodes "$API/bootstrap/app.php"; grep -E '^(APP_URL|FRONTEND_URL|WHATSAPP_|META_)' "$API/.env" | cut -d= -f1
echo CHECK-LIVE-DONE
