#!/bin/bash
# FyndMyTrip release p (Dec 22 2026): CRM coupons and offer banners.
#  - CRM > Settings > "Coupons & offer banners": create coupon codes, make a 1200x500 banner for each
#    (pink, navy or your own photo), preview it, publish it to the website or take it off
#  - service pages show a published coupon's banner in their Offers section
#  - artisan holiday:own-photos <folder> [--commit] imports your own holiday photos by file name
# No database change: coupons and offers use the existing coupons and content tables.
#   bash deploy-p.sh demo|live check|backup|apply
# Upload into ~/deploy-uploads/dec20/: this script, SHA256SUMS16, api-base-p.sha256, api-p.sha256,
# site-<env>-p.zip, api-p.zip
# Rollback:
#   cd ~ && tar xzf deploy-backups/p-<env>/site.tgz && tar xzf deploy-backups/p-<env>/api.tgz
#   cd ~/<api dir> && rm -f app/Http/Controllers/Api/CouponAdminController.php app/Domains/Coupons/Services/OfferBannerRenderer.php \
#      app/Console/Commands/ImportOwnHolidayPhotos.php && php artisan optimize:clear
set -euo pipefail
U=$HOME/deploy-uploads/dec20
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=api-demo.fyndmytrip.in; SZ=site-demo-p.zip; MAN=site-demo.sha256;;
  live) SITE=fyndmytrip.com;      API=api.fyndmytrip.com;     SZ=site-live-p.zip; MAN=site-live.sha256;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
B=$HOME/deploy-backups/p-$1
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --ignore-missing SHA256SUMS16 && [ -f "$SZ" ] && [ -f api-p.zip ]
    ls -d "$HOME/$SITE" "$HOME/$API/artisan"
    # banners need PHP's GD with TrueType fonts
    php -r 'exit(function_exists("imagettftext") && function_exists("imagecreatefrompng") ? 0 : 1);' && echo "GD fonts: OK" || { echo "PHP GD WITHOUT FREETYPE: stop"; exit 1; }
    for f in $(awk '{print $2}' "$U/api-base-p.sha256" | sort -u); do
      h=$(sha256sum "$HOME/$API/$f" | cut -d' ' -f1)
      grep -q "^$h  $f$" "$U/api-base-p.sha256" && echo "$f: OK" || { echo "$f DIFFERS FROM THE BUILD BASE: stop and check"; exit 1; }
    done
    echo CHECK-OK;;
  backup)
    mkdir -p "$B"; cd "$HOME"
    tar czf "$B/site.tgz" --exclude="$SITE/img/visa" "$SITE"
    tar czf "$B/api.tgz" --exclude="$API/vendor" --exclude="$API/node_modules" --exclude="$API/storage" --exclude="$API/totalapp.zip" --exclude="$API/app.zip" "$API"
    ( cd "$HOME/$API"
      val() { grep -E "^$1=" .env | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//"; }
      MYSQL_PWD="$(val DB_PASSWORD)" mysqldump --single-transaction --no-tablespaces --routines \
        -h "$(val DB_HOST)" -P "$(val DB_PORT)" -u "$(val DB_USERNAME)" "$(val DB_DATABASE)" | gzip > "$B/db.sql.gz" )
    ls -la "$B"; gzip -t "$B"/*gz; [ "$(stat -c %s "$B/db.sql.gz")" -gt 100000 ] || { echo "DATABASE DUMP TOO SMALL"; exit 1; }
    echo BACKUP-OK;;
  apply)
    cd "$HOME/$SITE" && unzip -o -q "$U/$SZ"
    BAD=$(sha256sum -c --quiet "$MAN" 2>&1 | grep -v ': OK' || true); rm -f "$MAN"
    if [ -n "$BAD" ]; then echo "SITE FILES THAT DIFFER:"; echo "$BAD" | head -40; else echo SITE-OK; fi
    cd "$HOME/$API" && unzip -o -q "$U/api-p.zip" && sha256sum -c --quiet "$U/api-p.sha256"
    php artisan optimize:clear >/dev/null && php artisan route:list --path=admin/coupons 2>/dev/null | grep -q publish && echo API-OK;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
