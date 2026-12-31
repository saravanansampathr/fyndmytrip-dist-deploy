#!/bin/bash
# FyndMyTrip pax-names-1 (Dec 31 2026): passengers whose passport shows only one name.
# One database change (migration 2024_02_01_000202): new table airline_name_rules with
# 34 airlines and a default row, and booking_passengers.name_case / passport_name.
#  1. API: 4 new files (model, service, controller, migration) and 7 anchored edits
#     (edits-paxnames1.json): routes GET /flights/name-rules and /admin/airline-name-rules,
#     the two passenger fields, the flight hold filling names per airline for every leg.
#  2. Site: the "Passport has only one name" box on flight passengers and the page
#     /airline-name-rules (menu: Airline name rules), added to the bundle on the server
#     (site/patch_pax_names.py, then site/name_bundle.py); robots.txt.
#  3. Storefront (site/store, if present): js/pax-names.js and three edits in js/pages.js.
#   bash deploy-paxnames1.sh demo|live check|backup|apply|verify
# Upload paxnames1.tgz to ~/deploy-uploads/, then: mkdir -p paxnames1 && tar xzf paxnames1.tgz -C paxnames1
# Rollback: cd <top>/site && tar xzf ~/deploy-backups/paxnames1-<env>/site.tgz && rm -f store/js/pax-names.js
#           cd <top>/api && tar xzf ~/deploy-backups/paxnames1-<env>/api.tgz && php artisan migrate:rollback --step=1 --force \
#             && rm -f <the 4 new files> && php artisan optimize:clear
set -euo pipefail
U=$HOME/deploy-uploads/paxnames1
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com; HOST=demo.fyndmytrip.com; APIHOST=api-demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com; HOST=fyndmytrip.com; APIHOST=api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$TOP/site
API=$TOP/api
B=$HOME/deploy-backups/paxnames1-$1
MIG=database/migrations/2024_02_01_000202_create_airline_name_rules.php
NEW_API="app/Domains/Travellers/Models/AirlineNameRule.php app/Domains/Travellers/Services/SingleNameService.php app/Http/Controllers/Api/AirlineNameRuleController.php $MIG"
EDITS=edits-paxnames1.json
N_EDITS=$(python3 -c "import json,sys;print(len(json.load(open(sys.argv[1]))))" "$U/$EDITS")
EDIT_FILES=$(python3 -c "import json,sys;print(' '.join(sorted({e['file'] for e in json.load(open(sys.argv[1]))})))" "$U/$EDITS")
STORE=""; [ -f "$S/store/js/pages.js" ] && STORE="$S/store"
sha() { sha256sum "$1" | cut -d' ' -f1; }
main_bundle() { grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1; }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-paxnames1 && echo "upload: OK"
    [ -d "$S" ] && [ -f "$API/artisan" ] || { echo "folders $S / $API not found: stop and check"; exit 1; }
    for f in $NEW_API; do
      if [ ! -f "$API/$f" ]; then echo "api $f: new file, OK"
      elif [ "$(sha "$API/$f")" = "$(sha "$U/api/$f")" ]; then echo "api $f: already this version"
      else echo "api $f exists with other content: stop and check"; exit 1; fi
    done
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | tail -4 || { echo "api edits: stop and check"; exit 1; }
    (cd "$API" && "$PHP" artisan migrate:status 2>/dev/null | grep -c "Pending" || true) | sed 's/^/migrations pending before this release: /'
    python3 "$U/site/patch_pax_names.py" "$S" --check
    if [ -n "$STORE" ]; then python3 "$U/site/store/patch_store_paxnames.py" "$STORE" check; else echo "storefront: no site/store folder here, skipped"; fi
    echo "site bundle now: $(main_bundle)"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"
    EXTRA=""; [ -n "$STORE" ] && EXTRA="store/js/pages.js"
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" index.html seo/shell.html robots.txt assets/*.js $EXTRA; gzip -t "$B/site.tgz"; }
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
    python3 "$U/site/patch_pax_names.py" "$S"
    python3 "$U/site/name_bundle.py" "$S"
    cp "$S/assets/$(main_bundle)" /tmp/paxnames1-check.mjs
    if command -v node >/dev/null; then node --check /tmp/paxnames1-check.mjs || { echo "BUNDLE SYNTAX ERROR: restoring site.tgz"; (cd "$S" && tar xzf "$B/site.tgz"); exit 1; }; fi
    rm -f /tmp/paxnames1-check.mjs
    if [ -n "$STORE" ]; then cp "$U/site/store/pax-names.js" "$STORE/js/pax-names.js"; python3 "$U/site/store/patch_store_paxnames.py" "$STORE" apply; fi
    echo "site bundle now: $(main_bundle)"
    echo APPLY-OK;;
  verify)
    ok=1
    for f in $NEW_API; do [ -f "$API/$f" ] && echo "api $f: in place" || { echo "api $f: missing"; ok=0; }; done
    n=$("$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -c "already done" || true)
    [ "$n" = "$N_EDITS" ] && echo "api edits: $n of $N_EDITS in place" || { echo "api edits: $n of $N_EDITS in place"; ok=0; }
    r=$(cd "$API" && "$PHP" artisan tinker --execute="echo Illuminate\\Support\\Facades\\Schema::hasColumn('booking_passengers','passport_name') ? 'table ok ' : 'table MISSING ', App\\Domains\\Travellers\\Models\\AirlineNameRule::count(), ' rules';" 2>&1 | tail -1)
    case "$r" in "table ok"*) echo "api: $r";; *) echo "api: $r"; ok=0;; esac
    c=$(curl -s -o /tmp/paxnames1-rules.json -w '%{http_code}' -H 'Accept: application/json' "https://$APIHOST/api/flights/name-rules" || true)
    grep -q '"6E"' /tmp/paxnames1-rules.json && echo "$c name rules list (has IndiGo)" || { echo "$c name rules list: IndiGo missing"; ok=0; }; rm -f /tmp/paxnames1-rules.json
    c=$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "https://$APIHOST/api/admin/airline-name-rules" || true)
    echo "$c admin list without login (401 expected)"; [ "$c" = 401 ] || ok=0
    grep -q "FmtPaxNameCase" "$S/assets/$(main_bundle)" && grep -q "FmtAirlineNameRulesPage" "$S/assets/$(main_bundle)" && echo "site: screens in $(main_bundle)" || { echo "site: screens missing"; ok=0; }
    if [ -n "$STORE" ]; then
      [ -f "$STORE/js/pax-names.js" ] && python3 "$U/site/store/patch_store_paxnames.py" "$STORE" check | grep -c "already done" | grep -qx 3 && echo "storefront: in place" || { echo "storefront: missing"; ok=0; }
    fi
    for u in "https://$HOST/" "https://$HOST/flights" "https://$HOST/airline-name-rules" "https://$HOST/assets/$(main_bundle)"; do
      c=$(curl -s -o /dev/null -w '%{http_code}' "$u"); echo "$c $u"; [ "$c" = 200 ] || ok=0
    done
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
