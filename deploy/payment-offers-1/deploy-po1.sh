#!/bin/bash
# FyndMyTrip payment charges and offers 1 (Dec 28 2026). One database migration (3 new tables, 5 new coupon columns).
#  API
#   - Payment charge per gateway, method and service, separately for B2C and B2B. Both "customer pays"
#     switches start OFF: nothing changes for customers until a super admin switches one on.
#     UPI and RuPay debit are never charged; a cheaper real method refunds the difference after payment.
#   - Payment offers (bank, card, wallet; Razorpay offer ids, Cashfree offer codes), wallet cashback
#     only when paid the right way, coupon extras (first booking only, cap, payment method lock).
#   - GET /payments/charges, /payments/offers; admin /admin/payment-charges..., /admin/payment-offers...,
#     /admin/coupons/{id}/extras (money switches need a super admin).
#   New files in api/; shared files changed by anchored edits (edits.json), so other releases stay.
#  Website
#   - fmt-pay-offers.js (payment step: charge per method, offers, confirm before paying with a charge)
#     and admin pages /payment-charges, /payment-offers (site/patch_payment_offers.py, then name_bundle.py).
#   bash deploy-po1.sh demo|live check|backup|apply|verify
# Upload po1.tgz to ~/deploy-uploads/, then: mkdir -p po1 && tar xzf po1.tgz -C po1
# Rollback: cd <site> && tar xzf ~/deploy-backups/po1-<env>/site.tgz && rm -f fmt-pay-offers.js
#           cd <api> && tar xzf ~/deploy-backups/po1-<env>/api.tgz && php artisan migrate:rollback --step=1 --force
#           then remove the new files listed in api/ and run php artisan optimize:clear
set -euo pipefail
U=$HOME/deploy-uploads/po1
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$TOP/site
API=$TOP/api
B=$HOME/deploy-backups/po1-$1
NEW_FILES=$(cd "$U/api" && find . -type f | sed 's#^\./##' | sort)
EDITED=$(python3 -c "import json,sys;print(' '.join(sorted({e['file'] for e in json.load(open(sys.argv[1]))})))" "$U/edits.json")
N_EDITS=$(python3 -c "import json,sys;print(len(json.load(open(sys.argv[1]))))" "$U/edits.json")
main_bundle() { grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1; }
artisan() { (cd "$API" && "$PHP" artisan "$@"); }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-po1 && echo "upload: OK"
    [ -d "$S" ] && [ -f "$API/artisan" ] || { echo "folders $S / $API not found: stop and check"; exit 1; }
    for f in $NEW_FILES; do
      if [ -f "$API/$f" ] && ! cmp -s "$API/$f" "$U/api/$f"; then echo "api $f EXISTS AND DIFFERS: stop and check"; exit 1; fi
    done
    echo "api new files: none clash"
    "$PHP" "$U/apply_edits.php" "$API" check | tail -1 || { echo "api edits: stop and check"; exit 1; }
    grep -q 'class PaymentCharges' "$API/app/Domains/BookingAccounts/Services/PaymentCharges.php" && echo "booking accounts (needed first): in place" || { echo "booking accounts release missing: stop and check"; exit 1; }
    T=$(mktemp -d); mkdir -p "$T/assets" "$T/seo"; MAIN=$(main_bundle)
    cp "$S/index.html" "$T/"; cp "$S/seo/shell.html" "$T/seo/"; cp "$S/assets/$MAIN" "$T/assets/"
    python3 "$U/site/patch_payment_offers.py" "$T" check || { rm -rf "${T:?}"; echo "site: the bundle changed, stop and check"; exit 1; }
    rm -rf "${T:?}"
    artisan migrate:status 2>/dev/null | grep -q 000200_create_payment_charges && echo "migration 000200: already run" || echo "migration 000200: will run"
    echo "site bundle now: $MAIN"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"
    EXTRA=""; [ -f fmt-pay-offers.js ] && EXTRA=fmt-pay-offers.js
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" index.html seo/shell.html seo/pages.json robots.txt assets $EXTRA 2>/dev/null || tar czf "$B/site.tgz" index.html seo/shell.html assets $EXTRA; gzip -t "$B/site.tgz"; }
    [ -f "$B/api.tgz" ] || { tar czf "$B/api.tgz" -C "$API" $EDITED; gzip -t "$B/api.tgz"; }
    if [ ! -f "$B/db.sql.gz" ]; then
      CNF=$(mktemp); trap 'rm -f "$CNF"' EXIT
      DB=$(cd "$API" && "$PHP" "$TOP/tools/write_mycnf.php" "$CNF")
      mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"
      gunzip -c "$B/db.sql.gz" | tail -1 | grep -q 'Dump completed' || { rm -f "$B/db.sql.gz"; echo "database backup incomplete"; exit 1; }
    fi
    chmod 600 "$B"/*; ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] && [ -f "$B/api.tgz" ] && [ -f "$B/db.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }
    for f in $NEW_FILES; do "$PHP" -l "$U/api/$f" >/dev/null; done
    for f in $NEW_FILES; do mkdir -p "$API/$(dirname "$f")"; cp "$U/api/$f" "$API/$f"; done
    "$PHP" "$U/apply_edits.php" "$API" apply | tail -1
    for f in $EDITED; do "$PHP" -l "$API/$f" >/dev/null || { echo "$f DOES NOT PARSE: restoring api.tgz"; tar xzf "$B/api.tgz" -C "$API"; exit 1; }; done
    artisan migrate --force || { echo "MIGRATION FAILED: restoring api.tgz (the database copy is in $B/db.sql.gz)"; tar xzf "$B/api.tgz" -C "$API"; for f in $NEW_FILES; do rm -f "$API/$f"; done; artisan optimize:clear >/dev/null; exit 1; }
    artisan optimize:clear >/dev/null; echo "api: updated, migrated, caches cleared"
    python3 "$U/site/patch_payment_offers.py" "$S"
    python3 "$U/site/name_bundle.py" "$S"
    MAIN=$(main_bundle)
    if command -v node >/dev/null && ! node --check "$S/assets/$MAIN" 2>/dev/null; then echo "NEW BUNDLE DOES NOT PARSE: restoring site.tgz"; (cd "$S" && tar xzf "$B/site.tgz"); exit 1; fi
    for p in payment-charges payment-offers; do
      [ -f "$S/seo/pages.json" ] && python3 - "$S/seo/pages.json" "/$p" <<'PY'
import json, sys
f, path = sys.argv[1], sys.argv[2]
d = json.load(open(f))
changed = False
for key in ('routes', 'private'):
    lst = d.get(key) if isinstance(d, dict) else None
    if isinstance(lst, list) and path not in lst:
        lst.append(path); changed = True
if changed:
    json.dump(d, open(f, 'w'), ensure_ascii=False, indent=4); print('seo/pages.json: added', path)
PY
    done
    echo "site bundle: $MAIN"; echo APPLY-OK;;
  verify)
    ok=1
    for f in $NEW_FILES; do cmp -s "$API/$f" "$U/api/$f" || { echo "api $f: NOT the new version"; ok=0; }; done
    n=$("$PHP" "$U/apply_edits.php" "$API" check | grep -c "already done" || true)
    [ "$n" = "$N_EDITS" ] && echo "api edits: $n of $N_EDITS in place" || { echo "api edits: $n of $N_EDITS in place"; ok=0; }
    r=$(artisan route:list --path=payment 2>/dev/null | grep -cE "payment-charges|payment-offers|payments/charges|payments/offers" || true)
    [ "$r" -ge 8 ] && echo "api routes: $r payment charge / offer routes" || { echo "api routes: only $r"; ok=0; }
    artisan migrate:status 2>/dev/null | grep 000200_create_payment_charges | grep -q Ran && echo "migration 000200: ran" || { echo "migration 000200: NOT run"; ok=0; }
    sw=$(cd "$API" && "$PHP" -r 'require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); $s=app(App\Domains\Payments\Services\PaymentChargeService::class)->settings(); echo ($s["b2c_customer_pays"]?"B2C on":"B2C off")." / ".($s["b2b_customer_pays"]?"B2B on":"B2B off");')
    echo "customer pays switches: $sw"
    MAIN=$(main_bundle)
    grep -q FmtPayChargesPage "$S/assets/$MAIN" && echo "admin pages: in $MAIN" || { echo "admin pages: MISSING"; ok=0; }
    [ -f "$S/fmt-pay-offers.js" ] && echo "fmt-pay-offers.js: in place" || { echo "fmt-pay-offers.js: missing"; ok=0; }
    for h in index.html seo/shell.html; do grep -q "fmt-pay-offers.js?v=" "$S/$h" && grep -q "$MAIN" "$S/$h" && echo "$h: script tag and bundle OK" || { echo "$h: NOT updated"; ok=0; }; done
    for tag in fmt-assistant fmt-guard fmt-money-approvals fmt-manage-booking fmt-tracking fmt-agent-price fmt-profile fmt-booking-accounts; do grep -q "$tag" "$S/index.html" && echo "index.html keeps $tag"; done
    grep -q 'fyndmytrip legal pages layer' "$S/assets/$MAIN" && echo "legal pages layer: kept"
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
