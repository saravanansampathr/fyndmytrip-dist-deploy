#!/bin/bash
# FyndMyTrip forms-ui-1 (Dec 31 2026). Site only (two stylesheets and fmt-phone.js), no API or database change.
#  - Mobile number box on every visa "Email the checklist" and "Start your application" form (and the
#    other lead forms): the +91 code and the number now read as one box, the same height, border and
#    corners as the name and email boxes (fmt-leads-*.css).
#  - Two-part mobile box on the other forms (sign-up, traveller and contact forms): code and number
#    joined, the code box takes the number box's own border and corners (fmt-phone.js).
#  - Visa details popup: price and breakdown get their own row under the facts (fmt-svc-*.css).
#   bash deploy-formsui1.sh demo|live check|backup|apply|verify
# Upload formsui1.tgz to ~/deploy-uploads/, then: mkdir -p formsui1 && tar xzf formsui1.tgz -C formsui1
# Rollback: cd <top>/site && tar xzf ~/deploy-backups/formsui1-<env>/site.tgz
set -euo pipefail
U=$HOME/deploy-uploads/formsui1
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com; HOST=demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com; HOST=fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$TOP/site
B=$HOME/deploy-backups/formsui1-$1
CSS_PAIRS="fmt-leads-17b6a43b.css:fmt-leads-c8c9de25.css fmt-svc-51530d88.css:fmt-svc-a7e88882.css"
JS=fmt-phone.js
NEWV=$(sha256sum "$U/site/$JS.new" | cut -c1-8)
sha() { sha256sum "$1" | cut -d' ' -f1; }
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-formsui1 && echo "upload: OK"
    for p in $CSS_PAIRS; do o=${p%%:*}; n=${p##*:}; k=${o%-*}
      cur=$(grep -o "$k-[0-9a-f]*\.css" "$S/index.html" | head -1)
      if [ "$cur" = "$n" ]; then echo "site: already uses $n"
      elif [ "$cur" = "$o" ] && [ "$(sha "$S/assets/$o")" = "$(sha "$U/site/$o.old")" ]; then echo "site: uses $o, the version this release replaces, OK"
      else echo "site: $k stylesheet is '$cur', not the one this release expects: stop and check"; exit 1; fi
    done
    case "$(sha "$S/$JS")" in
      "$(sha "$U/site/$JS.old")") echo "site $JS: the version this release replaces, OK";;
      "$(sha "$U/site/$JS.new")") echo "site $JS: already the new version";;
      *) echo "site $JS differs from both versions: stop and check"; exit 1;;
    esac
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" index.html seo/shell.html $JS; gzip -t "$B/site.tgz"; }
    chmod 600 "$B"/*; ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] || { echo "RUN backup FIRST"; exit 1; }
    for p in $CSS_PAIRS; do o=${p%%:*}; n=${p##*:}
      cp "$U/site/$n" "$S/assets/$n"
      for f in index.html seo/shell.html; do [ -f "$S/$f" ] && sed -i "s#/assets/$o#/assets/$n#g" "$S/$f"; done
    done
    cp "$U/site/$JS.new" "$S/$JS"
    for f in index.html seo/shell.html; do [ -f "$S/$f" ] && sed -i -E "s#$JS\?v=[0-9a-f]+#$JS?v=$NEWV#g" "$S/$f"; done
    echo APPLY-OK;;
  verify)
    ok=1
    for p in $CSS_PAIRS; do n=${p##*:}
      grep -q "/assets/$n" "$S/index.html" && echo "site: index.html uses $n" || { echo "site: $n not linked"; ok=0; }
      c=$(curl -s -o /dev/null -w '%{http_code}' "https://$HOST/assets/$n"); echo "$c https://$HOST/assets/$n"; [ "$c" = 200 ] || ok=0
    done
    grep -q "$JS?v=$NEWV" "$S/index.html" && echo "site: $JS v=$NEWV loaded" || { echo "site: $JS not updated"; ok=0; }
    for u in "https://$HOST/visa" "https://$HOST/register" "https://$HOST/$JS?v=$NEWV"; do
      c=$(curl -s -o /dev/null -w '%{http_code}' "$u"); echo "$c $u"; [ "$c" = 200 ] || ok=0
    done
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
