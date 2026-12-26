#!/bin/bash
# FyndMyTrip fixes 1 (Dec 26 2026). No database migration.
#  Website
#   - My bookings / agent Bookings: one line per booking; Manage, Invoice, Download
#     (and Cancel) are icon buttons with tooltips (site/patch_booking_list.py patches
#     the bundle already on the server, then site/name_bundle.py renames it).
#   - fmt-data-transfer.js: no list "Export" bar on public pages written in
#     Admin settings > Website pages (the cookie policy table showed it to admins).
#   - bot-check.js: the security-check box sits bottom-left on wide screens (it covered
#     Save and Pay bars) and leaves once passed. store/js/bot-check.js too when it matches.
#  API
#   - Booking ids: FMT + product code + YYMMDD + a running number per product that
#     never starts over (was: started over every day). Ids already given out stay.
# Every other layer on the server (legal pages, assistant, WhatsApp, security) stays.
#   bash deploy-fixes1.sh demo|live check|backup|apply|verify
# Upload deploy-fixes1.sh, SHA256SUMS-fixes1, base-fixes1.sha256, site/ and api/ to ~/deploy-uploads/fixes1/.
# Rollback: cd ~/<site folder> && tar xzf ~/deploy-backups/fixes1-<env>/site.tgz
#           cp ~/deploy-backups/fixes1-<env>/Booking.php <api folder>/app/Domains/Booking/Models/Booking.php
#           (and store-bot-check.js -> store/js/bot-check.js if it is in the backup)
set -euo pipefail
U=$HOME/deploy-uploads/fixes1
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=$HOME/api-demo.fyndmytrip.in;;
  live) SITE=fyndmytrip.com;      API=$HOME/api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$HOME/$SITE
