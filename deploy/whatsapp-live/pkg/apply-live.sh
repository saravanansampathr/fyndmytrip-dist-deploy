#!/bin/bash
# WhatsApp live release. Backs up first (API files, .env, site, database). Stops if any edit does not fit.
# bash ~/walive/apply-live.sh ~/fyndmytrip.com/api ~/fyndmytrip.com/site
set -u
API="$1"; SITE="$2"; HERE="$(cd "$(dirname "$0")" && pwd)"
B=~/deploy-backups/walive-$(date +%Y%m%d-%H%M); mkdir -p "$B"
FILES=$(python3 -c "import json;print(' '.join(sorted({e['file'] for e in json.load(open('$HERE/edits.json'))})))")
cd "$API" && zip -qr "$B/api-before.zip" $FILES .env && echo API-BACKUP-OK || { echo API-BACKUP-FAILED; exit 1; }
cd "$SITE" && zip -qr "$B/site-before.zip" index.html seo assets fmt-*.js && echo SITE-BACKUP-OK || { echo SITE-BACKUP-FAILED; exit 1; }
cd "$API" && php artisan backup:run --no-files 2>&1 | tail -1 && ls -t storage/app/backups | head -1 && echo DB-BACKUP-OK || { echo DB-BACKUP-FAILED; exit 1; }
php "$HERE/apply.php" "$API" || { echo "EDITS-STOPPED: nothing else done"; exit 1; }
cp -r "$HERE/files/." "$API/" && echo NEW-FILES-OK
cd "$API" && for f in $FILES; do case "$f" in *.php) php -l "$f" >/dev/null || echo "SYNTAX-ERROR $f";; esac; done
for m in 2024_02_01_000178_create_whatsapp_tables 2024_02_01_000179_whatsapp_crm_teams_broadcasts_connections 2024_02_01_000180_whatsapp_broadcast_repeat 2026_12_28_000001_create_whatsapp_addon_charges_table; do
  php artisan migrate --force --path=database/migrations/$m.php 2>&1 | tail -1; done
php artisan db:seed --class=RolePermissionSeeder --force 2>&1 | tail -1
php artisan optimize:clear >/dev/null && echo CACHE-CLEARED
echo "ROUTES $(php artisan route:list --path=whatsapp | grep -c whatsapp)"
python3 "$HERE/site-tools/whatsapp-inbox/patch_whatsapp_inbox.py" "$SITE" && python3 "$HERE/site-tools/shell_pages.py" "$SITE" \
  && python3 "$HERE/site-tools/whatsapp-addon/patch_whatsapp_addon.py" "$SITE" && python3 "$HERE/site-tools/release/name_bundle.py" "$SITE" && echo SITE-OK
echo "BACKUP $B"; echo APPLY-LIVE-DONE
