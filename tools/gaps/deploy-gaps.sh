#!/bin/bash
# FyndMyTrip "TripJack gaps" release (Dec 31 2026). What it adds is in HANDOFF.md.
# Five database changes (migrations 2024_02_01_000210 .. 000214): new tables and new
# nullable or defaulted columns only; nothing existing is changed or removed.
#  1. API: the new files in new-api-files.txt and anchored edits (edits-gaps.json).
#  2. Site: site/patch_gaps.py (routes, menu, page slots, fmt-gaps.js, seo/pages.json), then site/name_bundle.py.
#   bash deploy-gaps.sh demo|live check|backup|apply|verify
# Upload gaps.tgz to ~/deploy-uploads/, then: mkdir -p gaps && tar xzf gaps.tgz -C gaps
# Rollback (in this order):
#   cd <top>/site && tar xzf ~/deploy-backups/gaps-<env>/site.tgz && rm -f fmt-gaps.js
#   cd <top>/api && php artisan migrate:rollback --step=5 --force && tar xzf ~/deploy-backups/gaps-<env>/api.tgz \
#     && rm -f $(cat ~/deploy-uploads/gaps/new-api-files.txt) && php artisan optimize:clear
#   (database as it was: ~/deploy-backups/gaps-<env>/db.sql.gz)
set -euo pipefail
U=$HOME/deploy-uploads/gaps
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com; HOST=demo.fyndmytrip.com; APIHOST=api-demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com; HOST=fyndmytrip.com; APIHOST=api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$TOP/site
API=$TOP/api
B=$HOME/deploy-backups/gaps-$1
MIGS="2024_02_01_000210_create_partner_finance_gaps 2024_02_01_000211_create_user_notifications 2024_02_01_000212_create_booking_finder_and_downloads 2024_02_01_000213_add_partner_staff_controls 2024_02_01_000214_create_staff_mailboxes"
NEW_API=$(cat "$U/new-api-files.txt")
EDITS=edits-gaps.json
N_EDITS=$(python3 -c "import json,sys;print(len(json.load(open(sys.argv[1]))))" "$U/$EDITS")
EDIT_FILES=$(python3 -c "import json,sys;print(' '.join(sorted({e['file'] for e in json.load(open(sys.argv[1]))})))" "$U/$EDITS")
PAGES="gst-claims credit-bills tds-centre account-managers booking-finder download-centre partner-staff mailbox my-earnings gst-match credit-suggestions"
sha() { sha256sum "$1" | cut -d' ' -f1; }
main_bundle() { grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1; }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-gaps && echo "upload: OK"
    [ -d "$S" ] && [ -f "$API/artisan" ] || { echo "folders $S / $API not found: stop and check"; exit 1; }
    for f in $NEW_API; do
      if [ ! -f "$API/$f" ]; then :
      elif [ "$(sha "$API/$f")" = "$(sha "$U/api/$f")" ]; then echo "api $f: already this version"
      else echo "api $f exists with other content: stop and check"; exit 1; fi
    done
    echo "api: $(echo "$NEW_API" | wc -w) new files checked"
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | tail -3 || { echo "api edits: stop and check"; exit 1; }
    (cd "$API" && "$PHP" artisan migrate:status 2>/dev/null | grep -c "Pending" || true) | sed 's/^/migrations pending before this release: /'
    python3 "$U/site/patch_gaps.py" "$S" --check
    echo "site bundle now: $(main_bundle)"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" index.html seo/shell.html seo/pages.json robots.txt assets/*.js; gzip -t "$B/site.tgz"; }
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
    for m in $MIGS; do (cd "$API" && "$PHP" artisan migrate --force --path="database/migrations/$m.php" 2>&1 | tail -1); done
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null) && echo "api caches cleared"
    python3 "$U/site/patch_gaps.py" "$S"
    python3 "$U/site/name_bundle.py" "$S"
    cp "$S/assets/$(main_bundle)" /tmp/gaps-check.mjs
    if command -v node >/dev/null; then node --check /tmp/gaps-check.mjs || { echo "BUNDLE SYNTAX ERROR: restoring site.tgz"; (cd "$S" && tar xzf "$B/site.tgz" && rm -f fmt-gaps.js); exit 1; }; fi
    rm -f /tmp/gaps-check.mjs
    echo "site bundle now: $(main_bundle)"
    echo APPLY-OK;;
  verify)
    ok=1
    for f in $NEW_API; do [ -f "$API/$f" ] || { echo "api $f: missing"; ok=0; }; done
    n=$("$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -c "already done" || true)
    echo "api edits: $n of $N_EDITS in place"; [ "$n" = "$N_EDITS" ] || ok=0
    r=$(cd "$API" && "$PHP" artisan tinker --execute="\$s='Illuminate\\Support\\Facades\\Schema'; \$t=['commission_gst_claims','tds_certificates','user_notifications','saved_filters','report_downloads','staff_mailboxes']; \$m=array_filter(\$t, fn(\$x)=>!\$s::hasTable(\$x)); \$c=\$s::hasColumn('wallets','low_balance_alert_below') && \$s::hasColumn('users','daily_booking_limit') && \$s::hasColumn('bookings','supplier_pcc'); echo (\$m || !\$c) ? 'MISSING '.implode(',', \$m) : 'tables ok';" 2>&1 | tail -1)
    case "$r" in "tables ok"*) echo "api: $r";; *) echo "api: $r"; ok=0;; esac
    for j in wallet:low-balance-alerts commission-gst:statements credit:statements notifications:prune downloads:prune; do
      (cd "$API" && "$PHP" artisan schedule:list 2>/dev/null | grep -q "$j") && echo "api: $j scheduled" || { echo "api: $j not in the schedule"; ok=0; }
    done
    for p in credit-bills gst-claims tds-centre partner-dashboard/extras notifications/count booking-finder downloads partner-staff mailbox/settings my-earnings gst-match credit-suggestions; do
      c=$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "https://$APIHOST/api/$p" || true)
      echo "$c /api/$p without login (401 expected)"; [ "$c" = 401 ] || ok=0
    done
    grep -q "FmtGapsPage" "$S/assets/$(main_bundle)" && [ -f "$S/fmt-gaps.js" ] && grep -q "fmt-gaps.js" "$S/index.html" && echo "site: screens in $(main_bundle)" || { echo "site: screens missing"; ok=0; }
    for u in "https://$HOST/" "https://$HOST/fmt-gaps.js" "https://$HOST/assets/$(main_bundle)" $(for p in $PAGES; do echo "https://$HOST/$p"; done); do
      c=$(curl -s -o /dev/null -w '%{http_code}' "$u"); echo "$c $u"; [ "$c" = 200 ] || ok=0
    done
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
