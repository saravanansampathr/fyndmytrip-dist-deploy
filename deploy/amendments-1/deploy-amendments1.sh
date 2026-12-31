#!/bin/bash
# FyndMyTrip amendments-1 (Dec 31 2026): the amendment desk.
# Travellers, guests, partners and staff ask for any change on a booking (cancel all or some
# travellers or journeys, date change, name fix, baggage, meal, seat, special help, infant, no-show
# tax refund, full refund, release a hold). Each request gets an AMD reference, is assigned to staff
# and goes to the supplier at once (TripJack API for cancel / void / full refund, else the supplier's
# amendment email from Amendment desk settings, else by hand). The customer accepts or declines the
# supplier's charges; staff complete it and the money settles through refunds, the paying wallet and
# money approvals, with a GST debit note (FDN) for our fee. Every 15 minutes the schedule polls
# TripJack, chases suppliers every 2 h and escalates after 6 h (settings).
# One database change: tables amendments and amendment_notes, column booking_passengers.amendment_status
# (migration 2024_02_01_000204). Needs audit-5, credit-interest-1 and email-templates-2.
#  1. API: 15 new files and anchored edits (edits-amendments1.json, 33 edits in 20 files).
#  2. Site: screens added to the bundle on the server (site/patch_amendments.py, then site/name_bundle.py):
#     My Trips "Request a change", /amendments (bookers), /amendment-desk (staff); fmt-manage-booking.js
#     (guest Find my booking "Ask for a change"); robots.txt and seo/pages.json list the two paths.
#   bash deploy-amendments1.sh demo|live check|backup|apply|verify
# Upload amendments1.tgz to ~/deploy-uploads/, then: mkdir -p amendments1 && tar xzf amendments1.tgz -C amendments1
# Rollback: cd <top>/site && tar xzf ~/deploy-backups/amendments1-<env>/site.tgz && cp ~/deploy-backups/amendments1-<env>/pages.json seo/
#           cd <top>/api && tar xzf ~/deploy-backups/amendments1-<env>/api.tgz && php artisan migrate:rollback --step=1 --force \
#             && rm -rf app/Domains/Amendments && rm -f <the other new files below> && php artisan optimize:clear
set -euo pipefail
U=$HOME/deploy-uploads/amendments1
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com; HOST=demo.fyndmytrip.com; APIHOST=api-demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com; HOST=fyndmytrip.com; APIHOST=api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$TOP/site
API=$TOP/api
B=$HOME/deploy-backups/amendments1-$1
MIG=database/migrations/2024_02_01_000204_create_amendments.php
NEW_API="app/Console/Commands/AmendmentFollowUps.php app/Domains/Amendments/Models/Amendment.php app/Domains/Amendments/Models/AmendmentNote.php app/Domains/Amendments/Services/AmendmentMoneyService.php app/Domains/Amendments/Services/AmendmentNotifier.php app/Domains/Amendments/Services/AmendmentService.php app/Domains/Amendments/Services/AmendmentSettings.php app/Domains/Amendments/Services/SupplierAmendmentService.php app/Domains/Amendments/Support/AmendmentTypes.php app/Domains/Amendments/Support/AmendmentView.php app/Domains/Suppliers/Adapters/TripJack/TripJackFlightAmendments.php app/Domains/Suppliers/Contracts/SupportsAmendments.php app/Http/Controllers/Api/AmendmentController.php app/Http/Controllers/Api/AmendmentDeskController.php database/migrations/2024_02_01_000204_create_amendments.php "
EDITS=edits-amendments1.json
N_EDITS=$(python3 -c "import json,sys;print(len(json.load(open(sys.argv[1]))))" "$U/$EDITS")
EDIT_FILES=$(python3 -c "import json,sys;print(' '.join(sorted({e['file'] for e in json.load(open(sys.argv[1]))})))" "$U/$EDITS")
JS=fmt-manage-booking.js
NEWV=$(sha256sum "$U/site/$JS.new" 2>/dev/null | cut -c1-8 || true)
sha() { sha256sum "$1" | cut -d' ' -f1; }
main_bundle() { grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1; }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-amendments1 && echo "upload: OK"
    [ -d "$S" ] && [ -f "$API/artisan" ] || { echo "folders $S / $API not found: stop and check"; exit 1; }
    [ -f "$API/app/Domains/Booking/Services/PassengerCancellationService.php" ] || { echo "audit-5 is not on this server: run it first"; exit 1; }
    [ -f "$API/app/Console/Commands/AccrueCreditInterest.php" ] || { echo "credit-interest-1 is not on this server: run it first"; exit 1; }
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
    python3 "$U/site/patch_amendments.py" "$S" --check
    echo "site bundle now: $(main_bundle)"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" index.html seo/shell.html robots.txt $JS assets/*.js; gzip -t "$B/site.tgz"; }
    [ -f "$B/pages.json" ] || cp -p "$S/seo/pages.json" "$B/pages.json"
    [ -f "$B/api.tgz" ] || { tar czf "$B/api.tgz" -C "$API" $EDIT_FILES; gzip -t "$B/api.tgz"; }
    if [ ! -f "$B/db.sql.gz" ]; then
      CNF=$(mktemp); DB=$(cd "$API" && "$PHP" "$TOP/tools/write_mycnf.php" "$CNF")
      mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"; rm -f "${CNF:?}"
      echo "db.sql.gz last line: $(zcat "$B/db.sql.gz" | tail -1)"
    fi
    chmod 600 "$B"/*; ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] && [ -f "$B/api.tgz" ] && [ -f "$B/db.sql.gz" ] && [ -f "$B/pages.json" ] || { echo "RUN backup FIRST"; exit 1; }
    for f in $NEW_API; do mkdir -p "$(dirname "$API/$f")"; cp "$U/api/$f" "$API/$f"; done
    "$PHP" "$U/apply_edits.php" "$API" apply "$EDITS" | tail -2
    for f in $EDIT_FILES $NEW_API; do case "$f" in *.php) "$PHP" -l "$API/$f" >/dev/null || { echo "PHP ERROR in $f: restoring api.tgz"; tar xzf "$B/api.tgz" -C "$API"; rm -f $(for n in $NEW_API; do echo "$API/$n"; done); exit 1; };; esac; done
    (cd "$API" && "$PHP" artisan migrate --force --path="$MIG" 2>&1 | tail -3)
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null) && echo "api caches cleared"
    cp "$U/site/$JS.new" "$S/$JS"
    for f in index.html seo/shell.html; do [ -f "$S/$f" ] && sed -i -E "s#$JS\?v=[0-9a-f]+#$JS?v=$NEWV#g" "$S/$f"; done
    echo "site: $JS v=$NEWV"
    python3 "$U/site/patch_amendments.py" "$S"
    python3 "$U/site/name_bundle.py" "$S"
    cp "$S/assets/$(main_bundle)" /tmp/amendments1-check.mjs
    if command -v node >/dev/null; then node --check /tmp/amendments1-check.mjs || { echo "BUNDLE SYNTAX ERROR: restoring site.tgz"; (cd "$S" && tar xzf "$B/site.tgz" && cp "$B/pages.json" seo/); exit 1; }; fi
    rm -f /tmp/amendments1-check.mjs
    echo "site bundle now: $(main_bundle)"
    echo APPLY-OK;;
  verify)
    ok=1
    for f in $NEW_API; do [ -f "$API/$f" ] && echo "api $f: in place" || { echo "api $f: missing"; ok=0; }; done
    n=$("$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -c "already done" || true)
    [ "$n" = "$N_EDITS" ] && echo "api edits: $n of $N_EDITS in place" || { echo "api edits: $n of $N_EDITS in place"; ok=0; }
    r=$(cd "$API" && "$PHP" artisan tinker --execute="echo Illuminate\\Support\\Facades\\Schema::hasTable('amendments') && Illuminate\\Support\\Facades\\Schema::hasTable('amendment_notes') && Illuminate\\Support\\Facades\\Schema::hasColumn('booking_passengers','amendment_status') ? 'tables ok ' : 'tables MISSING ', App\\Domains\\Amendments\\Models\\Amendment::count();" 2>&1 | tail -1)
    case "$r" in "tables ok"*) echo "api: $r";; *) echo "api: $r"; ok=0;; esac
    (cd "$API" && "$PHP" artisan route:list --path=amendment 2>/dev/null | grep -c "amendment") | sed 's/^/api routes: /'
    (cd "$API" && "$PHP" artisan schedule:list 2>/dev/null | grep -q "amendments:follow-up\|AmendmentFollowUps") && echo "schedule: follow-up every 15 minutes" || { echo "schedule: follow-up missing"; ok=0; }
    (cd "$API" && "$PHP" artisan amendments:follow-up 2>&1 | tail -1) | sed 's/^/follow-up run: /'
    grep -q "FmtAmendmentDeskPage" "$S/assets/$(main_bundle)" && echo "site: screens in $(main_bundle)" || { echo "site: screens missing"; ok=0; }
    grep -q "$JS?v=$NEWV" "$S/index.html" && echo "site: $JS new version loaded" || { echo "site: $JS not updated"; ok=0; }
    c=$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "https://$APIHOST/api/admin/amendments" || true)
    echo "$c desk without login (401 expected)"; [ "$c" = 401 ] || ok=0
    for u in "https://$HOST/" "https://$HOST/amendments" "https://$HOST/amendment-desk" "https://$HOST/assets/$(main_bundle)" "https://$HOST/$JS?v=$NEWV"; do
      c=$(curl -s -o /dev/null -w '%{http_code}' "$u"); echo "$c $u"; [ "$c" = 200 ] || ok=0
    done
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
