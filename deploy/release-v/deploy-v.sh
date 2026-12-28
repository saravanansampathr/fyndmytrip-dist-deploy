#!/bin/bash
# FyndMyTrip release v (Dec 23 2026), site files only:
#  - Tables inside a service page's own content (for example the insurance plan comparison) no
#    longer keep a sticky header row; it sat over the travellers popup and its Done button.
#  - Keeps the security-5 money approvals page script (fmt-money-approvals.js?v=2d6b89e7).
#   bash deploy-v.sh demo|live check|backup|site
# Upload into ~/deploy-uploads/dec20/: this script, SHA256SUMS22, site-<env>-v.zip
# Rollback: cd ~ && tar xzf deploy-backups/v-<env>/site.tgz
set -euo pipefail
U=$HOME/deploy-uploads/dec20
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; SZ=site-demo-v.zip; MAN=site-demo.sha256;;
  live) SITE=fyndmytrip.com;      SZ=site-live-v.zip; MAN=site-live.sha256;;
  *) echo "usage: $0 demo|live check|backup|site"; exit 1;;
esac
B=$HOME/deploy-backups/v-$1
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --ignore-missing SHA256SUMS22 && [ -f "$SZ" ]
    grep -q 'fmt-money-approvals.js?v=2d6b89e7' "$HOME/$SITE/index.html" && echo "security-5 page script: in place" || { echo "security-5 is not on this site yet: deploy it first"; exit 1; }
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$HOME"
    [ -f "$B/site.tgz" ] && echo "kept the first backup: $B/site.tgz" || { tar czf "$B/site.tgz" --exclude="$SITE/img" "$SITE"; gzip -t "$B/site.tgz"; }
    ls -la "$B"; echo BACKUP-OK;;
  site)
    [ -f "$B/site.tgz" ] || { echo "RUN backup FIRST"; exit 1; }
    cd "$HOME/$SITE" && unzip -o -q "$U/$SZ"
    BAD=$(sha256sum -c --quiet "$MAN" 2>&1 | grep -v ': OK' | grep -v '^\.htaccess:' | grep -v 'computed checksum' || true); rm -f "$MAN"
    if [ -n "$BAD" ]; then echo "SITE FILES THAT DIFFER:"; echo "$BAD" | head -40; else echo SITE-OK; fi;;
  *) echo "usage: $0 demo|live check|backup|site"; exit 1;;
esac
