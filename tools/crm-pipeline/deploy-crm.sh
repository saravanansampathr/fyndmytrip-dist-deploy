#!/bin/bash
# FyndMyTrip "CRM lead to cash" release (Jan 2027). What it adds is in HANDOFF.md.
# Goes on AFTER the TripJack gaps release (gaps-1); check stops if gaps-1 is not on the server.
# One database change (migration 2024_02_01_000220): new tables and new columns with defaults on
# marketing_leads; nothing existing is changed or removed.
#  1. API: the new files in new-api-files.txt and anchored edits (edits-crm.json).
#  2. Site: site/patch_crm.py (routes, menu, fmt-crm.js, seo/pages.json), then site/name_bundle.py.
#   bash deploy-crm.sh demo|live check|backup|apply|verify
# Upload crm.tgz to ~/deploy-uploads/, then: mkdir -p crm && tar xzf crm.tgz -C crm
# Rollback (in this order):
#   cd <top>/site && tar xzf ~/deploy-backups/crm-<env>/site.tgz && rm -f fmt-crm.js
#   cd <top>/api && php artisan migrate:rollback --step=1 --force && tar xzf ~/deploy-backups/crm-<env>/api.tgz \
#     && rm -f $(cat ~/deploy-uploads/crm/new-api-files.txt) && php artisan optimize:clear
#   (database as it was: ~/deploy-backups/crm-<env>/db.sql.gz)
set -euo pipefail
U=$HOME/deploy-uploads/crm
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com; HOST=demo.fyndmytrip.com; APIHOST=api-demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com; HOST=fyndmytrip.com; APIHOST=api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$TOP/site
API=$TOP/api
B=$HOME/deploy-backups/crm-$1
MIG=2024_02_01_000220_create_crm_lead_to_cash
NEW_API=$(cat "$U/new-api-files.txt")
EDITS=edits-crm.json
N_EDITS=$(python3 -c "import json,sys;print(len(json.load(open(sys.argv[1]))))" "$U/$EDITS")
EDIT_FILES=$(python3 -c "import json,sys;print(' '.join(sorted({e['file'] for e in json.load(open(sys.argv[1]))})))" "$U/$EDITS")
sha() { sha256sum "$1" | cut -d' ' -f1; }
main_bundle() { grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1; }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-crm && echo "upload: OK"
    [ -d "$S" ] && [ -f "$API/artisan" ] || { echo "folders $S / $API not found: stop and check"; exit 1; }
    [ -f "$API/database/migrations/2024_02_01_000214_create_staff_mailboxes.php" ] && grep -q FmtGapsPage "$S/assets/$(main_bundle)" \
      || { echo "the TripJack gaps release (gaps-1) is not on this server yet: put it on first"; exit 1; }
    for f in $NEW_API; do
      if [ ! -f "$API/$f" ]; then :
      elif [ "$(sha "$API/$f")" = "$(sha "$U/api/$f")" ]; then echo "api $f: already this version"
      else echo "api $f exists with other content: stop and check"; exit 1; fi
    done
    echo "api: $(echo "$NEW_API" | wc -w) new files checked"
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | tail -3 || { echo "api edits: stop and check"; exit 1; }
    (cd "$API" && "$PHP" artisan migrate:status 2>/dev/null | grep -c "Pending" || true) | sed 's/^/migrations pending before this release: /'
    python3 "$U/site/patch_crm.py" "$S" --check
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
    for f in $EDIT_FILES $NEW_API; do
      case "$f" in *.php) "$PHP" -l "$API/$f" >/dev/null || { echo "PHP ERROR in $f: restoring api.tgz"; tar xzf "$B/api.tgz" -C "$API"; rm -f $(for n in $NEW_API; do echo "$API/$n"; done); exit 1; };; esac
    done
    (cd "$API" && "$PHP" artisan migrate --force --path="database/migrations/$MIG.php" 2>&1 | tail -1)
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null) && echo "api caches cleared"
    python3 "$U/site/patch_crm.py" "$S"
    python3 "$U/site/name_bundle.py" "$S"
    cp "$S/assets/$(main_bundle)" /tmp/crm-check.mjs
    if command -v node >/dev/null; then node --check /tmp/crm-check.mjs || { echo "BUNDLE SYNTAX ERROR: restoring site.tgz"; (cd "$S" && tar xzf "$B/site.tgz" && rm -f fmt-crm.js); exit 1; }; fi
    rm -f /tmp/crm-check.mjs
    echo "site bundle now: $(main_bundle)"
    echo APPLY-OK;;
  verify)
    ok=1
    for f in $NEW_API; do [ -f "$API/$f" ] || { echo "api $f: missing"; ok=0; }; done
    n=$("$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -c "already done" || true)
    echo "api edits: $n of $N_EDITS in place"; [ "$n" = "$N_EDITS" ] || ok=0
    r=$(cd "$API" && "$PHP" artisan tinker --execute="\$s='Illuminate\\Support\\Facades\\Schema'; echo (\$s::hasTable('payment_requests') && \$s::hasTable('lead_activities') && \$s::hasColumn('marketing_leads','stage')) ? 'tables ok' : 'MISSING';" 2>&1 | tail -1)
    case "$r" in "tables ok"*) echo "api: $r";; *) echo "api: $r"; ok=0;; esac
    (cd "$API" && "$PHP" artisan schedule:list 2>/dev/null | grep -q "crm:payment-requests") && echo "api: crm:payment-requests scheduled" || { echo "api: crm:payment-requests not in the schedule"; ok=0; }
    for p in leads/1 payment-requests payment-requests/form-options; do
      c=$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "https://$APIHOST/api/$p" || true)
      echo "$c /api/$p without login (401 expected)"; [ "$c" = 401 ] || ok=0
    done
    c=$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "https://$APIHOST/api/public/pay/$(printf 'x%.0s' $(seq 40))" || true)
    echo "$c /api/public/pay/<unknown link> (404 expected)"; [ "$c" = 404 ] || ok=0
    grep -q "FmtCrmPage" "$S/assets/$(main_bundle)" && [ -f "$S/fmt-crm.js" ] && grep -q "fmt-crm.js" "$S/index.html" && echo "site: screens in $(main_bundle)" || { echo "site: screens missing"; ok=0; }
    for u in "https://$HOST/" "https://$HOST/fmt-crm.js" "https://$HOST/assets/$(main_bundle)" "https://$HOST/admin/leads" "https://$HOST/admin/leads/1" "https://$HOST/payment-requests" "https://$HOST/pay/$(printf 'x%.0s' $(seq 40))"; do
      c=$(curl -s -o /dev/null -w '%{http_code}' "$u"); echo "$c $u"; [ "$c" = 200 ] || ok=0
    done
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
