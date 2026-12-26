#!/bin/bash
# FyndMyTrip release o (Dec 22 2026): everything since release l, in one step.
#  - cruise search card (destination by city, sail month, nights, cruise line) + GET /cruises/options
#  - visa list of all 201 countries, route and destination card photos
#  - smaller ™ on the logo (site, PDFs), buses round trip route-first with one calendar,
#    multi-city Search inside the home card, visa card keeps its size
#  - offers on every service page (CRM coupons and offers), package cards and destination
#    tiles show no credit-needed photo
# No database change (the backup still takes a full database dump).
#   bash deploy-o.sh demo|live check|backup|apply
# Upload into ~/deploy-uploads/dec20/: this script, SHA256SUMS15, api-base-o.sha256, api-o.sha256,
# site-<env>-o.zip, api-o.zip
# Rollback:
#   cd ~ && tar xzf deploy-backups/o-<env>/site.tgz && tar xzf deploy-backups/o-<env>/api.tgz
#   cd ~/<api dir> && rm -f app/Domains/Suppliers/Contracts/ListsCruiseCatalogue.php config/cruise.php   (only if they were new)
#   php artisan optimize:clear
#   database (only if ever needed): gunzip -c deploy-backups/o-<env>/db.sql.gz | mysql <database>
set -euo pipefail
U=$HOME/deploy-uploads/dec20
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=api-demo.fyndmytrip.in; SZ=site-demo-o.zip; MAN=site-demo.sha256;;
  live) SITE=fyndmytrip.com;      API=api.fyndmytrip.com;     SZ=site-live-o.zip; MAN=site-live.sha256;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
B=$HOME/deploy-backups/o-$1
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --ignore-missing SHA256SUMS15 && [ -f "$SZ" ] && [ -f api-o.zip ]
    ls -d "$HOME/$SITE" "$HOME/$API/artisan"
    # Server files this release replaces must be a version it knows (live base, demo after m/n, or this one).
    for f in $(awk '{print $2}' "$U/api-base-o.sha256" | sort -u); do
      if [ ! -f "$HOME/$API/$f" ]; then echo "$f: new"; continue; fi
      h=$(sha256sum "$HOME/$API/$f" | cut -d' ' -f1)
      grep -q "^$h  $f$" "$U/api-base-o.sha256" && echo "$f: OK" || { echo "$f DIFFERS FROM THE BUILD BASE: stop and check"; exit 1; }
    done
    echo CHECK-OK;;
  backup)
    mkdir -p "$B"; cd "$HOME"
    tar czf "$B/site.tgz" --exclude="$SITE/img/visa" "$SITE"
    tar czf "$B/api.tgz" --exclude="$API/vendor" --exclude="$API/node_modules" --exclude="$API/storage" --exclude="$API/totalapp.zip" --exclude="$API/app.zip" "$API"
    # full database dump; the credentials stay in the API's .env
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
    cd "$HOME/$API" && unzip -o -q "$U/api-o.zip" && sha256sum -c --quiet "$U/api-o.sha256"
    php artisan optimize:clear >/dev/null && php artisan route:list --path=cruises 2>/dev/null | grep -q options && echo API-OK;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
