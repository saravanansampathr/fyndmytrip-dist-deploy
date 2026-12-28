#!/bin/bash
# FyndMyTrip server tidy-up (Dec 2026): puts everything for each environment
# under one top folder, and removes old copies.
#
#   ~/fyndmytrip.com/        live    site/ (fyndmytrip.com)  api/ (api.fyndmytrip.com)
#   ~/demo.fyndmytrip.com/   demo    site/ (demo.fyndmytrip.com, ota.fyndglobal.in)  api/ (api-demo.fyndmytrip.com)
#   each also holds backups/, tools/ and README.txt
#
# Run one step at a time, demo first, checking the sites after each:
#   bash tidy.sh plan                 read only: what each step would touch
#   bash tidy.sh backup  demo|live    fresh backup: site, API code, database
#   bash tidy.sh clean   demo|live    old nightly copies, old code packages, error_log
#   bash tidy.sh clean-shared         old release backups/uploads and loose copies
#   bash tidy.sh site-copy demo|live  copies the website into <top>/site
#   (then change the domain's document root in cPanel > Domains)
#   bash tidy.sh site-finish demo|live  removes the old copy at <top> (needs docroot = <top>/site)
#   bash tidy.sh api-move demo|live   moves the API into <top>/api, old path kept as a link
#   bash tidy.sh organise demo|live   backups, tools, README
#   bash tidy.sh verify  demo|live
set -uo pipefail
H=/home/saisaran1987
PHP=/opt/cpanel/ea-php85/root/usr/bin/php
HERE="$(cd "$(dirname "$0")" && pwd)"
STEP="${1:-}"; ENVN="${2:-}"

env_vars() {
  case "$1" in
    live) TOP=$H/fyndmytrip.com; APIOLD=$H/api.fyndmytrip.com; DOM=fyndmytrip.com; APIDOM=api.fyndmytrip.com ;;
    demo) TOP=$H/demo.fyndmytrip.com; APIOLD=$H/api-demo.fyndmytrip.in; DOM=demo.fyndmytrip.com; APIDOM=api-demo.fyndmytrip.com ;;
    *) echo "say demo or live"; exit 2 ;;
  esac
  if [ -L "$APIOLD" ]; then API=$TOP/api; else API=$APIOLD; fi
  [ -f "$API/artisan" ] || { echo "API folder not found: $API"; exit 3; }
}
# names that belong to the new layout at the top folder
NEWNAMES=" site api backups tools redirects README.txt "
docroot_of() { uapi --output=json DomainInfo single_domain_data domain="$1" | $PHP -r '$j=json_decode(stream_get_contents(STDIN),true); echo $j["result"]["data"]["documentroot"] ?? "?";'; }
code() { curl -s -o /dev/null -w "%{http_code}" --max-time 30 "$1"; }

case "$STEP" in
plan)
  for e in demo live; do env_vars $e
    echo "=== $e  top=$TOP  api=$API  docroot($DOM)=$(docroot_of $DOM)  docroot($APIDOM)=$(docroot_of $APIDOM)"
    echo "-- nightly backups (newest of each kind kept):"; ls -la --time-style=+%F_%R "$API/storage/app/backups" | tail -n +2
    echo "-- old packages in API root:"; find "$API" -maxdepth 1 -type f \( -name '*.tar.gz' -o -name app.zip -o -name totalapp.zip \) -printf '%TY-%Tm-%Td %s %f\n' | sort | awk '{n++; s+=$2} NR<=3 {print} END {print n" files, "int(s/1048576)" MB"}'
    find "$API" -maxdepth 1 -type f \( -name '*.tar.gz' -o -name app.zip -o -name totalapp.zip \) -newermt '2026-12-01' -printf 'NEWER THAN DEC 1: %f\n'
    ls -la "$API/error_log" 2>/dev/null
    echo "-- public/storage: $(readlink "$API/public/storage")"
    echo "-- files naming the old API path:"; grep -rlI --exclude-dir=vendor --exclude-dir=node_modules --exclude-dir=storage "$APIOLD" "$API" 2>/dev/null | head -5
  done
  echo "=== deploy-backups to remove (before Dec 27):"; find $H/deploy-backups -mindepth 1 -maxdepth 1 ! -newermt '2026-12-27 00:00' -printf '%f ' ; echo; find $H/deploy-backups -mindepth 1 -maxdepth 1 ! -newermt '2026-12-27 00:00' -exec du -sm {} + | awk '{s+=$1} END {print s" MB"}'
  echo "=== deploy-backups kept:"; find $H/deploy-backups -mindepth 1 -maxdepth 1 -newermt '2026-12-27 00:00' -printf '%TY-%Tm-%Td_%TH:%TM %f\n' | sort
  echo "=== deploy-uploads to remove (before Dec 27, ba1 and ops kept):"; find $H/deploy-uploads -mindepth 1 -maxdepth 1 ! -newermt '2026-12-27 00:00' ! -name ba1 ! -name ops -printf '%f ' ; echo; find $H/deploy-uploads -mindepth 1 -maxdepth 1 ! -newermt '2026-12-27 00:00' ! -name ba1 ! -name ops -exec du -sm {} + | awk '{s+=$1} END {print s" MB"}'
  echo "=== deploy-uploads kept:"; find $H/deploy-uploads -mindepth 1 -maxdepth 1 \( -newermt '2026-12-27 00:00' -o -name ba1 -o -name ops \) -printf '%TY-%Tm-%Td_%TH:%TM %f\n' | sort
  echo "=== loose copies:"; ls -lad --time-style=+%F_%R $H/fmt-backups-20261217 $H/deploy_tmp $H/rel-20261228 $H/rel-20261228b $H/deploy-2026122*.sh $H/deploy-2026122*.log $H/b2b1 2>&1
  echo "=== WhatsApp staging (held):"; ls -lad --time-style=+%F_%R $H/wa6-stage $H/wa8-stage $H/wa9-stage $H/wa10-stage $H/wa8-tools $H/api-wa*.zip $H/wa8b.zip $H/wa8c.zip $H/portal-wa8.zip $H/wa6-routes.php $H/wa8-routes.php $H/wa8-seo.php $H/wa10-merge.php 2>&1
  echo "=== redirect folders:"; ls -la $H/fyndmytrip.in $H/fyndmytrip-in-redirect; echo "partner/wa:"; ls -a $H/partner.fyndmytrip.com $H/wa.fyndmytrip.com
  ;;
