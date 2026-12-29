#!/bin/bash
# FyndMyTrip audit 1 (Dec 29 2026): money and security fixes from the full audit, and full
# history on every profile. No database migration.
#  API (anchored edits, edits-audit1.json, 33 edits in 20 files; other releases' changes stay)
#   - Manual inventory hotel/bus bookings: staff only (customers could book without paying).
#   - A coupon can only be removed while the booking is held; coupon routes take the booking lock.
#   - Paid visas can't be self-cancelled; non-refundable fares quote 0 back.
#   - Payment-offer cashback: one offer a booking, capped at the margin left, kept back on cancel.
#   - Commission ceiling takes out coupon and points; wallet checkout counts the credit limit.
#   - Supplier cost and margin on bookings: accounts level only; catalogue cost: our staff only.
#   - Coupon row locked at redeem; one bank reference (UTR) can't be sent or approved twice.
#   - P&L net profit leaves out cancelled/refunded bookings and the GST inside markup.
#   - New app/Domains/Reporting/Services/ProfileHistoryService.php and the
#     /admin/profiles/{accounts|users|travellers}/{id}/history routes.
#  Website (portal logins): fmt-profile.js gets the "Full history" section (site/profile).
#   bash deploy-audit1.sh demo|live check|backup|apply|verify
# Upload audit1.tgz to ~/deploy-uploads/, then: mkdir -p audit1 && tar xzf audit1.tgz -C audit1
# Rollback: cd <top>/site && tar xzf ~/deploy-backups/audit1-<env>/site.tgz
#           cd <top>/api && tar xzf ~/deploy-backups/audit1-<env>/api.tgz && rm -f app/Domains/Reporting/Services/ProfileHistoryService.php && php artisan optimize:clear
set -euo pipefail
U=$HOME/deploy-uploads/audit1
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$TOP/site
API=$TOP/api
B=$HOME/deploy-backups/audit1-$1
NEW_API=app/Domains/Reporting/Services/ProfileHistoryService.php
EDITS=edits-audit1.json
N_EDITS=$(python3 -c "import json,sys;print(len(json.load(open(sys.argv[1]))))" "$U/$EDITS")
EDIT_FILES=$(python3 -c "import json,sys;print(' '.join(sorted({e['file'] for e in json.load(open(sys.argv[1]))})))" "$U/$EDITS")
sha() { sha256sum "$1" | cut -d' ' -f1; }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-audit1 && echo "upload: OK"
    [ -d "$S" ] && [ -f "$API/artisan" ] || { echo "folders $S / $API not found: stop and check"; exit 1; }
    if [ ! -f "$API/$NEW_API" ]; then echo "api ProfileHistoryService.php: new file, OK"
    elif [ "$(sha "$API/$NEW_API")" = "$(sha "$U/api/$NEW_API")" ]; then echo "api ProfileHistoryService.php: already this version"
    else echo "api ProfileHistoryService.php exists with other content: stop and check"; exit 1; fi
    grep -q "function account(" "$API/app/Http/Controllers/Api/ProfileController.php" || { echo "profile pages (profile-1) are not on this server: stop and check"; exit 1; }
    grep -q "class PaymentOfferService" "$API/app/Domains/PaymentOffers/Services/PaymentOfferService.php" 2>/dev/null || { echo "payment offers (payment-offers-1) are not on this server: stop and check"; exit 1; }
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | tail -3 || { echo "api edits: stop and check"; exit 1; }
    python3 "$U/site/profile/patch_profile.py" "$S" check
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" index.html seo/shell.html fmt-profile.js; gzip -t "$B/site.tgz"; }
    [ -f "$B/api.tgz" ] || { tar czf "$B/api.tgz" -C "$API" $EDIT_FILES; gzip -t "$B/api.tgz"; }
    if [ ! -f "$B/db.sql.gz" ]; then
      CNF=$(mktemp); DB=$(cd "$API" && "$PHP" "$TOP/tools/write_mycnf.php" "$CNF")
      mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"; rm -f "${CNF:?}"
      echo "db.sql.gz last line: $(zcat "$B/db.sql.gz" | tail -1)"
    fi
    chmod 600 "$B"/*; ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] && [ -f "$B/api.tgz" ] && [ -f "$B/db.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }
    mkdir -p "$(dirname "$API/$NEW_API")"
    cp "$U/api/$NEW_API" "$API/$NEW_API"
    "$PHP" "$U/apply_edits.php" "$API" apply "$EDITS" | tail -2
    for f in $EDIT_FILES $NEW_API; do "$PHP" -l "$API/$f" >/dev/null || { echo "PHP ERROR in $f: restoring api.tgz"; tar xzf "$B/api.tgz" -C "$API"; rm -f "$API/$NEW_API"; exit 1; }; done
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null) && echo "api caches cleared"
    python3 "$U/site/profile/patch_profile.py" "$S"
    echo APPLY-OK;;
  verify)
    ok=1
    [ -f "$API/$NEW_API" ] && echo "api ProfileHistoryService.php: in place" || { echo "api ProfileHistoryService.php: missing"; ok=0; }
    n=$("$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -c "already done" || true)
    [ "$n" = "$N_EDITS" ] && echo "api edits: $n of $N_EDITS in place" || { echo "api edits: $n of $N_EDITS in place"; ok=0; }
    r=$(cd "$API" && "$PHP" artisan route:list --path=admin/profiles 2>/dev/null | grep -c "history" || true)
    [ "$r" = "3" ] && echo "api history routes: 3" || { echo "api history routes: $r of 3"; ok=0; }
    grep -q 'Full history' "$S/fmt-profile.js" && echo "fmt-profile.js: full history in place" || { echo "fmt-profile.js: no full history"; ok=0; }
    for h in index.html seo/shell.html; do grep -q 'fmt-profile.js' "$S/$h" && echo "$h: script tag OK" || { echo "$h: NOT OK"; ok=0; }; done
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
