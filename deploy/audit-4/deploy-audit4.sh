#!/bin/bash
# FyndMyTrip audit-4 (Dec 30 2026): money follow-ups from the 29 Dec audit. No database change.
#  1. API: 2 new files (app/Support/Ledger/AppendOnly.php, app/Domains/Audit/Services/BookingMoneyTrail.php)
#     and anchored edits (edits-audit4.json):
#     - optional total per 24 hours for each staff login's money limit (SEC-7); empty = as before
#     - every change to a booking's money written to the audit log with who, old and new (ACC-20)
#     - wallet ledger rows, invoices / credit notes and commission credits can't be changed or deleted (ACC-20)
#  2. Site: fmt-money-approvals.js ('Per day' boxes on the Money approvals page).
#   bash deploy-audit4.sh demo|live check|backup|apply|verify
# Upload audit4.tgz to ~/deploy-uploads/, then: mkdir -p audit4 && tar xzf audit4.tgz -C audit4
# Rollback: cd <top>/site && tar xzf ~/deploy-backups/audit4-<env>/site.tgz
#           cd <top>/api && tar xzf ~/deploy-backups/audit4-<env>/api.tgz && rm -f app/Support/Ledger/AppendOnly.php app/Domains/Audit/Services/BookingMoneyTrail.php && php artisan optimize:clear
set -euo pipefail
U=$HOME/deploy-uploads/audit4
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com; HOST=demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com; HOST=fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$TOP/site
API=$TOP/api
B=$HOME/deploy-backups/audit4-$1
NEW_API="app/Support/Ledger/AppendOnly.php app/Domains/Audit/Services/BookingMoneyTrail.php"
EDITS=edits-audit4.json
N_EDITS=$(python3 -c "import json,sys;print(len(json.load(open(sys.argv[1]))))" "$U/$EDITS")
EDIT_FILES=$(python3 -c "import json,sys;print(' '.join(sorted({e['file'] for e in json.load(open(sys.argv[1]))})))" "$U/$EDITS")
JS=fmt-money-approvals.js
NEWV=$(sha256sum "$U/site/$JS.new" 2>/dev/null | cut -c1-8 || true)
sha() { sha256sum "$1" | cut -d' ' -f1; }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-audit4 && echo "upload: OK"
    [ -d "$S" ] && [ -f "$API/artisan" ] || { echo "folders $S / $API not found: stop and check"; exit 1; }
    grep -q "scopeWithCheckedDomain" "$API/app/Domains/Tenancy/Models/Tenant.php" || { echo "audit 3 is not on this server: run it first"; exit 1; }
    for f in $NEW_API; do
      if [ ! -f "$API/$f" ]; then echo "api $f: new file, OK"
      elif [ "$(sha "$API/$f")" = "$(sha "$U/api/$f")" ]; then echo "api $f: already this version"
      else echo "api $f exists with other content: stop and check"; exit 1; fi
    done
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | tail -3 || { echo "api edits: stop and check"; exit 1; }
    case "$(sha "$S/$JS")" in
      "$(sha "$U/site/$JS.old")") echo "site $JS: the version this release replaces, OK";;
      "$(sha "$U/site/$JS.new")") echo "site $JS: already the new version";;
      *) echo "site $JS differs from both versions: stop and check"; exit 1;;
    esac
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" index.html seo/shell.html $JS; gzip -t "$B/site.tgz"; }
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
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null) && echo "api caches cleared"
    cp "$U/site/$JS.new" "$S/$JS"
    for f in index.html seo/shell.html; do [ -f "$S/$f" ] && sed -i -E "s#$JS\?v=[0-9a-f]+#$JS?v=$NEWV#g" "$S/$f"; done
    echo "site: $JS v=$NEWV"
    echo APPLY-OK;;
  verify)
    ok=1
    for f in $NEW_API; do [ -f "$API/$f" ] && echo "api $f: in place" || { echo "api $f: missing"; ok=0; }; done
    n=$("$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -c "already done" || true)
    [ "$n" = "$N_EDITS" ] && echo "api edits: $n of $N_EDITS in place" || { echo "api edits: $n of $N_EDITS in place"; ok=0; }
    r=$(cd "$API" && "$PHP" artisan tinker --execute="echo in_array(App\\Support\\Ledger\\AppendOnly::class, class_uses(App\\Domains\\Wallet\\Models\\WalletLedgerEntry::class)) ? 'locked' : 'open', ' ', App\\Domains\\Wallet\\Models\\WalletLedgerEntry::count();" 2>&1 | tail -1)
    case "$r" in locked*) echo "api: ledger rows locked, $r";; *) echo "api: $r"; ok=0;; esac
    [ "$(sha "$S/$JS")" = "$(sha "$U/site/$JS.new")" ] && grep -q "$JS?v=$NEWV" "$S/index.html" && echo "site: $JS new version loaded" || { echo "site: $JS not updated"; ok=0; }
    for u in "https://$HOST/" "https://$HOST/$JS?v=$NEWV"; do
      c=$(curl -s -o /dev/null -w '%{http_code}' "$u"); echo "$c $u"; [ "$c" = 200 ] || ok=0
    done
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
