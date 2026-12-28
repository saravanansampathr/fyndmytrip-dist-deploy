#!/bin/bash
# FyndMyTrip security release 1 (Dec 22 2026), on top of release o or p (it touches none of their files).
# What it changes: docs/security/ACCESS_REVIEW_2026-12-22.md (A-1 to A-9, B-1 to B-6).
# No database change. The website gets a new .htaccess only.
#   bash deploy-sec1.sh demo|live check|backup|apply|verify
# Upload into ~/deploy-uploads/sec1/: this script, SHA256SUMS-sec1, api-sec1.zip,
# api-sec1.sha256, api-base-sec1.sha256, site-htaccess-sec1, site-base-sec1.sha256
# Rollback:
#   cd ~ && tar xzf deploy-backups/sec1-<env>/api.tgz && cp deploy-backups/sec1-<env>/site.htaccess <site>/.htaccess
#   cd ~/<api dir> && rm -f app/Http/Middleware/ApplySuperAdminOnlySwitches.php app/Http/Middleware/EnforceTwoFactorSetup.php app/Http/Middleware/RestrictStaffNetwork.php app/Support/Security/StaffNetwork.php
#   php artisan optimize:clear
set -euo pipefail
U=$HOME/deploy-uploads/sec1
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=api-demo.fyndmytrip.in; APIHOST=api-demo.fyndmytrip.com;;
  live) SITE=fyndmytrip.com;      API=api.fyndmytrip.com;     APIHOST=api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
B=$HOME/deploy-backups/sec1-$1
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c SHA256SUMS-sec1
    ls -d "$HOME/$SITE/.htaccess" "$HOME/$API/artisan"
    # Every server file this release replaces must still be the release o version.
    while read -r h f; do
      [ -f "$HOME/$API/$f" ] || { echo "$f: missing on server"; exit 1; }
      [ "$(sha256sum "$HOME/$API/$f" | cut -d' ' -f1)" = "$h" ] && echo "$f: OK" || { echo "$f DIFFERS FROM RELEASE O: stop and check"; exit 1; }
    done < "$U/api-base-sec1.sha256"
    h=$(cut -d' ' -f1 "$U/site-base-sec1.sha256")
    [ "$(sha256sum "$HOME/$SITE/.htaccess" | cut -d' ' -f1)" = "$h" ] && echo ".htaccess: OK" \
      || echo ".htaccess DIFFERS FROM THE BUILD (host-specific rules?): compare before apply"
    grep -E '^(APP_ENV|APP_DEBUG|APP_URL|PAYMENTS_ALLOW_SIMULATED|STAFF_IP_ALLOWLIST|TRUSTED_PROXIES)=' "$HOME/$API/.env" || true
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$HOME"
    tar czf "$B/api.tgz" $(awk -v d="$API" '{print d"/"$2}' "$U/api-base-sec1.sha256")
    cp "$SITE/.htaccess" "$B/site.htaccess"
    ls -la "$B"; gzip -t "$B/api.tgz"; echo BACKUP-OK;;
  apply)
    [ -f "$B/api.tgz" ] && [ -f "$B/site.htaccess" ] || { echo "RUN backup FIRST"; exit 1; }
    cd "$HOME/$API" && unzip -o -q "$U/api-sec1.zip" && sha256sum -c --quiet "$U/api-sec1.sha256"
    php artisan optimize:clear >/dev/null && echo API-OK
    cp "$U/site-htaccess-sec1" "$HOME/$SITE/.htaccess" && echo SITE-OK;;
  verify)
    # Signed-out admin page must answer 401 (not 500); the website must still load.
    a=$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: text/html' "https://$APIHOST/api/admin/settings")
    h=$(curl -s -o /dev/null -w '%{http_code}' "https://$APIHOST/api/health")
    s=$(curl -s -o /dev/null -w '%{http_code}' "https://$SITE/")
    e=$(curl -s -o /dev/null -w '%{http_code}' "https://$SITE/.env")
    echo "admin-signed-out=$a (want 401) health=$h site=$s (want 200) site-.env=$e (want 403)"
    curl -sI "https://$SITE/" | grep -i -E 'content-security-policy|strict-transport' || echo "headers not seen (check mod_headers)"
    [ "$a" = 401 ] && [ "$s" = 200 ] && echo VERIFY-OK;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
