#!/bin/bash
# FyndMyTrip visa-cards-1 (Dec 31 2026): on /visa, a country card that shared a row with the taller
# CRM visa cards was stretched, leaving a big empty gap above its price (Malaysia, Sri Lanka).
# Country cards now start on their own row. Site only (one stylesheet), no API or database change.
#   bash deploy-visacards1.sh demo|live check|backup|apply|verify
# Upload visacards1.tgz to ~/deploy-uploads/, then: mkdir -p visacards1 && tar xzf visacards1.tgz -C visacards1
# Rollback: cd <top>/site && tar xzf ~/deploy-backups/visacards1-<env>/site.tgz
set -euo pipefail
U=$HOME/deploy-uploads/visacards1
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com; HOST=demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com; HOST=fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$TOP/site
B=$HOME/deploy-backups/visacards1-$1
OLD=fmt-visalist-35727d21.css
NEW=fmt-visalist-16ac9085.css
sha() { sha256sum "$1" | cut -d' ' -f1; }
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-visacards1 && echo "upload: OK"
    cur=$(grep -o 'fmt-visalist-[0-9a-f]*\.css' "$S/index.html" | head -1)
    case "$cur" in
      "$NEW") echo "site: already uses $NEW";;
      "$OLD") [ "$(sha "$S/assets/$OLD")" = "$(sha "$U/site/$OLD.old")" ] && echo "site: uses $OLD, the version this release replaces, OK" || { echo "site: $OLD has other content: stop and check"; exit 1; };;
      *) echo "site: stylesheet '$cur' is not the one this release expects: stop and check"; exit 1;;
    esac
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" index.html seo/shell.html; gzip -t "$B/site.tgz"; }
    chmod 600 "$B"/*; ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] || { echo "RUN backup FIRST"; exit 1; }
    cp "$U/site/$NEW" "$S/assets/$NEW"
    for f in index.html seo/shell.html; do [ -f "$S/$f" ] && sed -i "s#/assets/$OLD#/assets/$NEW#g" "$S/$f"; done
    echo APPLY-OK;;
  verify)
    ok=1
    grep -q "/assets/$NEW" "$S/index.html" && echo "site: index.html uses $NEW" || { echo "site: index.html not updated"; ok=0; }
    [ ! -f "$S/seo/shell.html" ] || grep -q "/assets/$NEW" "$S/seo/shell.html" && echo "site: seo/shell.html uses $NEW" || { echo "site: shell.html not updated"; ok=0; }
    for u in "https://$HOST/visa" "https://$HOST/assets/$NEW"; do
      c=$(curl -s -o /dev/null -w '%{http_code}' "$u"); echo "$c $u"; [ "$c" = 200 ] || ok=0
    done
    curl -s "https://$HOST/assets/$NEW" | grep -q 'fsp-visa+.fsp-vt' && echo "site: card fix served" || { echo "site: card fix not served"; ok=0; }
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
