#!/bin/bash
# FyndMyTrip server inventory (read only: changes nothing).
# Lists what sits in the cPanel home folder: every top-level folder and file with
# its size and date, the site and API folders of demo and fyndmytrip.com, every
# backup and upload, and leftovers (archives, *.bak, *old*, logs) over 1 MB.
#   bash inventory.sh > ~/fmt-inventory.txt
set -u
H=$HOME
line() { printf '\n==== %s ====\n' "$1"; }
line "home folder: top level (size, last changed, name)"
cd "$H" && for f in * .[!.]*; do [ -e "$f" ] || continue; printf '%8s  %s  %s\n' "$(du -sh "$f" 2>/dev/null | cut -f1)" "$(date -r "$f" +%Y-%m-%d)" "$f"; done | sort -k3
line "disk use"
du -sh "$H" 2>/dev/null; quota -s 2>/dev/null | tail -2
line "domains (cPanel) and their folders"
for d in /var/cpanel/userdata/$(whoami)/*; do b=$(basename "$d"); case "$b" in *.cache|*_SSL|main|cache*) continue;; esac; r=$(grep -m1 '^documentroot:' "$d" 2>/dev/null | cut -d' ' -f2); [ -n "$r" ] && echo "$b -> $r"; done 2>/dev/null | sort -u
line "site and API folders: one level down"
for d in demo.fyndmytrip.com fyndmytrip.com api-demo.fyndmytrip.in api.fyndmytrip.com public_html; do
  [ -d "$H/$d" ] || continue
  echo "-- $d ($(du -sh "$H/$d" | cut -f1))"
  ls -la --time-style=+%Y-%m-%d "$H/$d" | awk 'NR>1{print $1" "$5" "$6" "$7}' | head -80
done
line "backups (~/deploy-backups and anything named *backup*)"
ls -la --time-style=+%Y-%m-%d "$H/deploy-backups" 2>/dev/null | awk 'NR>1{print $6" "$7}'
du -sh "$H"/deploy-backups/* 2>/dev/null | sort -k2
find "$H" -maxdepth 3 -iname '*backup*' -not -path "$H/deploy-backups*" -not -path '*/vendor/*' -not -path '*/node_modules/*' 2>/dev/null | head -60
line "uploads (~/deploy-uploads)"
du -sh "$H"/deploy-uploads/* 2>/dev/null | sort -k2
line "leftovers over 1 MB (archives, .bak, old, copies, logs) outside backups"
find "$H" -type f -size +1M \( -iname '*.zip' -o -iname '*.tgz' -o -iname '*.tar*' -o -iname '*.gz' -o -iname '*.sql' -o -iname '*.bak' -o -iname '*old*' -o -iname '*copy*' -o -iname '*.log' \) \
  -not -path "$H/deploy-backups/*" -not -path '*/vendor/*' -not -path '*/node_modules/*' -not -path "$H/mail/*" -printf '%s\t%TY-%Tm-%Td\t%p\n' 2>/dev/null | sort -k3 | awk -F'\t' '{printf "%8.1f MB  %s  %s\n",$1/1048576,$2,$3}' | head -120
line "old bundles still in site assets (not named in index.html)"
for d in demo.fyndmytrip.com fyndmytrip.com; do
  [ -d "$H/$d/assets" ] || continue
  used=$(grep -ho 'assets/[A-Za-z0-9._-]*' "$H/$d/index.html" "$H/$d/seo/shell.html" 2>/dev/null | sort -u | sed 's#assets/##')
  n=0; s=0; for f in "$H/$d"/assets/*; do b=$(basename "$f"); echo "$used" | grep -qx "$b" && continue; case "$b" in index-*.js|html2canvas-*|index.es-*|purify*) n=$((n+1)); s=$((s+$(stat -c %s "$f")));; esac; done
  echo "$d: $n bundle files not in index.html, $((s/1048576)) MB (some are loaded by the main bundle itself, checked before removal)"
done
line "cron jobs"
crontab -l 2>/dev/null | grep -v '^#' | sed 's/[A-Za-z0-9]\{24,\}/[hidden]/g'
echo; echo INVENTORY-DONE