B=$HOME/deploy-backups/fixes1-$1
BOOKING=app/Domains/Booking/Models/Booking.php
STORE_BASE=a6fe13d0b6aba499769bff48372678b77ce819f881ebf30e437c46ffb0052cdc
sha() { sha256sum "$1" | cut -d' ' -f1; }
base() { grep "  $1\$" "$U/base-fixes1.sha256" | cut -d' ' -f1; }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-fixes1 && echo "upload: OK"
    for f in bot-check.js fmt-data-transfer.js; do
      now=$(sha "$S/$f")
      if [ "$now" = "$(base "site:$f")" ]; then echo "site $f: OK"
      elif [ "$now" = "$(sha "$U/site/$f")" ]; then echo "site $f: already this version"
      else echo "site $f DIFFERS FROM THE EXPECTED VERSION: stop and check"; exit 1; fi
    done
    now=$(sha "$API/$BOOKING")
    if [ "$now" = "$(base "api:$BOOKING")" ]; then echo "api Booking.php: OK"
    elif [ "$now" = "$(sha "$U/api/$BOOKING")" ]; then echo "api Booking.php: already this version"
    else echo "api Booking.php DIFFERS FROM THE EXPECTED VERSION: stop and check"; exit 1; fi
    if [ -f "$S/store/js/bot-check.js" ]; then
      case "$(sha "$S/store/js/bot-check.js")" in $STORE_BASE) echo "store bot-check.js: OK";; "$(sha "$U/site/bot-check.js")") echo "store bot-check.js: already this version";; *) echo "store bot-check.js: other version, left as it is";; esac
    fi
    grep -q 'fmt-data-transfer\.js' "$S/index.html" && grep -q 'bot-check\.js' "$S/index.html" || { echo "index.html has no script tags for these files: stop and check"; exit 1; }
    # Booking list: try the patch on a copy of the server's own bundle.
    T=$(mktemp -d); mkdir -p "$T/assets" "$T/seo"
    MAIN=$(grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1)
    cp "$S/index.html" "$T/"; cp "$S/assets/$MAIN" "$T/assets/"
    python3 "$U/site/patch_booking_list.py" "$T" check || { rm -rf "$T"; echo "booking list: the bundle changed, stop and check"; exit 1; }
    rm -rf "$T"
    echo "site bundle now: $MAIN"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" index.html seo/shell.html assets bot-check.js fmt-data-transfer.js; gzip -t "$B/site.tgz"; }
    [ -f "$S/store/js/bot-check.js" ] && { [ -f "$B/store-bot-check.js" ] || cp -p "$S/store/js/bot-check.js" "$B/store-bot-check.js"; }
    [ -f "$B/Booking.php" ] || cp -p "$API/$BOOKING" "$B/Booking.php"
    ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] && [ -f "$B/Booking.php" ] || { echo "RUN backup FIRST"; exit 1; }
    # API
    "$PHP" -l "$U/api/$BOOKING" >/dev/null
    cp "$U/api/$BOOKING" "$API/$BOOKING"
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null && echo "api: Booking.php updated, caches cleared")
    # Website files
    for f in bot-check.js fmt-data-transfer.js; do cp "$U/site/$f" "$S/$f"; done
    if [ -f "$S/store/js/bot-check.js" ] && [ "$(sha "$S/store/js/bot-check.js")" = "$STORE_BASE" ]; then cp "$U/site/bot-check.js" "$S/store/js/bot-check.js"; echo "store bot-check.js: updated"; fi
    BC=$(sha "$S/bot-check.js" | cut -c1-8); DT=$(sha "$S/fmt-data-transfer.js" | cut -c1-8)
    sed -i -E "s#src=\"/bot-check\.js(\?v=[0-9a-f]+)?\"#src=\"/bot-check.js?v=$BC\"#; s#src=\"/fmt-data-transfer\.js(\?v=[0-9a-f]+)?\"#src=\"/fmt-data-transfer.js?v=$DT\"#" "$S/index.html" "$S/seo/shell.html"
    # Booking list layer, then the bundle is named after its new content.
    python3 "$U/site/patch_booking_list.py" "$S"
    python3 "$U/site/name_bundle.py" "$S"
    MAIN=$(grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1)
    node_ok=1; command -v node >/dev/null && { node --check "$S/assets/$MAIN" 2>/dev/null || node_ok=0; }
    [ $node_ok = 1 ] || { echo "NEW BUNDLE DOES NOT PARSE: restoring site.tgz"; (cd "$S" && tar xzf "$B/site.tgz"); exit 1; }
    echo "site bundle: $MAIN"
    echo APPLY-OK;;
  verify)
    ok=1
    for f in bot-check.js fmt-data-transfer.js; do [ "$(sha "$S/$f")" = "$(sha "$U/site/$f")" ] && echo "site $f: new version" || { echo "site $f: NOT the new version"; ok=0; }; done
    [ "$(sha "$API/$BOOKING")" = "$(sha "$U/api/$BOOKING")" ] && echo "api Booking.php: new version" || { echo "api Booking.php: NOT the new version"; ok=0; }
    MAIN=$(grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1)
    grep -q 'fyndmytrip booking list layer' "$S/assets/$MAIN" && echo "booking list layer: in $MAIN" || { echo "booking list layer: MISSING"; ok=0; }
    grep -q "$MAIN" "$S/seo/shell.html" && echo "seo/shell.html: same bundle" || { echo "seo/shell.html: other bundle"; ok=0; }
    for h in index.html seo/shell.html; do
      grep -q "bot-check.js?v=$(sha "$S/bot-check.js" | cut -c1-8)" "$S/$h" && grep -q "fmt-data-transfer.js?v=$(sha "$S/fmt-data-transfer.js" | cut -c1-8)" "$S/$h" && echo "$h: script versions OK" || { echo "$h: script versions NOT updated"; ok=0; }
    done
    for tag in fmt-assistant fmt-guard wa-crm fmt-money-approvals; do grep -q "$tag" "$S/index.html" && echo "index.html keeps $tag"; done
    grep -q 'fyndmytrip legal pages layer' "$S/assets/$MAIN" && echo "legal pages layer: kept"
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
