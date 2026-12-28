#!/bin/bash
# FyndMyTrip booking activity and accounts 3 (Dec 27 2026). Goes on top of booking accounts 2. No database change.
#   - Booking IDs open the booking: dashboard "Recent flight bookings" (ID and View open the trip page),
#     support tickets list (trip page), payment transactions lists (activity page).
#   - Payment history on the trip page (website; app with its next build) and on the activity page: gateway,
#     mode (card, UPI, net banking...), amount, convenience fee, status, gateway reference, test or live.
#   - Gateway charge (MDR) + GST and the net amount for super admins and the accounts team (from each gateway's %
#     in Booking accounts > Settings; "not set" when a gateway has none), also in the payment transactions list and CSV.
#   bash deploy-ba3.sh demo|live check|backup|apply|verify
# Upload deploy-ba3.sh, SHA256SUMS-ba3, previous-files.sha256, edits.json, apply_edits.php, api/ and site/
# to ~/deploy-uploads/ba3/. Needs booking accounts 2 on the site first.
# Rollback: cd ~/<site folder> && tar xzf ~/deploy-backups/ba3-<env>/site.tgz
#           cd <api folder> && tar xzf ~/deploy-backups/ba3-<env>/api.tgz && rm -f app/Domains/BookingAccounts/Services/PaymentCharges.php && php artisan optimize:clear
set -euo pipefail
U=$HOME/deploy-uploads/ba3
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=$HOME/api-demo.fyndmytrip.in;;
  live) SITE=fyndmytrip.com;      API=$HOME/api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$HOME/$SITE
B=$HOME/deploy-backups/ba3-$1
OWN=$(cd "$U/api" && find . -type f | sed 's#^\./##' | sort)
EDITED=$(python3 -c "import json;print(' '.join(sorted({e['file'] for e in json.load(open('$U/edits.json'))})))")
main_bundle() { grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1; }
# Each booking-accounts file must still be booking accounts 2's (or already this update's) before it is
# replaced; a file this update adds must not exist yet.
own_state() {  # prints "previous", "new", "done" or "OTHER" for $1
  local f=$1 h
  if cmp -s "$API/$f" "$U/api/$f" 2>/dev/null; then echo done; return; fi
  if [ ! -e "$API/$f" ]; then grep -q "^new-file  $f\$" "$U/previous-files.sha256" && echo new || echo OTHER; return; fi
  h=$(sha256sum "$API/$f" | cut -d' ' -f1)
  grep -q "^$h  $f\$" "$U/previous-files.sha256" && echo previous || echo OTHER
}

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-ba3 && echo "upload: OK"
    grep -q "accounts.view" "$API/config/permissions.php" || { echo "booking accounts 2 is not on this API: run deploy-ba2.sh first"; exit 1; }
    for f in $OWN; do st=$(own_state "$f"); echo "api $f: $st"; [ "$st" != OTHER ] || { echo "api $f: changed on the server since booking accounts 2: stop and check"; exit 1; }; done
    "$PHP" "$U/apply_edits.php" "$API" check
    T=$(mktemp -d); mkdir -p "$T/assets" "$T/seo"; MAIN=$(main_bundle)
    cp "$S/index.html" "$T/"; cp "$S/seo/shell.html" "$T/seo/"; cp "$S/assets/$MAIN" "$T/assets/"
    python3 "$U/site/apply_site3.py" "$T" check || { rm -rf "$T"; echo "site: stop and check"; exit 1; }
    rm -rf "$T"
    echo "site bundle now: $MAIN"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"; MAIN=$(main_bundle)
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" index.html seo/shell.html fmt-booking-accounts.js "assets/$MAIN"; gzip -t "$B/site.tgz"; }
    EXIST=$(cd "$API" && for f in $OWN $EDITED; do [ -e "$f" ] && echo "$f"; done)
    [ -f "$B/api.tgz" ] || { tar czf "$B/api.tgz" -C "$API" $EXIST; gzip -t "$B/api.tgz"; }
    ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] && [ -f "$B/api.tgz" ] || { echo "RUN backup FIRST"; exit 1; }
    for f in $OWN; do "$PHP" -l "$U/api/$f" >/dev/null; [ "$(own_state "$f")" != OTHER ] || { echo "api $f changed since check: stop"; exit 1; }; done
    for f in $OWN; do mkdir -p "$API/$(dirname "$f")"; cp "$U/api/$f" "$API/$f"; done
    "$PHP" "$U/apply_edits.php" "$API" apply
    for f in $OWN $EDITED; do "$PHP" -l "$API/$f" >/dev/null || { echo "$f DOES NOT PARSE: restoring api.tgz"; tar xzf "$B/api.tgz" -C "$API"; rm -f "$API/app/Domains/BookingAccounts/Services/PaymentCharges.php"; exit 1; }; done
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null && echo "api: updated, caches cleared")
    cp "$U/site/fmt-booking-accounts.js" "$S/fmt-booking-accounts.js"
    python3 "$U/site/apply_site3.py" "$S" apply
    python3 "$U/site/name_bundle.py" "$S"
    MAIN=$(main_bundle)
    if command -v node >/dev/null && ! node --check "$S/assets/$MAIN" 2>/dev/null; then
      echo "NEW BUNDLE DOES NOT PARSE: restoring site.tgz"; (cd "$S" && tar xzf "$B/site.tgz"); exit 1
    fi
    echo "site bundle: $MAIN"
    echo APPLY-OK;;
  verify)
    ok=1
    for f in $OWN; do cmp -s "$API/$f" "$U/api/$f" && echo "api $f: new version" || { echo "api $f: NOT the new version"; ok=0; }; done
    n=$("$PHP" "$U/apply_edits.php" "$API" check | grep -c "already done" || true)
    echo "api edits in place: $n of $(python3 -c "import json;print(len(json.load(open('$U/edits.json'))))")"
    MAIN=$(main_bundle)
    grep -q 'fmt-booking-links' "$S/assets/$MAIN" && echo "booking ID links: in $MAIN" || { echo "booking ID links: MISSING"; ok=0; }
    grep -q 'FmtTtPayments' "$S/assets/$MAIN" && echo "manage trip payments: in $MAIN" || { echo "manage trip payments: MISSING"; ok=0; }
    grep -q 'mt-activity' "$S/assets/$MAIN" && echo "manage trip timeline (ba2): kept" || { echo "manage trip timeline: MISSING"; ok=0; }
    cmp -s "$S/fmt-booking-accounts.js" "$U/site/fmt-booking-accounts.js" && echo "fmt-booking-accounts.js: new version" || { echo "fmt-booking-accounts.js: NOT the new version"; ok=0; }
    V=$(sha256sum "$U/site/fmt-booking-accounts.js" | cut -c1-8)
    for h in index.html seo/shell.html; do grep -q "fmt-booking-accounts.js?v=$V" "$S/$h" && grep -q "$MAIN" "$S/$h" && echo "$h: script tag and bundle OK" || { echo "$h: NOT updated"; ok=0; }; done
    grep -q 'fyndmytrip legal pages layer' "$S/assets/$MAIN" && echo "legal pages layer: kept"
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
