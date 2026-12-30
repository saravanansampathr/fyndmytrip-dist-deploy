#!/bin/bash
# FyndMyTrip audit-5 (Dec 30 2026): cancel some travellers on a flight or bus booking.
# One database change: new table passenger_cancellations, and a column or two on
# booking_passengers and refund_transactions (migration 2024_02_01_000201). Needs audit-4.
#  1. API: 4 new files (model, service, controller, migration) and anchored edits (edits-audit5.json):
#     - travellers, agents and guests ask to cancel some travellers and see an estimate
#     - staff confirm the refund the supplier gave back (money approvals apply, capped at their share),
#       credit note, the agent's commission for that share taken back
#     - a later full cancellation refunds only the travellers left
#  2. Site: My Trips "Cancel some travellers" and the staff page Traveller cancellations, added to the
#     bundle on the server (site/patch_traveller_cancel_site.py, then site/name_bundle.py);
#     fmt-manage-booking.js (guest Find my booking) and robots.txt.
#   bash deploy-audit5.sh demo|live check|backup|apply|verify
# Upload audit5.tgz to ~/deploy-uploads/, then: mkdir -p audit5 && tar xzf audit5.tgz -C audit5
# Rollback: cd <top>/site && tar xzf ~/deploy-backups/audit5-<env>/site.tgz   (old bundle files are kept)
#           cd <top>/api && tar xzf ~/deploy-backups/audit5-<env>/api.tgz && php artisan migrate:rollback --step=1 --force \
#             && rm -f <the 4 new files> && php artisan optimize:clear
set -euo pipefail
U=$HOME/deploy-uploads/audit5
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com; HOST=demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com; HOST=fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$TOP/site
API=$TOP/api
B=$HOME/deploy-backups/audit5-$1
MIG=database/migrations/2024_02_01_000201_create_passenger_cancellations.php
NEW_API="app/Domains/Booking/Models/PassengerCancellation.php app/Domains/Booking/Services/PassengerCancellationService.php app/Http/Controllers/Api/PassengerCancellationController.php $MIG"
EDITS=edits-audit5.json
N_EDITS=$(python3 -c "import json,sys;print(len(json.load(open(sys.argv[1]))))" "$U/$EDITS")
EDIT_FILES=$(python3 -c "import json,sys;print(' '.join(sorted({e['file'] for e in json.load(open(sys.argv[1]))})))" "$U/$EDITS")
JS=fmt-manage-booking.js
NEWV=$(sha256sum "$U/site/$JS.new" 2>/dev/null | cut -c1-8 || true)
sha() { sha256sum "$1" | cut -d' ' -f1; }
main_bundle() { grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1; }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-audit5 && echo "upload: OK"
    [ -d "$S" ] && [ -f "$API/artisan" ] || { echo "folders $S / $API not found: stop and check"; exit 1; }
    [ -f "$API/app/Support/Ledger/AppendOnly.php" ] || { echo "audit 4 is not on this server: run it first"; exit 1; }
    for f in $NEW_API; do
      if [ ! -f "$API/$f" ]; then echo "api $f: new file, OK"
      elif [ "$(sha "$API/$f")" = "$(sha "$U/api/$f")" ]; then echo "api $f: already this version"
      else echo "api $f exists with other content: stop and check"; exit 1; fi
    done
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | tail -3 || { echo "api edits: stop and check"; exit 1; }
    (cd "$API" && "$PHP" artisan migrate:status 2>/dev/null | grep -c "Pending" || true) | sed 's/^/migrations pending before this release: /'
    case "$(sha "$S/$JS")" in
      "$(sha "$U/site/$JS.old")") echo "site $JS: the version this release replaces, OK";;
      "$(sha "$U/site/$JS.new")") echo "site $JS: already the new version";;
      *) echo "site $JS differs from both versions: stop and check"; exit 1;;
    esac
    python3 "$U/site/patch_traveller_cancel_site.py" "$S" --check
    echo "site bundle now: $(main_bundle)"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" index.html seo/shell.html robots.txt $JS assets/*.js; gzip -t "$B/site.tgz"; }
    [ -f "$B/api.tgz" ] || { tar czf "$B/api.tgz" -C "$API" $EDIT_FILES; gzip -t "$B/api.tgz"; }
    if [ ! -f "$B/db.sql.gz" ]; then
      CNF=$(mktemp); DB=$(cd "$API" && "$PHP" "$TOP/tools/write_mycnf.php" "$CNF")
      mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"; rm -f "${CNF:?}"
      echo "db.sql.gz last line: $(zcat "$B/db.sql.gz" | tail -1)"
    fi
    chmod 600 "$B"/*; ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] && [ -f "$B/api.tgz" ] && [ -f "$B/db.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }
    for f in $NEW_API; do mkdir -p "$(dirname "$API/$f")"; cp "$U/api/$f" "$API/$f"; done
    "$PHP" "$U/apply_edits.php" "$API" apply "$EDITS" | tail -2
    for f in $EDIT_FILES $NEW_API; do "$PHP" -l "$API/$f" >/dev/null || { echo "PHP ERROR in $f: restoring api.tgz"; tar xzf "$B/api.tgz" -C "$API"; rm -f $(for n in $NEW_API; do echo "$API/$n"; done); exit 1; }; done
    (cd "$API" && "$PHP" artisan migrate --force --path="$MIG" 2>&1 | tail -3)
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null) && echo "api caches cleared"
    cp "$U/site/$JS.new" "$S/$JS"
    for f in index.html seo/shell.html; do [ -f "$S/$f" ] && sed -i -E "s#$JS\?v=[0-9a-f]+#$JS?v=$NEWV#g" "$S/$f"; done
    echo "site: $JS v=$NEWV"
    python3 "$U/site/patch_traveller_cancel_site.py" "$S"
    python3 "$U/site/name_bundle.py" "$S"
    cp "$S/assets/$(main_bundle)" /tmp/audit5-check.mjs
    if command -v node >/dev/null; then node --check /tmp/audit5-check.mjs || { echo "BUNDLE SYNTAX ERROR: restoring site.tgz"; (cd "$S" && tar xzf "$B/site.tgz"); exit 1; }; fi
    rm -f /tmp/audit5-check.mjs
    echo "site bundle now: $(main_bundle)"
    echo APPLY-OK;;
  verify)
    ok=1
    for f in $NEW_API; do [ -f "$API/$f" ] && echo "api $f: in place" || { echo "api $f: missing"; ok=0; }; done
    n=$("$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -c "already done" || true)
    [ "$n" = "$N_EDITS" ] && echo "api edits: $n of $N_EDITS in place" || { echo "api edits: $n of $N_EDITS in place"; ok=0; }
    r=$(cd "$API" && "$PHP" artisan tinker --execute="echo Illuminate\\Support\\Facades\\Schema::hasTable('passenger_cancellations') && Illuminate\\Support\\Facades\\Schema::hasColumn('booking_passengers','cancelled_at') ? 'table ok ' : 'table MISSING ', App\\Domains\\Booking\\Models\\PassengerCancellation::count();" 2>&1 | tail -1)
    case "$r" in "table ok"*) echo "api: $r";; *) echo "api: $r"; ok=0;; esac
    (cd "$API" && "$PHP" artisan route:list --path=traveller 2>/dev/null | grep -c "travellers\|traveller-cancellations") | sed 's/^/api routes: /'
    grep -q "FmtTravellerCancellationsPage" "$S/assets/$(main_bundle)" && grep -q "FmtPaxCancel" "$S/assets/$(main_bundle)" && echo "site: screens in $(main_bundle)" || { echo "site: screens missing"; ok=0; }
    grep -q "$JS?v=$NEWV" "$S/index.html" && echo "site: $JS new version loaded" || { echo "site: $JS not updated"; ok=0; }
    c=$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "https://api.$HOST/api/reports/traveller-cancellations" || true)
    [ "$HOST" = demo.fyndmytrip.com ] && c=$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "https://api-demo.fyndmytrip.com/api/reports/traveller-cancellations" || true)
    echo "$c staff list without login (401 expected)"; [ "$c" = 401 ] || ok=0
    for u in "https://$HOST/" "https://$HOST/my-bookings" "https://$HOST/assets/$(main_bundle)" "https://$HOST/$JS?v=$NEWV"; do
      c=$(curl -s -o /dev/null -w '%{http_code}' "$u"); echo "$c $u"; [ "$c" = 200 ] || ok=0
    done
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
