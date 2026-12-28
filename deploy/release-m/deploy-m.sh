#!/bin/bash
# FyndMyTrip release m (Dec 22 2026): cruise search card — destination by city (type-ahead),
# sail month, nights and cruise line; results narrowed to all four; each sailing books on its
# own date. No database change.
#   bash deploy-m.sh demo|live check|backup|apply
# Upload into ~/deploy-uploads/dec20/: this script, SHA256SUMS13, api-base-m.sha256, site-<env>-m.zip, api-m.zip
# Rollback:
#   cd ~ && tar xzf deploy-backups/m-<env>/site.tgz && tar xzf deploy-backups/m-<env>/api.tgz
#   then: cd ~/<api dir> && php artisan optimize:clear
set -euo pipefail
U=$HOME/deploy-uploads/dec20
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=api-demo.fyndmytrip.in; SZ=site-demo-m.zip; MAN=site-demo.sha256;;
  live) SITE=fyndmytrip.com;      API=api.fyndmytrip.com;     SZ=site-live-m.zip; MAN=site-live.sha256;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
B=$HOME/deploy-backups/m-$1
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --ignore-missing SHA256SUMS13 && [ -f "$SZ" ] && [ -f api-m.zip ]
    ls -d "$HOME/$SITE" "$HOME/$API/artisan"
    # The server files this release replaces must be the versions it was built on
    # (or this release's own, when it is applied again).
    for f in $(awk '{print $2}' "$U/api-base-m.sha256" | sort -u); do
      h=$(sha256sum "$HOME/$API/$f" | cut -d' ' -f1)
      grep -q "^$h  $f$" "$U/api-base-m.sha256" && echo "$f: OK" || { echo "$f DIFFERS FROM THE BUILD BASE: stop and check"; exit 1; }
    done
    echo CHECK-OK;;
  backup)
    mkdir -p "$B"; cd "$HOME"
    tar czf "$B/site.tgz" --exclude="$SITE/img/visa" "$SITE"
    tar czf "$B/api.tgz" --exclude="$API/vendor" --exclude="$API/node_modules" --exclude="$API/storage" --exclude="$API/totalapp.zip" --exclude="$API/app.zip" "$API"
    ls -la "$B"; gzip -t "$B"/*gz; echo BACKUP-OK;;
  apply)
    cd "$HOME/$SITE" && unzip -o -q "$U/$SZ"
    BAD=$(sha256sum -c --quiet "$MAN" 2>&1 | grep -v ': OK' || true); rm -f "$MAN"
    if [ -n "$BAD" ]; then echo "SITE FILES THAT DIFFER:"; echo "$BAD" | head -40; else echo SITE-OK; fi
    cd "$HOME/$API" && unzip -o -q "$U/api-m.zip" && sha256sum -c --quiet api-m.sha256 && rm -f api-m.sha256
    php artisan optimize:clear >/dev/null && php artisan route:list --path=cruises 2>/dev/null | grep -q options && echo API-OK;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
