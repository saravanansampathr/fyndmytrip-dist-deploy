# WhatsApp release 7 (demo first): WhatsApp inside the CRM login

api-wa7.zip    -> API (inbox opens bookings in the CRM; timeline search_phone)
portal-wa7.zip -> patch run ON THE SERVER against demo's own portal folder, so
                  layers already there (legal pages, assistant) are kept.

    cd ~ && sha256sum -c SHA256SUMS
    R=~/api-demo.fyndmytrip.in && B=~/deploy-backups/wa7-demo && mkdir -p $B
    (cd $R && zip -q $B/api-before.zip app/Domains/WhatsApp/Services/ContactTimeline.php public/wa/wa.js public/wa/index.html)
    unzip -o api-wa7.zip -d $R && (cd $R && php artisan optimize:clear)
    F=<demo portal web root>        # the folder demo.fyndmytrip.com serves (has index.html and assets/)
    (cd $F && zip -qr $B/portal-before.zip index.html assets)
    rm -rf ~/wa7-tools && mkdir ~/wa7-tools && unzip -q portal-wa7.zip -d ~/wa7-tools
    python3 ~/wa7-tools/tools/whatsapp-inbox/patch_whatsapp_inbox.py $F

Allow the portal to frame the inbox: demo's API .env needs
WHATSAPP_EMBED_PARENTS=https://demo.fyndmytrip.com unless FRONTEND_URL is already that.

Undo: unzip -o $B/api-before.zip -d $R; rm -rf $F/assets && unzip -o $B/portal-before.zip -d $F && rm $F/fmt-whatsapp.js
