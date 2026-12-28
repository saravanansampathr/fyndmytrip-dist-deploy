#!/bin/bash
# WhatsApp contact import, broadcast results and number safety (Dec 28).
# Usage: bash apply.sh <api folder>   e.g. ~/demo.fyndmytrip.com/api
# Stops before changing anything if a file on the server is not the version
# this release was built from. Backs up files and the two tables it alters.
set -u
API=${1:?api folder}; HERE=$(cd "$(dirname "$0")" && pwd)
B=~/deploy-backups/wa-safety-1-$(basename "$(dirname "$API")")-$(date +%Y%m%d-%H%M); mkdir -p "$B"
NEW=(app/Domains/WhatsApp/Services/ContactImport.php app/Domains/WhatsApp/Services/NumberHealth.php database/migrations/2026_12_28_000002_whatsapp_contact_import_and_broadcast_safety.php public/wa/contacts-sample.csv)
declare -A OLD=(
 [app/Domains/WhatsApp/Services/Broadcasts.php]=77c5005a4014f735515703fb6f9558d7
 [app/Domains/WhatsApp/Services/InboundHandler.php]=b28d9eacc746b0b64afcc1e0d863279d
 [app/Http/Controllers/Api/WhatsAppBroadcastController.php]=4f67ef4139ec3324419a8dcf0197921b
 [app/Http/Controllers/Api/WhatsAppInboxController.php]=3a3d97831e47d5c588ecaa1c5dcd040a
 [app/Console/Commands/WhatsAppBroadcastsSend.php]=c4de1876d3ca529e22ae012d294ee981
 [app/Domains/WhatsApp/Services/WhatsAppSpend.php]=20a6def1d6ddd593929b31b8b0225dfc
 [app/Domains/WhatsApp/Models/WhatsAppConversation.php]=ece06804b32ff313e7c8dd675173f0f1
 [app/Domains/WhatsApp/Models/WhatsAppBroadcast.php]=e55bdd217b1ff89383fccaf116b7806a
 [config/whatsapp.php]=4c08c54a0614c94cb73044449c27ee8c
 [public/wa/inbox.html]=6d63f125794933190ac23e5ca18fc872
 [public/wa/wa-crm.js]=8e36f80c2694f78eb3ce8e202c686a98
 [public/wa/wa.css]=aa056c0a3936cb7c709c4668f525bf77
)
bad=0
for f in "${!OLD[@]}"; do
  have=$(md5sum "$API/$f" | cut -c1-32); new=$(md5sum "$HERE/files/$f" | cut -c1-32)
  if [ "$have" = "$new" ]; then echo "SAME $f"; elif [ "$have" != "${OLD[$f]}" ]; then echo "DIFFERENT $f"; bad=1; else echo "OK $f"; fi
done
for f in "${NEW[@]}"; do [ -e "$API/$f" ] && ! cmp -s "$API/$f" "$HERE/files/$f" && { echo "EXISTS-DIFFERENT $f"; bad=1; }; done
grep -q "whatsapp/broadcasts/{broadcast}/cancel" "$API/routes/api.php" || { echo "ROUTE-ANCHOR-MISSING"; bad=1; }
[ $bad = 1 ] && { echo "STOPPED: nothing changed"; exit 1; }
cd "$API" && tar czf "$B/before.tgz" "${!OLD[@]}" routes/api.php && echo "BACKUP $B"
php artisan backup:run --no-files 2>&1 | tail -1   # database copy in storage/app/backups
for f in "${!OLD[@]}" "${NEW[@]}"; do mkdir -p "$API/$(dirname "$f")"; cp "$HERE/files/$f" "$API/$f"; done
grep -q "whatsapp/contacts/import" routes/api.php || sed -i "s#^\(\s*\)Route::post('/whatsapp/broadcasts/{broadcast}/cancel'.*#&\n\1Route::post('/whatsapp/broadcasts/{broadcast}/resume', [\\\\App\\\\Http\\\\Controllers\\\\Api\\\\WhatsAppBroadcastController::class, 'resume'])->whereNumber('broadcast')->middleware('throttle:10,1,post-whatsapp-broadcast-resume');\n\1Route::post('/whatsapp/contacts/import', [\\\\App\\\\Http\\\\Controllers\\\\Api\\\\WhatsAppBroadcastController::class, 'import'])->middleware('throttle:10,1,post-whatsapp-contacts-import');#" routes/api.php
for f in "${!OLD[@]}" "${NEW[@]}" routes/api.php; do case $f in *.php) php -l "$API/$f" | grep -v '^No syntax';; esac; done
php artisan migrate --force --path=database/migrations/2026_12_28_000002_whatsapp_contact_import_and_broadcast_safety.php 2>&1 | tail -1
php artisan optimize:clear >/dev/null && echo CACHE-CLEARED
echo "ROUTES $(php artisan route:list --path=whatsapp | grep -cE 'contacts/import|broadcasts/\{broadcast\}/resume')"
echo APPLY-DONE
