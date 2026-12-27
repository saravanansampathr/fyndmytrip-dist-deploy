#!/bin/bash
# FyndMyTrip B2B price 1 (Dec 27 2026). No database migration.
#  Website
#   - Checkout, for partner logins only: "Your price to your customer" above the pay
#     button on every service. FyndMyTrip price + the partner's markup (from their rules,
#     editable for this booking) - a discount from that markup only = customer pays
#     (site/agent-price: fmt-agent-price.js and its script tag; the bundle is not touched).
#   - Bookings list: "Download ticket without fare" icon for partners (booking list layer
#     upgraded in the bundle already on the server, then site/name_bundle.py renames it).
#  API
#   - PUT /bookings/{id}/customer-markup also takes "discount" (never above the markup).
#   - Every ticket, voucher and policy (flight, hotel, bus, cab, insurance, cruise,
#     activity): ?fare=0 for the business side of a B2B booking; with the fare, the
#     partner's markup is folded into the fare line and their discount joins Discount.
#     The partner's customer invoice and partner invoice show the discount too.
#     New app/Support/TicketFare.php; shared files get anchored edits (edits-b2b-price.json),
#     so other releases' changes to them stay.
# Every other layer on the server stays.
#   bash deploy-b2b1.sh demo|live check|backup|apply|verify
# Upload b2b1.tgz to ~/deploy-uploads/, then: mkdir -p b2b1 && tar xzf b2b1.tgz -C b2b1
# Rollback: cd ~/<site folder> && tar xzf ~/deploy-backups/b2b1-<env>/site.tgz && rm -f fmt-agent-price.js
#           cd <api folder> && tar xzf ~/deploy-backups/b2b1-<env>/api.tgz && rm -f app/Support/TicketFare.php && php artisan optimize:clear
set -euo pipefail
U=$HOME/deploy-uploads/b2b1
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=$HOME/api-demo.fyndmytrip.in;;
  live) SITE=fyndmytrip.com;      API=$HOME/api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$HOME/$SITE
B=$HOME/deploy-backups/b2b1-$1
NEW_API=app/Support/TicketFare.php
EDITS=edits-b2b-price.json
EDIT_FILES=$(python3 -c "import json,sys;print(' '.join(sorted({e['file'] for e in json.load(open(sys.argv[1]))})))" "$U/$EDITS")
sha() { sha256sum "$1" | cut -d' ' -f1; }
main_bundle() { grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1; }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-b2b1 && echo "upload: OK"
    if [ ! -f "$API/$NEW_API" ]; then echo "api $NEW_API: new file, OK"
    elif [ "$(sha "$API/$NEW_API")" = "$(sha "$U/api/$NEW_API")" ]; then echo "api $NEW_API: already this version"
    else echo "api $NEW_API exists with other content: stop and check"; exit 1; fi
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | tail -3 || { echo "api edits: stop and check"; exit 1; }
    grep -q "customer-markup" "$API/routes/api.php" || { echo "api has no customer-markup route: stop and check"; exit 1; }
    T=$(mktemp -d); mkdir -p "$T/assets"; MAIN=$(main_bundle)
    cp "$S/index.html" "$T/"; cp "$S/assets/$MAIN" "$T/assets/"
    python3 "$U/site/booking-list/patch_booking_list.py" "$T" check || { rm -rf "$T"; echo "booking list: the bundle changed, stop and check"; exit 1; }
    rm -rf "$T"
    python3 "$U/site/agent-price/patch_agent_price.py" "$S" check
    echo "site bundle now: $MAIN"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"
    EXTRA=""; [ -f fmt-agent-price.js ] && EXTRA=fmt-agent-price.js
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" index.html seo/shell.html assets $EXTRA; gzip -t "$B/site.tgz"; }
    [ -f "$B/api.tgz" ] || { tar czf "$B/api.tgz" -C "$API" $EDIT_FILES; gzip -t "$B/api.tgz"; }
    ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] && [ -f "$B/api.tgz" ] || { echo "RUN backup FIRST"; exit 1; }
    cp "$U/api/$NEW_API" "$API/$NEW_API"
    "$PHP" "$U/apply_edits.php" "$API" apply "$EDITS" | tail -2
    for f in $EDIT_FILES $NEW_API; do case "$f" in *.php) "$PHP" -l "$API/$f" >/dev/null || { echo "PHP ERROR in $f: restoring api.tgz"; tar xzf "$B/api.tgz" -C "$API"; rm -f "$API/$NEW_API"; exit 1; };; esac; done
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null && "$PHP" artisan view:clear >/dev/null) && echo "api caches cleared"
    python3 "$U/site/booking-list/patch_booking_list.py" "$S"
    python3 "$U/site/agent-price/patch_agent_price.py" "$S"
    python3 "$U/site/name_bundle.py" "$S"
    MAIN=$(main_bundle)
    if command -v node >/dev/null && ! node --check "$S/assets/$MAIN" 2>/dev/null; then echo "NEW BUNDLE DOES NOT PARSE: restoring site.tgz"; (cd "$S" && tar xzf "$B/site.tgz"); exit 1; fi
    echo "site bundle: $MAIN"; echo APPLY-OK;;
  verify)
    ok=1; MAIN=$(main_bundle)
    [ -f "$API/$NEW_API" ] && echo "api TicketFare.php: in place" || { echo "api TicketFare.php: missing"; ok=0; }
    n=$("$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -c "already done" || true)
    t=$(python3 -c "import json,sys;print(len(json.load(open(sys.argv[1]))))" "$U/$EDITS")
    [ "$n" = "$t" ] && echo "api edits: $n of $t in place" || { echo "api edits: $n of $t in place"; ok=0; }
    (cd "$API" && "$PHP" artisan route:list --path=customer-markup 2>/dev/null | grep -q customer-markup) && echo "api route customer-markup: OK" || { echo "api route customer-markup: missing"; ok=0; }
    [ -f "$S/fmt-agent-price.js" ] && echo "fmt-agent-price.js: in place" || { echo "fmt-agent-price.js: missing"; ok=0; }
    for h in index.html seo/shell.html; do
      grep -q 'fmt-agent-price.js' "$S/$h" && grep -q "$MAIN" "$S/$h" && echo "$h: script tag and bundle OK" || { echo "$h: NOT OK"; ok=0; }
    done
    grep -q 'booking-download-nofare' "$S/assets/$MAIN" && echo "bookings list: no-fare icon in $MAIN" || { echo "bookings list: no-fare icon missing"; ok=0; }
    for tag in fmt-assistant fmt-guard fmt-money-approvals fmt-manage-booking fmt-tracking; do grep -q "$tag" "$S/index.html" && echo "index.html keeps $tag"; done
    grep -q 'fmt-bk-acts' "$S/assets/$MAIN" && echo "booking list layer: kept"
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
