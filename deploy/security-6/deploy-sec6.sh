#!/bin/bash
# FyndMyTrip security release 6 (Dec 25 2026): security pass 2.
# docs/security/SECURITY_PASS_2026-12-25.md lists every finding and fix. In short:
#  - API: bookings and other records only open inside their own account; partners cannot
#    claim FyndMyTrip addresses; partner API tokens only work on /api/partner/v1; CCAvenue
#    payments confirmed with CCAvenue; every upload checked by its bytes and pictures redrawn;
#    supplier, mail and webhook addresses limited; safer password resets; CSV exports.
#  - Website: seo.php escapes partner names; safe ?redirect=; preview links only in the gallery;
#    .htaccess security headers (CSP report-only + safe parts enforced), no stray PHP, no listings.
#  - Storefront (store/): banner links, payment window and bot-check script addresses checked.
# No database migration.
#   bash deploy-sec6.sh demo|live check|backup|apply|verify
# Upload this folder (deploy-sec6.sh, SHA256SUMS-sec6, api-sec6.zip, api-*.txt, api-*.sha256,
# site-base-sec6.sha256 and site/) to ~/deploy-uploads/sec6/.
# Rollback: cd ~ && tar xzf deploy-backups/sec6-<env>/site.tgz && tar xzf deploy-backups/sec6-<env>/api.tgz -C <api folder>
#   then delete the new API files listed in api-new-sec6.txt and run: php artisan config:clear && php artisan route:clear
set -euo pipefail
U=$HOME/deploy-uploads/sec6
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=$HOME/api-demo.fyndmytrip.in; APIHOST=api-demo.fyndmytrip.com;;
  live) SITE=fyndmytrip.com;      API=$HOME/api.fyndmytrip.com;     APIHOST=api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$HOME/$SITE
B=$HOME/deploy-backups/sec6-$1
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-sec6 && echo "upload: OK"
    python3 --version
    # API files this release changes must still be the versions it was built on (or already this release).
    while read -r h f; do
      now="$(sha256sum "$API/$f" | cut -d' ' -f1)"
      if [ "$now" = "$h" ]; then :; elif grep -q "$now" "$U/api-sec6.sha256"; then echo "$f: already this version"; else echo "API $f DIFFERS FROM THE EXPECTED VERSION: stop and check"; exit 1; fi
    done < "$U/api-base-sec6.sha256"
    echo "api files: OK"
    while read -r h f; do
      if [ ! -e "$S/$f" ]; then echo "site $f: not on this server (skipped)"; continue; fi
      now="$(sha256sum "$S/$f" | cut -d' ' -f1)"
      if [ "$now" = "$h" ]; then echo "site $f: OK"; elif [ "$now" = "$(sha256sum "$U/site/$f" | cut -d' ' -f1)" ]; then echo "site $f: already this version"; else echo "site $f DIFFERS FROM THE EXPECTED VERSION: stop and check"; exit 1; fi
    done < "$U/site-base-sec6.sha256"
    echo "site bundle now: $(grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1)"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$HOME"
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" --exclude="$SITE/img" --exclude="$SITE/visa-info" "$SITE"; gzip -t "$B/site.tgz"; }
    if [ ! -f "$B/api.tgz" ]; then
      tar czf "$B/api.tgz" -C "$API" $(awk '{print $2}' "$U/api-base-sec6.sha256"); gzip -t "$B/api.tgz"
    fi
    ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] && [ -f "$B/api.tgz" ] || { echo "RUN backup FIRST"; exit 1; }
    # API: unpack to a temporary folder, syntax-check every file, then copy.
    T=$(mktemp -d "$HOME/deploy-uploads/sec6-XXXX"); trap 'rm -rf "$T"' EXIT
    (cd "$T" && unzip -q "$U/api-sec6.zip" && sha256sum -c --quiet "$U/api-sec6.sha256")
    while read -r f; do case "$f" in *.php) "$PHP" -l "$T/$f" | grep -q 'No syntax errors' || { echo "PHP ERROR in $f: nothing changed"; exit 1; };; esac; done < "$U/api-files.txt"
    while read -r f; do mkdir -p "$API/$(dirname "$f")"; cp "$T/$f" "$API/$f"; done < "$U/api-files.txt"
    (cd "$API" && "$PHP" artisan config:clear >/dev/null && "$PHP" artisan route:clear >/dev/null && "$PHP" artisan route:list --path=security/csp-report | grep -q csp-report) || { echo "ROUTES FAILED: restore with the rollback line"; exit 1; }
    echo API-OK
    # Website: new files, then the security layer and bundle naming run on the server's own build.
    for f in seo.php fmt-preview-boot.js bot-check.js; do cp "$U/site/$f" "$S/$f"; done
    for f in extras.js checkout.js bot-check.js; do [ -d "$S/store/js" ] && cp "$U/site/store/js/$f" "$S/store/js/$f"; done
    python3 "$U/site/patch_web_security.py" "$S"
    python3 "$U/site/name_bundle.py" "$S"
    PV=$(sha256sum "$S/fmt-preview-boot.js" | cut -c1-8); BC=$(sha256sum "$S/bot-check.js" | cut -c1-8)
    sed -i -E "s#src=\"/fmt-preview-boot\.js(\?v=[0-9a-f]+)?\"#src=\"/fmt-preview-boot.js?v=$PV\"#; s#src=\"/bot-check\.js(\?v=[0-9a-f]+)?\"#src=\"/bot-check.js?v=$BC\"#" "$S/index.html" "$S/seo/shell.html"
    echo SITE-OK
    (cd "$API" && "$PHP" artisan security:check) || echo "security:check lists items to look at (above)"
    echo APPLY-OK;;
  verify)
    h=$(curl -s "https://$APIHOST/api/health" | head -c 300)
    csp=$(curl -s -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/csp-report' --data '{"csp-report":{"document-uri":"https://'"$SITE"'/","blocked-uri":"inline","effective-directive":"script-src"}}' "https://$APIHOST/api/security/csp-report")
    hdr=$(curl -sI "https://$SITE/" | grep -ci 'content-security-policy-report-only' || true)
    fa=$(curl -sI "https://$SITE/" | grep -i "^content-security-policy:" | grep -c "frame-ancestors 'self'" || true)
    php=$(curl -s -o /dev/null -w '%{http_code}' "https://$SITE/write_mycnf.php")
    b=$(grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1); r=$(grep -c '(?!\[\\/\\\\\])' "$S/assets/$b" || true)
    pa=$(curl -s -o /dev/null -w '%{http_code}' -H 'Authorization: Bearer 0|not-a-real-token' "https://$APIHOST/api/auth/me")
    echo "csp-report=$csp (want 204) report-only-header=$hdr (want 1) frame-ancestors=$fa (want 1) stray-php=$php (want 403/404) bundle=$b safe-redirect=$r (want 1+) signed-out-me=$pa (want 401)"
    echo "health: $h"
    [ "$csp" = 204 ] && [ "$hdr" -ge 1 ] && [ "$fa" -ge 1 ] && [ "$r" -ge 1 ] && [ "$pa" = 401 ] && echo VERIFY-OK;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
