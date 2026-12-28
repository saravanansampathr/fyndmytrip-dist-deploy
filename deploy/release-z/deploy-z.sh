#!/bin/bash
# FyndMyTrip release z (Dec 23 2026):
#  - API: "Create sub-tenant" works again (TenantController called a method Tenant does not have).
#  - API: platform settings keep the FyndMyTrip app's latest and lowest supported builds (app_versions);
#    /platform-settings/public serves them to the app's update check.
#  - Site: Mobile app page (super admin) gets the "FyndMyTrip app updates" card to set those builds.
#   bash deploy-z.sh demo|live check|backup|apply
# Upload into ~/deploy-uploads/dec20/: this script, SHA256SUMS26, site-<env>-z.zip,
#   TenantController.php, PlatformSettingsController.php
# Rollback: cd ~ && tar xzf deploy-backups/z-<env>/site.tgz; cp deploy-backups/z-<env>/*.php <api>/app/Http/Controllers/Api/
set -euo pipefail
U=$HOME/deploy-uploads/dec20
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=$HOME/api-demo.fyndmytrip.in; SZ=site-demo-z.zip; MAN=site-demo.sha256;;
  live) SITE=fyndmytrip.com; API=$HOME/api.fyndmytrip.com; SZ=site-live-z.zip; MAN=site-live.sha256;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
B=$HOME/deploy-backups/z-$1; C=app/Http/Controllers/Api
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --ignore-missing SHA256SUMS26 && [ -f "$SZ" ]
    grep -q 'fmt-money-approvals.js?v=8e0ae00b' "$HOME/$SITE/index.html" && echo "security-5 page script: in place" || { echo "security-5 page script not found: stop"; exit 1; }
    # The two API files must still be the versions this release was made from (or already release z).
    for pair in "TenantController.php d9647f7936043ce22f3cb0e1d230b56128cb2398eef4365cde112bb08d20281f" "PlatformSettingsController.php 99ca2a7b44781a4a07ada67f097ac136600296c404699400bdc4654cca756b89"; do
      set -- $pair; have=$(sha256sum "$API/$C/$1" | cut -c1-64); new=$(sha256sum "$U/$1" | cut -c1-64)
      [ "$have" = "$2" ] || [ "$have" = "$new" ] || { echo "$1 on the server differs from the release base: stop and compare"; exit 1; }
    done
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$HOME"
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" --exclude="$SITE/img" "$SITE"; gzip -t "$B/site.tgz"; }
    for f in TenantController.php PlatformSettingsController.php; do [ -f "$B/$f" ] || cp "$API/$C/$f" "$B/$f"; done
    ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] && [ -f "$B/TenantController.php" ] || { echo "RUN backup FIRST"; exit 1; }
    for f in TenantController.php PlatformSettingsController.php; do cp "$U/$f" "$API/$C/$f"; /opt/cpanel/ea-php85/root/usr/bin/php -l "$API/$C/$f" | grep -q 'No syntax errors' || { echo "PHP ERROR in $f, restoring"; cp "$B/$f" "$API/$C/$f"; exit 1; }; done
    (cd "$API" && /opt/cpanel/ea-php85/root/usr/bin/php artisan route:clear >/dev/null 2>&1; /opt/cpanel/ea-php85/root/usr/bin/php artisan config:clear >/dev/null 2>&1) || true
    cd "$HOME/$SITE" && unzip -o -q "$U/$SZ"
    BAD=$(sha256sum -c --quiet "$MAN" 2>&1 | grep -v ': OK' | grep -v '^\.htaccess:' | grep -v 'computed checksum' || true); rm -f "$MAN"
    if [ -n "$BAD" ]; then echo "SITE FILES THAT DIFFER:"; echo "$BAD" | head -40; else echo SITE-OK; fi
    echo APPLY-OK;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
