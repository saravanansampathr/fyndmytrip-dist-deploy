#!/bin/bash
# FyndMyTrip release x (Dec 23 2026), site files only:
#  - Accounts & inventory: the Inventories table says "Our accounts using it" / "Not using" (with agents,
#    white-labels and API counts), buttons "Turn on for all" / "Turn off for all" on one line, each asking
#    first with the supplier and the number of our accounts.
#  - Accounts list: one line per account's suppliers ("All 18 on" or "16 of 18 on · off: ...") with
#    Change to see and switch each one.
#  - Lists filtered by account show "All accounts" (was "All account").
#  - Keeps the security-5 money approvals page script (fmt-money-approvals.js?v=8e0ae00b).
#   bash deploy-x.sh demo|live check|backup|site
# Upload into ~/deploy-uploads/dec20/: this script, SHA256SUMS24, site-<env>-w.zip
# Rollback: cd ~ && tar xzf deploy-backups/x-<env>/site.tgz
set -euo pipefail
U=$HOME/deploy-uploads/dec20
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; SZ=site-demo-x.zip; MAN=site-demo.sha256;;
  live) SITE=fyndmytrip.com;      SZ=site-live-x.zip; MAN=site-live.sha256;;
  *) echo "usage: $0 demo|live check|backup|site"; exit 1;;
esac
B=$HOME/deploy-backups/x-$1
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --ignore-missing SHA256SUMS24 && [ -f "$SZ" ]
    grep -q 'fmt-money-approvals.js?v=8e0ae00b' "$HOME/$SITE/index.html" && echo "security-5 page script: in place" || { echo "security-5 page script not found: stop"; exit 1; }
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
