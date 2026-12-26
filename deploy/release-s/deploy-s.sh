#!/bin/bash
# FyndMyTrip release s (Dec 23 2026): sidebar expand button, every service tab visible.
#  - Collapsed sidebar: an expand button under the "F" (and the "F" itself) opens it again.
#  - Service tabs (Flights ... Visa) shrink, then wrap, so none is cut off. Website files only, no API or database change.
#   bash deploy-s.sh demo|live check|backup|apply
# Upload into ~/deploy-uploads/dec20/: this script, SHA256SUMS19, site-<env>-s.zip
# Rollback: cd ~ && tar xzf deploy-backups/s-<env>/site.tgz
set -euo pipefail
U=$HOME/deploy-uploads/dec20
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; SZ=site-demo-s.zip; MAN=site-demo.sha256;;
  live) SITE=fyndmytrip.com;      SZ=site-live-s.zip; MAN=site-live.sha256;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
B=$HOME/deploy-backups/s-$1
case "${2:-}" in
  check) cd "$U" && sha256sum -c --ignore-missing SHA256SUMS19 && [ -f "$SZ" ] && ls -d "$HOME/$SITE" && echo CHECK-OK;;
  backup) mkdir -p "$B"; cd "$HOME" && tar czf "$B/site.tgz" --exclude="$SITE/img/visa" "$SITE" && gzip -t "$B/site.tgz" && ls -la "$B" && echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] || { echo "RUN backup FIRST"; exit 1; }
    cd "$HOME/$SITE" && unzip -o -q "$U/$SZ"
    BAD=$(sha256sum -c --quiet "$MAN" 2>&1 | grep -v ': OK' || true); rm -f "$MAN"
    if [ -n "$BAD" ]; then echo "SITE FILES THAT DIFFER:"; echo "$BAD" | head -40; else echo SITE-OK; fi;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
