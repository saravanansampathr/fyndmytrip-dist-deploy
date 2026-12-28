#!/bin/bash
# FyndMyTrip release r (Dec 23 2026): visa Apply opens in the popup.
#  - "Apply now" on a visa card opens the application in the same popup as the details, with a
#    short photo header; the card and the grid no longer grow or move. Details and Apply switch
#    inside the popup. Website files only, no API or database change.
#   bash deploy-r.sh demo|live check|backup|apply
# Upload into ~/deploy-uploads/dec20/: this script, SHA256SUMS18, site-<env>-r.zip
# Rollback: cd ~ && tar xzf deploy-backups/r-<env>/site.tgz
set -euo pipefail
U=$HOME/deploy-uploads/dec20
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; SZ=site-demo-r.zip; MAN=site-demo.sha256;;
  live) SITE=fyndmytrip.com;      SZ=site-live-r.zip; MAN=site-live.sha256;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
B=$HOME/deploy-backups/r-$1
case "${2:-}" in
  check) cd "$U" && sha256sum -c --ignore-missing SHA256SUMS18 && [ -f "$SZ" ] && ls -d "$HOME/$SITE" && echo CHECK-OK;;
  backup) mkdir -p "$B"; cd "$HOME" && tar czf "$B/site.tgz" --exclude="$SITE/img/visa" "$SITE" && gzip -t "$B/site.tgz" && ls -la "$B" && echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] || { echo "RUN backup FIRST"; exit 1; }
    cd "$HOME/$SITE" && unzip -o -q "$U/$SZ"
    BAD=$(sha256sum -c --quiet "$MAN" 2>&1 | grep -v ': OK' || true); rm -f "$MAN"
    if [ -n "$BAD" ]; then echo "SITE FILES THAT DIFFER:"; echo "$BAD" | head -40; else echo SITE-OK; fi;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