backup)
  env_vars "$ENVN"; B=$H/deploy-backups/tidy-$ENVN; mkdir -p "$B"; chmod 700 "$B"
  tar czf "$B/site.tgz" -C "$TOP" --exclude=./api --exclude=./backups . && echo "site.tgz ok $(du -h "$B/site.tgz" | cut -f1)"
  tar czf "$B/api-code.tgz" -C "$API" --exclude=./storage/app/backups --exclude=./storage/app/public --exclude='./*.tar.gz' --exclude=./app.zip --exclude=./totalapp.zip --exclude=./error_log . && echo "api-code.tgz ok $(du -h "$B/api-code.tgz" | cut -f1)"
  CNF=$(mktemp); DB=$(cd "$API" && $PHP "$HERE/write_mycnf.php" "$CNF")
  mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"; rm -f "${CNF:?}"
  echo "db.sql.gz $(du -h "$B/db.sql.gz" | cut -f1) last line: $(zcat "$B/db.sql.gz" | tail -1)"
  crontab -l > "$B/crontab.txt"; chmod 600 "$B/crontab.txt"; echo "crontab saved ($(wc -l < "$B/crontab.txt") lines)"
  N=$(ls -t "$API"/storage/app/backups/uploads_*.zip | head -1); echo "uploads copy kept: $N $(du -h "$N" | cut -f1)"; unzip -l "$N" | tail -1
  echo BACKUP-DONE ;;
clean)
  env_vars "$ENVN"; D="$API/storage/app/backups"; freed0=$(du -sm "$API" | cut -f1)
  for pre in uploads_ database_; do
    echo "kept $(ls -t "$D"/${pre}* 2>/dev/null | head -1)"
    ls -t "$D"/${pre}* 2>/dev/null | tail -n +2 | while read -r f; do echo "remove $f"; rm -f -- "${f:?}"; done
  done
  find "$API" -maxdepth 1 -type f \( -name '*.tar.gz' -o -name app.zip -o -name totalapp.zip \) ! -newermt '2026-12-01' -print -delete | wc -l | sed 's/$/ old packages removed/'
  if [ -f "$API/error_log" ]; then tail -n 2000 "$API/error_log" > "$API/error_log.tmp" && mv "$API/error_log.tmp" "$API/error_log"; echo "error_log now $(du -h "$API/error_log" | cut -f1)"; fi
  (cd "$API" && $PHP artisan tinker --execute='app(App\Domains\Settings\Services\SettingsService::class)->put("monitoring", ["backup_keep_days" => 2]); echo "keep days: ".app(App\Domains\Settings\Services\SettingsService::class)->value("monitoring","backup_keep_days")."\n";')
  echo "API folder was ${freed0} MB, now $(du -sm "$API" | cut -f1) MB"; echo CLEAN-DONE ;;
