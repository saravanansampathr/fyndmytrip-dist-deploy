#!/bin/bash
# FyndMyTrip wa-pay-1 (Jan 2 2027): the WhatsApp payment link template.
#  - config/whatsapp_templates.php gets fmt_payment_request (Meta name fmt_payment_request_v1,
#    Utility, English, a Pay now link button; brand footer added by the catalogue) and the
#    examples title and expires. Wording approved by the owner on Jan 1 2027.
#  - app/Domains/Crm/Services/PaymentRequestService.php: sends manage_url, so the button
#    link is https://<site>/pay/<token>. Replaced whole only if the server has crm-1's version.
#   bash deploy-wapay.sh demo|live check|backup|apply|verify
# Then, on the server that holds the WhatsApp connection (his yes given Jan 1):
#   php artisan whatsapp:templates submit --gateway=<id> --only=fmt_payment_request --site=https://fyndmytrip.com --yes
#   php artisan whatsapp:templates sync --gateway=<id>
# Rollback: cd <top>/api && tar xzf ~/deploy-backups/wapay-<env>/api.tgz && php artisan optimize:clear
set -euo pipefail
U=$HOME/deploy-uploads/wapay
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
API=$TOP/api; B=$HOME/deploy-backups/wapay-$1
F=app/Domains/Crm/Services/PaymentRequestService.php
EDITS=edits-wapay.json
sha() { sha256sum "$1" | cut -d' ' -f1; }
state() { if [ "$(sha "$API/$F")" = "$(sha "$U/api/$F")" ]; then echo new; elif [ "$(sha "$API/$F")" = "$(cat "$U/BASE-PaymentRequestService.sha")" ]; then echo base; else echo other; fi; }
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-wapay && echo "upload: OK"
    [ -f "$API/$F" ] || { echo "leads to bookings (crm-1) is not on this server: run it first"; exit 1; }
    s=$(state); echo "api $F: $s"; [ "$s" != other ] || { echo "stop and check"; exit 1; }
    [ -f "$API/config/whatsapp_templates.php" ] || { echo "no WhatsApp template list on this server: stop"; exit 1; }
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | tail -2 || { echo "api edits: stop and check"; exit 1; }
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"
    [ -f "$B/api.tgz" ] || { tar czf "$B/api.tgz" -C "$API" "$F" config/whatsapp_templates.php; gzip -t "$B/api.tgz"; }
    chmod 600 "$B"/*; ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/api.tgz" ] || { echo "RUN backup FIRST"; exit 1; }
    [ "$(state)" != other ] || { echo "$F changed since check: stop"; exit 1; }
    cp "$U/api/$F" "$API/$F"
    "$PHP" "$U/apply_edits.php" "$API" apply "$EDITS" | tail -1
    for f in "$F" config/whatsapp_templates.php; do "$PHP" -l "$API/$f" >/dev/null || { echo "PHP ERROR in $f: restoring"; tar xzf "$B/api.tgz" -C "$API"; exit 1; }; done
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null) && echo "api caches cleared"
    echo APPLY-OK;;
  verify)
    ok=1
    [ "$(state)" = new ] && echo "api $F: new version" || { echo "api $F: not the new version"; ok=0; }
    n=$("$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -c "already done" || true); echo "template list edits: $n of 2 in place"; [ "$n" = 2 ] || ok=0
    (cd "$API" && "$PHP" artisan whatsapp:templates check 2>&1 | grep -i -A3 "fmt_payment_request" | head -6) || true
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
