# WhatsApp release 4 (demo first): regular offers

Broadcasts can have a send time and repeat every week or month (migration 000180).

    cd ~ && R=~/api-demo.fyndmytrip.in && B=~/deploy-backups/wa4-demo && mkdir -p $B
    sha256sum -c api-wa4.zip.sha256
    (cd $R && zip -q $B/before.zip app/Domains/WhatsApp/Models/WhatsAppBroadcast.php app/Domains/WhatsApp/Services/Broadcasts.php app/Http/Controllers/Api/WhatsAppBroadcastController.php public/wa/index.html public/wa/wa-crm.js)
    unzip -o api-wa4.zip -d $R && cd $R && php artisan migrate --force && php artisan optimize:clear

Undo: cd $R && php artisan migrate:rollback --step=1 --force && unzip -o ~/deploy-backups/wa4-demo/before.zip -d $R && rm database/migrations/2024_02_01_000180_whatsapp_broadcast_repeat.php && php artisan optimize:clear