clean-shared)
  before=$(du -sm $H/deploy-backups $H/deploy-uploads | awk '{s+=$1} END {print s}')
  find /home/saisaran1987/deploy-backups -mindepth 1 -maxdepth 1 ! -newermt '2026-12-27 00:00' -exec rm -rf -- {} +
  find /home/saisaran1987/deploy-uploads -mindepth 1 -maxdepth 1 ! -newermt '2026-12-27 00:00' ! -name ba1 ! -name ops -exec rm -rf -- {} +
  find /home/saisaran1987 -maxdepth 1 \( -name fmt-backups-20261217 -o -name deploy_tmp -o -name b2b1 \) -print -exec rm -rf -- {} +
  # today's loose release files only if untouched for 3 hours (another task may still use them)
  find /home/saisaran1987 -maxdepth 1 \( -name 'rel-20261228*' -o -name 'deploy-2026122*.sh' -o -name 'deploy-2026122*.log' \) -mmin +180 -print -exec rm -rf -- {} +
  echo "deploy folders were ${before} MB, now $(du -sm $H/deploy-backups $H/deploy-uploads | awk '{s+=$1} END {print s}') MB"; echo CLEAN-SHARED-DONE ;;
site-copy)
  env_vars "$ENVN"; mkdir -p "$TOP/site"
  find "$TOP" -mindepth 1 -maxdepth 1 -printf '%f\n' | while read -r n; do
    case "$NEWNAMES" in *" $n "*) continue ;; esac
    cp -a -- "$TOP/$n" "$TOP/site/"
  done
  diff -rq --exclude=site --exclude=api --exclude=backups --exclude=tools --exclude=redirects --exclude=README.txt "$TOP" "$TOP/site" | grep -v "^Only in $TOP/site" | head; echo SITE-COPY-DONE ;;
docroot)
  echo "Change document roots in cPanel > Domains (Manage > New Document Root)."; echo "now: $2 -> $(docroot_of "$2")" ;;
site-finish)
  env_vars "$ENVN"; [ "$(docroot_of "$DOM")" = "$TOP/site" ] || { echo "docroot of $DOM is not $TOP/site yet"; exit 5; }
  [ -f "$TOP/site/index.html" ] || { echo "site copy missing"; exit 6; }
  find "$TOP" -mindepth 1 -maxdepth 1 -printf '%f\n' | while read -r n; do
    case "$NEWNAMES" in *" $n "*) continue ;; esac
    [ -n "$n" ] && [ -e "$TOP/site/$n" ] && rm -rf -- "${TOP:?}/${n:?}" && echo "old copy removed: $n"
  done; echo SITE-FINISH-DONE ;;
api-move)
  env_vars "$ENVN"; [ -L "$APIOLD" ] && { echo "already moved"; exit 0; }
  [ "$(docroot_of "$DOM")" = "$TOP/site" ] || { echo "website must be in $TOP/site first"; exit 5; }
  [ -e "$TOP/api" ] && { echo "$TOP/api exists"; exit 7; }
  mv -- "$APIOLD" "$TOP/api" && ln -s "$TOP/api" "$APIOLD" && echo "moved, link $APIOLD -> $TOP/api"
  API=$TOP/api; ln -sfn ../storage/app/public "$API/public/storage" && echo "public/storage -> $(readlink "$API/public/storage")"
  T=$(mktemp); crontab -l > "$T"; sed -i "s#cd $APIOLD && #cd $API \\&\\& #" "$T"; crontab "$T"; rm -f "${T:?}"; crontab -l | grep -c "cd $API && " | sed 's/$/ scheduled job(s) now use the new folder/'
  (cd "$API" && $PHP artisan optimize:clear >/dev/null && echo "caches cleared"); echo API-MOVE-DONE ;;
organise)
  env_vars "$ENVN"; mkdir -p "$TOP/backups" "$TOP/tools"; chmod 700 "$TOP/backups"
  # other tasks' newest release backups (partner API, WhatsApp) stay in ~/deploy-backups until those tasks finish
  find $H/deploy-backups -mindepth 1 -maxdepth 1 -name "*-$ENVN" ! -name 'tjp*' ! -name 'wa*' -exec mv -t "$TOP/backups/" -- {} + ; echo "backups: $(ls "$TOP/backups" | tr '\n' ' ')"
  cp "$HERE/tidy.sh" "$HERE/write_mycnf.php" "$TOP/tools/"; [ -f "$HERE/README-$ENVN.txt" ] && cp "$HERE/README-$ENVN.txt" "$TOP/README.txt"; echo ORGANISE-DONE ;;
verify)
  env_vars "$ENVN"
  for u in "https://$DOM/" "https://$DOM/flights" "https://$DOM/my-bookings" "https://$DOM/fmt-agent-price.js" "https://$APIDOM/up"; do echo "$(code "$u") $u"; done
  for u in "https://$DOM/api/.env" "https://$DOM/README.txt" "https://$DOM/backups/" "https://$DOM/site/index.html"; do echo "$(code "$u") $u (must not be 200)"; done
  echo "docroot($DOM)=$(docroot_of $DOM) docroot($APIDOM)=$(docroot_of $APIDOM)"; (cd "$API" && $PHP artisan schedule:list 2>&1 | head -3) ;;
*) sed -n 2,21p "$0" ;;
esac
