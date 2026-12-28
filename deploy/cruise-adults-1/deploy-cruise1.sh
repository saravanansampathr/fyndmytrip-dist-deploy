#!/bin/bash
# FyndMyTrip cruise search: start at 2 adults (Dec 27 2026). Website only, no API or database change.
# The cruise card took its first adult count from the page's own default of 1 traveller, so it
# opened at "1 Adult". This changes that one expression in the bundle already on the server
# (tools/search-forms/patch_search_forms.py has the same change), then renames the bundle.
#   bash deploy-cruise1.sh demo|live check|backup|apply|verify
# Rollback: cd ~/<site folder> && tar xzf ~/deploy-backups/cruise1-<env>/site.tgz
set -euo pipefail
U=$HOME/deploy-uploads/cruise1
case "${1:-}" in
  demo) S=$HOME/demo.fyndmytrip.com;;
  live) S=$HOME/fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
B=$HOME/deploy-backups/cruise1-$1
OLD='x.useState(()=>({adults:Math.max(1,+travellers||2),children:0,infants:0}))'
NEW='x.useState(()=>({adults:+travellers>1?+travellers:2,children:0,infants:0}))'
main_bundle() { grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1; }
count() { python3 -c "import sys;print(open(sys.argv[1],encoding='utf-8').read().count(sys.argv[2]))" "$S/assets/$(main_bundle)" "$1"; }
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-cruise1 && echo "upload: OK"
    o=$(count "$OLD"); n=$(count "$NEW")
    if [ "$n" = 1 ]; then echo "already this version"; elif [ "$o" = 1 ]; then echo "cruise card: can change (1 place)"; else echo "cruise card: found $o old / $n new: stop and check"; exit 1; fi
    echo "site bundle now: $(main_bundle)"; echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" index.html seo/shell.html assets; gzip -t "$B/site.tgz"; }
    ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] || { echo "RUN backup FIRST"; exit 1; }
    if [ "$(count "$NEW")" != 1 ]; then
      python3 -c "import sys;p=sys.argv[1];s=open(p,encoding='utf-8').read();assert s.count(sys.argv[2])==1;open(p,'w',encoding='utf-8').write(s.replace(sys.argv[2],sys.argv[3]))" "$S/assets/$(main_bundle)" "$OLD" "$NEW"
      python3 "$U/site/name_bundle.py" "$S"
    fi
    MAIN=$(main_bundle)
    if command -v node >/dev/null && ! node --check "$S/assets/$MAIN" 2>/dev/null; then echo "NEW BUNDLE DOES NOT PARSE: restoring site.tgz"; (cd "$S" && tar xzf "$B/site.tgz"); exit 1; fi
    echo "site bundle: $MAIN"; echo APPLY-OK;;
  verify)
    ok=1; MAIN=$(main_bundle)
    [ "$(count "$NEW")" = 1 ] && echo "cruise card starts at 2 adults: in $MAIN" || { echo "cruise card: NOT changed"; ok=0; }
    grep -q "$MAIN" "$S/seo/shell.html" && echo "seo/shell.html: same bundle" || { echo "seo/shell.html: other bundle"; ok=0; }
    for tag in fmt-assistant fmt-guard fmt-money-approvals fmt-manage-booking fmt-tracking; do grep -q "$tag" "$S/index.html" && echo "index.html keeps $tag"; done
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
