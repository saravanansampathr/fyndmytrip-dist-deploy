# WhatsApp release 3 (demo first)

Two files: each connected WhatsApp business account gets its own webhook
address (override_callback_uri), so the Meta app's callback URL stays as it is.

    cd ~ && R=~/api-demo.fyndmytrip.in && B=~/deploy-backups/wa3-demo && mkdir -p $B
    (cd $R && zip -q $B/before.zip config/whatsapp.php app/Domains/WhatsApp/Services/MetaCloudClient.php .env)
    sha256sum api-wa3.zip   # must match api-wa3.zip.sha256
    unzip -o api-wa3.zip -d $R && (cd $R && php artisan optimize:clear >/dev/null && php artisan config:show whatsapp.webhook_url)

Undo: unzip -o ~/deploy-backups/wa3-demo/before.zip -d ~/api-demo.fyndmytrip.in && php artisan optimize:clear
