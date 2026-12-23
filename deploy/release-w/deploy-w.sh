#!/bin/bash
# FyndMyTrip release w (Dec 23 2026), site files only:
#  - Lists get an "All types" and "All roles" dropdown beside "All statuses", each choice with
#    its count, wherever the table has a Type or Role column (Saravanan: "no option to list
#    separately the user type and filter option").
#  - Tenants page: Type is its own column (it was a small badge next to the name).
#  - The header keeps room for the Search pill, so it no longer covers "Boost your brand" or the
#    wallet balance; below 1440px wide it shows the magnifier only.
#  - Users page: the role picker always shows the login's own role (customers no longer read
#    as "Super Admin").
#  - Keeps the security-5 money approvals page script (fmt-money-approvals.js?v=8e0ae00b).
#   bash deploy-w.sh demo|live check|backup|site
# Upload into ~/deploy-uploads/dec20/: this script, SHA256SUMS23, site-<env>-w.zip
# Rollback: cd ~ && tar xzf deploy-backups/w-<env>/site.tgz
set -euo pipefail
U=$HOME/deploy-uploads/dec20
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; SZ=site-demo-w.zip; MAN=site-demo.sha256;;
  live) SITE=fyndmytrip.com;      SZ=site-live-w.zip; MAN=site-live.sha256;;
  *) echo "usage: $0 demo|live check|backup|site"; exit 1;;
esac
B=$HOME/deploy-backups/w-$1
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --ignore-missing SHA256SUMS23 && [ -f "$SZ" ]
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
