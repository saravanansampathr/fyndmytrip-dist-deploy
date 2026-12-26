# WhatsApp release 6 (demo first): link a number with a permanent key

Number tab: "Link a number added in WhatsApp Manager" takes the WhatsApp
account id, phone number id, a system user's permanent key and the number's
6-digit PIN. The server subscribes the account's webhooks (with the override
to this API), registers the number with the PIN, and saves it as the WhatsApp
gateway. Also adds /api/whatsapp/embed for the inbox inside the CRM login.

Unzip to a staging folder first and compare with the server's copies, because
routes/api.php and SecurityHeaders.php may carry other releases' changes:

    cd ~ && R=~/api-demo.fyndmytrip.in && B=~/deploy-backups/wa6-demo && S=~/wa6-stage
    sha256sum -c api-wa6.zip.sha256
    rm -rf $S && mkdir -p $S $B && unzip -q api-wa6.zip -d $S
    (cd $S && find . -type f | while read f; do diff -q "$f" "$R/$f" >/dev/null 2>&1 || echo "changes: $f"; done)
    (cd $R && zip -q $B/before.zip $(cd $S && find . -type f ! -name WhatsAppEmbedController.php))
    cp -r $S/. $R/ && cd $R && php artisan optimize:clear

Undo: unzip -o ~/deploy-backups/wa6-demo/before.zip -d $R && rm $R/app/Http/Controllers/Api/WhatsAppEmbedController.php && php artisan optimize:clear
