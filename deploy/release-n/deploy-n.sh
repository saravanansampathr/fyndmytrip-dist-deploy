#!/bin/bash
# FyndMyTrip release n (Dec 22 2026): smaller ™ on the logo (site, app files, PDF logo),
# buses round trip asks From / To first and then takes both dates in one calendar,
# multi-city Search button back inside the home search card, visa card keeps its size
# when details open. Site files + two PDF logo images. No database change.
#   bash deploy-n.sh demo|live check|backup|apply
# Upload into ~/deploy-uploads/dec20/: this script, SHA256SUMS14, site-<env>-n.zip, api-n.zip
# Rollback:
#   cd ~ && tar xzf deploy-backups/n-<env>/site.tgz && tar xzf deploy-backups/n-<env>/api-logo.tgz
set -euo pipefail
U=$HOME/deploy-uploads/dec20
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=api-demo.fyndmytrip.in; SZ=site-demo-n.zip; MAN=site-demo.sha256;;
  live) SITE=fyndmytrip.com;      API=api.fyndmytrip.com;     SZ=site-live-n.zip; MAN=site-live.sha256;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
B=$HOME/deploy-backups/n-$1
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --ignore-missing SHA256SUMS14 && [ -f "$SZ" ] && [ -f api-n.zip ]
    ls -d "$HOME/$SITE" "$HOME/$API/resources/images"; echo CHECK-OK;;
  backup)
    mkdir -p "$B"; cd "$HOME"
    tar czf "$B/site.tgz" --exclude="$SITE/img/visa" "$SITE"
    tar czf "$B/api-logo.tgz" "$API/resources/images"
    ls -la "$B"; gzip -t "$B"/*gz; echo BACKUP-OK;;
  apply)
    cd "$HOME/$SITE" && unzip -o -q "$U/$SZ"
    BAD=$(sha256sum -c --quiet "$MAN" 2>&1 | grep -v ': OK' || true); rm -f "$MAN"
    if [ -n "$BAD" ]; then echo "SITE FILES THAT DIFFER:"; echo "$BAD" | head -40; else echo SITE-OK; fi
    cd "$HOME/$API" && unzip -o -q "$U/api-n.zip" && sha256sum -c --quiet "$U/api-n.sha256" && echo LOGO-OK;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
