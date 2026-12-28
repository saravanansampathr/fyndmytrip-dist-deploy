#!/bin/bash
# Adds the cab driver and flight time-change WhatsApp messages (31 templates).
# Usage: bash apply.sh <api folder>   e.g. ~/demo.fyndmytrip.com/api
# Backs up every file it touches; stops before changing anything if a file
# on the server is not the version this release was built from.
set -u
API=${1:?api folder}; HERE=$(cd "$(dirname "$0")" && pwd)
B=~/deploy-backups/wa-templates-31-$(basename "$(dirname "$API")")-$(date +%Y%m%d-%H%M); mkdir -p "$B"
declare -A OLD=(
 [config/whatsapp_templates.php]=d8e98aee0ee93e94221ff38d3ecc1ad2
 [app/Domains/WhatsApp/Services/StageMessages.php]=a293844b6be677cd9b1c067d634cbb5c
 [app/Http/Controllers/Api/WhatsAppInboxController.php]=96ad8ee539e2b44f319f4ee0fec7d973
 [public/wa/wa.js]=3659975ab3752e9fe6ded4983bc68c48
 [public/wa/inbox.html]=5f305427b30b7ac86cf716f73d3984af
)
bad=0
for f in "${!OLD[@]}"; do
  have=$(md5sum "$API/$f" | cut -c1-32)
  new=$(md5sum "$HERE/files/$f" | cut -c1-32)
  if [ "$have" = "$new" ]; then echo "SAME $f"; elif [ "$have" != "${OLD[$f]}" ]; then echo "DIFFERENT $f"; bad=1; else echo "OK $f"; fi
done
[ $bad = 1 ] && { echo "STOPPED: nothing changed"; exit 1; }
N="$API/config/notification_templates.php"
cd "$API" && tar czf "$B/before.tgz" "${!OLD[@]}" config/notification_templates.php && echo "BACKUP $B"
for f in "${!OLD[@]}"; do cp "$HERE/files/$f" "$API/$f"; done
grep -q "'cab_driver_assigned' =>" "$N" || sed -i "s#    'offer_brochure' => 'WhatsApp: offer with a PDF brochure',#&\n    'cab_driver_assigned' => 'Cab: driver and car assigned',\n    'flight_schedule_changed' => 'Flight: airline changed the time',#" "$N"
for f in config/whatsapp_templates.php config/notification_templates.php app/Domains/WhatsApp/Services/StageMessages.php app/Http/Controllers/Api/WhatsAppInboxController.php; do php -l "$API/$f" | grep -v '^No syntax' ; done
cd "$API" && php artisan config:clear >/dev/null && php artisan whatsapp:templates check | grep -c '✓' | sed 's/^/TEMPLATES-OK /'
echo APPLY-DONE
