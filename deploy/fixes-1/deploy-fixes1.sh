#!/bin/bash
# FyndMyTrip fixes 1 (Dec 26 2026), website files only, no API or database change:
#  - fmt-data-transfer.js: admins no longer see the list "Export" bar on public pages
#    written in Admin settings > Website pages (the cookie policy table showed it).
#  - bot-check.js: the Cloudflare security-check box sits bottom-left on wide screens
#    (it covered Save and Pay bars at the bottom centre) and leaves once passed.
#    The storefront copy (store/js/bot-check.js) gets the same file when it matches.
# Every other layer on the server (legal pages, assistant, WhatsApp, security) stays:
# index.html and seo/shell.html only get the two ?v= numbers changed.
#   bash deploy-fixes1.sh demo|live check|backup|apply|verify
# Upload deploy-fixes1.sh, SHA256SUMS-fixes1, site-base-fixes1.sha256 and site/ to ~/deploy-uploads/fixes1/.
# Rollback: cp ~/deploy-backups/fixes1-<env>/* back over the site folder (same file names; store-bot-check.js -> store/js/bot-check.js).
set -euo pipefail
U=$HOME/deploy-uploads/fixes1
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com;;
  live) SITE=fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$HOME/$SITE
B=$HOME/deploy-backups/fixes1-$1
FILES="bot-check.js fmt-data-transfer.js"
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-fixes1 && echo "upload: OK"
    for f in $FILES; do
      now="$(sha256sum "$S/$f" | cut -d' ' -f1)"; base="$(grep " $f\$" "$U/site-base-fixes1.sha256" | cut -d' ' -f1)"
      if [ "$now" = "$base" ]; then echo "site $f: OK"
      elif [ "$now" = "$(sha256sum "$U/site/$f" | cut -d' ' -f1)" ]; then echo "site $f: already this version"
      else echo "site $f DIFFERS FROM THE EXPECTED VERSION: stop and check"; exit 1; fi
    done
    if [ -f "$S/store/js/bot-check.js" ]; then
      now="$(sha256sum "$S/store/js/bot-check.js" | cut -d' ' -f1)"
      case "$now" in a6fe13d0b6aba499769bff48372678b77ce819f881ebf30e437c46ffb0052cdc) echo "store bot-check.js: OK";; "$(sha256sum "$U/site/bot-check.js" | cut -d' ' -f1)") echo "store bot-check.js: already this version";; *) echo "store bot-check.js: other version, left as it is";; esac
    fi
    grep -q 'fmt-data-transfer\.js' "$S/index.html" && grep -q 'bot-check\.js' "$S/index.html" || { echo "index.html has no script tags for these files: stop and check"; exit 1; }
    echo "site bundle now: $(grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1)"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"
    for f in $FILES index.html; do [ -f "$B/$f" ] || cp -p "$S/$f" "$B/$f"; done
    [ -f "$B/shell.html" ] || cp -p "$S/seo/shell.html" "$B/shell.html"
    [ -f "$S/store/js/bot-check.js" ] && { [ -f "$B/store-bot-check.js" ] || cp -p "$S/store/js/bot-check.js" "$B/store-bot-check.js"; }
    ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/index.html" ] && [ -f "$B/shell.html" ] || { echo "RUN backup FIRST"; exit 1; }
    for f in $FILES; do cp "$U/site/$f" "$S/$f"; done
    if [ -f "$S/store/js/bot-check.js" ] && [ "$(sha256sum "$S/store/js/bot-check.js" | cut -d' ' -f1)" = a6fe13d0b6aba499769bff48372678b77ce819f881ebf30e437c46ffb0052cdc ]; then cp "$U/site/bot-check.js" "$S/store/js/bot-check.js"; echo "store bot-check.js: updated"; fi
    BC=$(sha256sum "$S/bot-check.js" | cut -c1-8); DT=$(sha256sum "$S/fmt-data-transfer.js" | cut -c1-8)
    sed -i -E "s#src=\"/bot-check\.js(\?v=[0-9a-f]+)?\"#src=\"/bot-check.js?v=$BC\"#; s#src=\"/fmt-data-transfer\.js(\?v=[0-9a-f]+)?\"#src=\"/fmt-data-transfer.js?v=$DT\"#" "$S/index.html" "$S/seo/shell.html"
    echo APPLY-OK;;
  verify)
    ok=1
    for f in $FILES; do [ "$(sha256sum "$S/$f" | cut -d' ' -f1)" = "$(sha256sum "$U/site/$f" | cut -d' ' -f1)" ] && echo "site $f: new version" || { echo "site $f: NOT the new version"; ok=0; }; done
    for h in index.html seo/shell.html; do
      grep -q "bot-check.js?v=$(sha256sum "$S/bot-check.js" | cut -c1-8)" "$S/$h" && grep -q "fmt-data-transfer.js?v=$(sha256sum "$S/fmt-data-transfer.js" | cut -c1-8)" "$S/$h" && echo "$h: script versions OK" || { echo "$h: script versions NOT updated"; ok=0; }
    done
    for tag in fmt-assistant fmt-guard wa-crm; do grep -q "$tag" "$S/index.html" && echo "index.html keeps $tag"; done
    echo "bundle: $(grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1)"
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
