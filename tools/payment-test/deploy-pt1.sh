#!/bin/bash
# FyndMyTrip payment test 1 (Dec 29 2026): test payments on demo. No database migration.
#  API
#   - Failed and abandoned payment attempts go on the booking's activity (POST /payments/checkout/{id}/closed,
#     Razorpay payment.failed webhook, Cashfree return page); the customer sees the gateway's reason.
#     The booking stays on hold; nothing else moves.
#   - A test server (not api.fyndmytrip.com) refuses live gateway keys, when saved and when paying.
#   - GET /payments/charges says per method: live, test or simulated (no keys).
#  Website: the payment step shows the gateway's test card, UPI and net banking details on a test site only.
#  Demo only: routes.php apply puts card, UPI and net banking on Razorpay, wallet on Cashfree.
#   bash deploy-pt1.sh demo|live check|backup|apply|verify|routes-show|routes-apply|diag
# Upload pt1.tgz to ~/deploy-uploads/, then: mkdir -p pt1 && tar xzf pt1.tgz -C pt1
# Rollback: cd <site> && tar xzf ~/deploy-backups/pt1-<env>/site.tgz
#           cd <api> && tar xzf ~/deploy-backups/pt1-<env>/api.tgz && rm -f app/Domains/Payments/Services/PaymentAttemptRecorder.php && php artisan optimize:clear
#           routes: restore ~/deploy-backups/pt1-<env>/routes.sql.gz (payment_method_routes table only)
set -euo pipefail
U=$HOME/deploy-uploads/pt1
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify|routes-show|routes-apply|diag"; exit 1;;
esac
S=$TOP/site
API=$TOP/api
B=$HOME/deploy-backups/pt1-$1
NEW=app/Domains/Payments/Services/PaymentAttemptRecorder.php
WHOLE=app/Http/Controllers/Api/PaymentOffersController.php
EDITED=$(python3 -c "import json,sys;print(' '.join(sorted({e['file'] for e in json.load(open(sys.argv[1]))})))" "$U/edits.json")
N_EDITS=$(python3 -c "import json,sys;print(len(json.load(open(sys.argv[1]))))" "$U/edits.json")
main_bundle() { grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1; }
artisan() { (cd "$API" && "$PHP" artisan "$@"); }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-pt1 && echo "upload: OK"
    [ -f "$API/artisan" ] && [ -f "$API/app/Domains/Payments/Services/PaymentChargeService.php" ] || { echo "payment-offers-1 is not on this server: stop and check"; exit 1; }
    if [ -f "$API/$NEW" ] && ! cmp -s "$API/$NEW" "$U/api/$NEW"; then echo "api $NEW exists and differs: stop and check"; exit 1; fi
    if cmp -s "$API/$WHOLE" "$U/was/PaymentOffersController.php"; then echo "api PaymentOffersController.php: payment-offers-1 version, will replace"
    elif cmp -s "$API/$WHOLE" "$U/api/$WHOLE"; then echo "api PaymentOffersController.php: already this version"
    else echo "api PaymentOffersController.php was changed by another release: stop and check"; exit 1; fi
    "$PHP" "$U/apply_edits.php" "$API" check | tail -1 || { echo "api edits: stop and check"; exit 1; }
    python3 "$U/site/patch_payment_offers.py" "$S" check
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" index.html seo/shell.html fmt-pay-offers.js; gzip -t "$B/site.tgz"; }
    [ -f "$B/api.tgz" ] || { tar czf "$B/api.tgz" -C "$API" $EDITED $WHOLE; gzip -t "$B/api.tgz"; }
    if [ ! -f "$B/routes.sql.gz" ]; then
      CNF=$(mktemp); trap 'rm -f "$CNF"' EXIT
      DB=$(cd "$API" && "$PHP" "$TOP/tools/write_mycnf.php" "$CNF")
      mysqldump --defaults-extra-file="$CNF" --single-transaction --no-tablespaces "$DB" payment_method_routes | gzip > "$B/routes.sql.gz"
      gunzip -c "$B/routes.sql.gz" | tail -1 | grep -q 'Dump completed' || { rm -f "$B/routes.sql.gz"; echo "routes backup incomplete"; exit 1; }
    fi
    chmod 600 "$B"/*; ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] && [ -f "$B/api.tgz" ] && [ -f "$B/routes.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }
    for f in $NEW $WHOLE; do "$PHP" -l "$U/api/$f" >/dev/null; mkdir -p "$API/$(dirname "$f")"; cp "$U/api/$f" "$API/$f"; done
    "$PHP" "$U/apply_edits.php" "$API" apply | tail -1
    for f in $EDITED $WHOLE; do "$PHP" -l "$API/$f" >/dev/null || { echo "$f DOES NOT PARSE: restoring api.tgz"; tar xzf "$B/api.tgz" -C "$API"; rm -f "$API/$NEW"; exit 1; }; done
    artisan optimize:clear >/dev/null; echo "api: updated, caches cleared"
    python3 "$U/site/patch_payment_offers.py" "$S"
    echo APPLY-OK;;
  verify)
    ok=1
    for f in $NEW $WHOLE; do cmp -s "$API/$f" "$U/api/$f" || { echo "api $f: NOT the new version"; ok=0; }; done
    n=$("$PHP" "$U/apply_edits.php" "$API" check | grep -c "already done" || true)
    [ "$n" = "$N_EDITS" ] && echo "api edits: $n of $N_EDITS in place" || { echo "api edits: $n of $N_EDITS in place"; ok=0; }
    artisan route:list --path=payments/checkout 2>/dev/null | grep -q closed && echo "route payments/checkout/{id}/closed: listed" || { echo "closed route: MISSING"; ok=0; }
    V=$(grep -o 'fmt-pay-offers.js?v=[0-9a-f]*' "$S/index.html" | head -1)
    grep -q 'po-test' "$S/fmt-pay-offers.js" && echo "site: test-mode help in fmt-pay-offers.js ($V)" || { echo "site: layer not updated"; ok=0; }
    grep -q "$V" "$S/seo/shell.html" && echo "seo/shell.html: same layer version" || { echo "seo/shell.html: NOT updated"; ok=0; }
    MAIN=$(main_bundle); grep -q FmtPayChargesPage "$S/assets/$MAIN" && echo "admin pages: still in $MAIN"
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  routes-show) (cd "$API" && "$PHP" "$U/routes.php" show);;
  routes-apply) [ -f "$B/routes.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }; (cd "$API" && "$PHP" "$U/routes.php" apply);;
  diag) (cd "$API" && "$PHP" "$U/diag.php");;
  *) echo "usage: $0 demo|live check|backup|apply|verify|routes-show|routes-apply|diag"; exit 1;;
esac
