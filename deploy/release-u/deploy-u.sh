#!/bin/bash
# FyndMyTrip release u (Dec 23 2026): template gallery for partners.
#  - White-label settings: the 20 partner templates as a gallery (FyndMyTrip's own 4 are never
#    offered to partners); Preview shows the real site full screen on a laptop or a phone with the
#    partner's name and logo; Customise changes colours, font, button shape and the search button
#    text live before Save.
#  - Theme studio becomes the Template gallery (preview only).
#  - API: White-label settings keep the search button text (theme.cta_label).
#  - Logged-in pages: the service row that stays at the top while scrolling sits over the content, not the sidebar.
#  - Results filters on desktop: each option on one line, all services.
#  - Results filters: one scroll instead of two on desktop; on phones the last option clears "Show results".
#   bash deploy-u.sh demo|live check|backup|api|site
# Upload into ~/deploy-uploads/dec20/: this script, SHA256SUMS21, api-u.zip, site-<env>-u.zip
# Live: only after release t is live (this site build includes it).
# Rollback: cd ~ && tar xzf deploy-backups/u-<env>/site.tgz && tar xzf deploy-backups/u-<env>/api.tgz
set -euo pipefail
U=$HOME/deploy-uploads/dec20
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=api-demo.fyndmytrip.in; SZ=site-demo-u.zip; MAN=site-demo.sha256;;
  live) SITE=fyndmytrip.com;      API=api.fyndmytrip.com;     SZ=site-live-u.zip; MAN=site-live.sha256;;
  *) echo "usage: $0 demo|live check|backup|api|site"; exit 1;;
esac
B=$HOME/deploy-backups/u-$1
CTRL=app/Http/Controllers/Api/WhiteLabelController.php
CTRL_BASE=b9fccc926e718cffe05d6cb5a1fc6210aba132587e21863389fb128c233e1a96
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --ignore-missing SHA256SUMS21 && [ -f "$SZ" ] && [ -f api-u.zip ]
    [ "$(sha256sum "$HOME/$API/$CTRL" | cut -d' ' -f1)" = "$CTRL_BASE" ] && echo "$CTRL: OK" || { echo "$CTRL differs from the expected version: stop and check"; exit 1; }
    [ -e "$HOME/$API/app/Domains/Visa/Models/VisaCountryFee.php" ] && echo "release t: in place" || { echo "release t is not on this server yet: deploy it first"; exit 1; }
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$HOME"
    tar czf "$B/site.tgz" --exclude="$SITE/img" "$SITE" && tar czf "$B/api.tgz" "$API/$CTRL"
    gzip -t "$B/site.tgz" "$B/api.tgz"; ls -la "$B"; echo BACKUP-OK;;
  api)
    [ -f "$B/api.tgz" ] || { echo "RUN backup FIRST"; exit 1; }
    cd "$HOME/$API" && unzip -o -q "$U/api-u.zip"
    php -l "$CTRL" && php artisan optimize:clear >/dev/null && echo API-OK;;
  site)
    [ -f "$B/site.tgz" ] || { echo "RUN backup FIRST"; exit 1; }
    cd "$HOME/$SITE" && unzip -o -q "$U/$SZ"
    BAD=$(sha256sum -c --quiet "$MAN" 2>&1 | grep -v ': OK' | grep -v '^\.htaccess:' || true); rm -f "$MAN"
    if [ -n "$BAD" ]; then echo "SITE FILES THAT DIFFER:"; echo "$BAD" | head -40; else echo SITE-OK; fi;;
  *) echo "usage: $0 demo|live check|backup|api|site"; exit 1;;
esac
