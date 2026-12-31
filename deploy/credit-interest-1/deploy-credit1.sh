#!/bin/bash
# FyndMyTrip credit-interest-1 (Dec 31 2026): interest on overdue partner credit,
# as the Partner terms already say (18% a year from the due date until paid).
# One database change: new table credit_interest_accruals (migration 2024_02_01_000203).
#  1. API: 5 new files (migration, model, service, nightly command credit:accrue-interest,
#     config/credit.php) and anchored edits (edits-credit1.json): the nightly job at 00:20,
#     Charge / Waive endpoints on the Credit API (money approvals apply, kind credit_interest),
#     overdue_interest on every wallet answer.
#     Nothing is taken automatically: interest builds up as a record until staff charge it.
#  2. Site: Credit page due-date cell shows the interest with Charge / Waive; partners see the
#     interest on their wallet page (site/patch_credit_interest.py, then site/name_bundle.py).
#   bash deploy-credit1.sh demo|live check|backup|apply|verify
# Upload credit1.tgz to ~/deploy-uploads/, then: mkdir -p credit1 && tar xzf credit1.tgz -C credit1
# Rollback: cd <top>/site && tar xzf ~/deploy-backups/credit1-<env>/site.tgz   (old bundle files are kept)
#           cd <top>/api && php artisan migrate:rollback --step=1 --force && tar xzf ~/deploy-backups/credit1-<env>/api.tgz \
#             && rm -f <the 5 new files> && php artisan optimize:clear
set -euo pipefail
U=$HOME/deploy-uploads/credit1
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com; HOST=demo.fyndmytrip.com; APIHOST=api-demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com; HOST=fyndmytrip.com; APIHOST=api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$TOP/site
API=$TOP/api
B=$HOME/deploy-backups/credit1-$1
MIG=database/migrations/2024_02_01_000203_create_credit_interest_accruals.php
NEW_API="app/Domains/Wallet/Models/CreditInterestAccrual.php app/Domains/Wallet/Services/CreditInterestService.php app/Console/Commands/AccrueCreditInterest.php config/credit.php $MIG"
EDITS=edits-credit1.json
N_EDITS=$(python3 -c "import json,sys;print(len(json.load(open(sys.argv[1]))))" "$U/$EDITS")
EDIT_FILES=$(python3 -c "import json,sys;print(' '.join(sorted({e['file'] for e in json.load(open(sys.argv[1]))})))" "$U/$EDITS")
sha() { sha256sum "$1" | cut -d' ' -f1; }
main_bundle() { grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1; }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-credit1 && echo "upload: OK"
    [ -d "$S" ] && [ -f "$API/artisan" ] || { echo "folders $S / $API not found: stop and check"; exit 1; }
    for f in $NEW_API; do
      if [ ! -f "$API/$f" ]; then echo "api $f: new file, OK"
      elif [ "$(sha "$API/$f")" = "$(sha "$U/api/$f")" ]; then echo "api $f: already this version"
      else echo "api $f exists with other content: stop and check"; exit 1; fi
    done
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | tail -3 || { echo "api edits: stop and check"; exit 1; }
    (cd "$API" && "$PHP" artisan migrate:status 2>/dev/null | grep -c "Pending" || true) | sed 's/^/migrations pending before this release: /'
    python3 "$U/site/patch_credit_interest.py" "$S" --check
    echo "site bundle now: $(main_bundle)"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" index.html seo/shell.html assets/*.js; gzip -t "$B/site.tgz"; }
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
    python3 "$U/site/patch_credit_interest.py" "$S"
    python3 "$U/site/name_bundle.py" "$S"
    cp "$S/assets/$(main_bundle)" /tmp/credit1-check.mjs
    if command -v node >/dev/null; then node --check /tmp/credit1-check.mjs || { echo "BUNDLE SYNTAX ERROR: restoring site.tgz"; (cd "$S" && tar xzf "$B/site.tgz"); exit 1; }; fi
    rm -f /tmp/credit1-check.mjs
    echo "site bundle now: $(main_bundle)"
    echo APPLY-OK;;
  verify)
    ok=1
    for f in $NEW_API; do [ -f "$API/$f" ] && echo "api $f: in place" || { echo "api $f: missing"; ok=0; }; done
    n=$("$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -c "already done" || true)
    [ "$n" = "$N_EDITS" ] && echo "api edits: $n of $N_EDITS in place" || { echo "api edits: $n of $N_EDITS in place"; ok=0; }
    r=$(cd "$API" && "$PHP" artisan tinker --execute="echo Illuminate\\Support\\Facades\\Schema::hasTable('credit_interest_accruals') ? 'table ok ' : 'table MISSING ', App\\Domains\\Wallet\\Models\\CreditInterestAccrual::count();" 2>&1 | tail -1)
    case "$r" in "table ok"*) echo "api: $r";; *) echo "api: $r"; ok=0;; esac
    (cd "$API" && "$PHP" artisan credit:accrue-interest 2>&1 | tail -1)
    (cd "$API" && "$PHP" artisan schedule:list 2>/dev/null | grep -q "credit:accrue-interest") && echo "api: nightly job scheduled" || { echo "api: nightly job not in the schedule"; ok=0; }
    (cd "$API" && "$PHP" artisan route:list --path=interest 2>/dev/null | grep -c "interest") | sed 's/^/api routes: /'
    c=$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' -X POST "https://$APIHOST/api/credit/1/interest/charge" || true)
    echo "$c charge without login (401 expected)"; [ "$c" = 401 ] || ok=0
    grep -q "FmtCreditDueCell" "$S/assets/$(main_bundle)" && grep -q "FmtMyCreditInterest" "$S/assets/$(main_bundle)" && echo "site: screens in $(main_bundle)" || { echo "site: screens missing"; ok=0; }
    for u in "https://$HOST/" "https://$HOST/credit-management" "https://$HOST/wallet" "https://$HOST/assets/$(main_bundle)"; do
      c=$(curl -s -o /dev/null -w '%{http_code}' "$u"); echo "$c $u"; [ "$c" = 200 ] || ok=0
    done
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
