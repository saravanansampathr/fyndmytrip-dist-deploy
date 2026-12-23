#!/bin/bash
# FyndMyTrip release aa (Dec 23 2026):
#  - Booking confirmed emails carry the ticket / voucher / policy PDF.
#  - PayU, Cashfree and CCAvenue take real payments (hosted pages, rupees only; Mode field test/live).
#  - Site: payment step opens the hosted gateways' pages (mode 'hosted').
#   bash deploy-aa.sh demo|live check|backup|apply
# Upload into ~/deploy-uploads/dec20/: this script, SHA256SUMS27, api-aa.zip, api-files.txt, api-base.sha256,
#   site-<env>-aa.zip
# Rollback: cd ~ && tar xzf deploy-backups/aa-<env>/site.tgz && tar xzf deploy-backups/aa-<env>/api.tgz -C <api>
#   then remove the new files listed in deploy-backups/aa-<env>/new-files.txt
set -euo pipefail
U=$HOME/deploy-uploads/dec20
PHP=/opt/cpanel/ea-php85/root/usr/bin/php
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=$HOME/api-demo.fyndmytrip.in; SZ=site-demo-aa.zip; MAN=site-demo.sha256;;
  live) SITE=fyndmytrip.com; API=$HOME/api.fyndmytrip.com; SZ=site-live-aa.zip; MAN=site-live.sha256;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
B=$HOME/deploy-backups/aa-$1
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --ignore-missing SHA256SUMS27 && [ -f "$SZ" ]
    # Files this release changes must still be the release-z versions on the server.
    (cd "$API" && sha256sum -c --quiet "$U/api-base.sha256") || { echo "API files differ from the release base: stop and compare"; exit 1; }
    grep -q 'index-ca3786e6.js' "$HOME/$SITE/index.html" && echo "site: release z in place" || { echo "site is not on release z: stop"; exit 1; }
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$HOME"
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" --exclude="$SITE/img" "$SITE"; gzip -t "$B/site.tgz"; }
    if [ ! -f "$B/api.tgz" ]; then
      : > "$B/new-files.txt"; EXIST=()
      while read -r f; do if [ -f "$API/$f" ]; then EXIST+=("$f"); else echo "$f" >> "$B/new-files.txt"; fi; done < "$U/api-files.txt"
      tar czf "$B/api.tgz" -C "$API" "${EXIST[@]}"; gzip -t "$B/api.tgz"
    fi
    ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] && [ -f "$B/api.tgz" ] || { echo "RUN backup FIRST"; exit 1; }
    T=$(mktemp -d "$HOME/deploy-uploads/aa-XXXX"); (cd "$T" && unzip -q "$U/api-aa.zip")
    while read -r f; do $PHP -l "$T/$f" | grep -q 'No syntax errors' || { echo "PHP ERROR in $f: nothing changed"; exit 1; }; done < "$U/api-files.txt"
    while read -r f; do mkdir -p "$API/$(dirname "$f")"; cp "$T/$f" "$API/$f"; done < "$U/api-files.txt"
    (cd "$API" && $PHP artisan route:clear >/dev/null && $PHP artisan config:clear >/dev/null && $PHP artisan route:list --path=payments/hosted 2>&1 | grep -c hosted) || { echo "ROUTES FAILED: restore with the rollback line"; exit 1; }
    cd "$HOME/$SITE" && unzip -o -q "$U/$SZ"
    BAD=$(sha256sum -c --quiet "$MAN" 2>&1 | grep -v ': OK' | grep -v '^\.htaccess:' | grep -v 'computed checksum' || true); rm -f "$MAN"
    if [ -n "$BAD" ]; then echo "SITE FILES THAT DIFFER:"; echo "$BAD" | head -40; else echo SITE-OK; fi
    echo APPLY-OK;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
