#!/bin/bash
# FyndMyTrip release j (Dec 22 2026): release i site changes + FyndMyTrip's own
# photos for all 201 visa countries. Site files only (no API or database change).
#   bash deploy-j.sh demo|live check|backup|apply
# Upload first, into ~/deploy-uploads/dec20/: this script, SHA256SUMS10,
#   demo: site-demo-j.zip + visa-photos-j-*.zip
#   live: site-live-j-*.zip + visa-photos-j-*.zip
# Rollback (if needed):  cd ~ && rm -rf <site> && tar xzf deploy-backups/j-<env>/site.tgz
set -euo pipefail
U=$HOME/deploy-uploads/dec20
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=api-demo.fyndmytrip.in; SZ="site-demo-j.zip"; MAN=site-demo.sha256;;
  live) SITE=fyndmytrip.com;      API=api.fyndmytrip.com;     SZ="site-live-j-*.zip"; MAN=site-live.sha256;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
B=$HOME/deploy-backups/j-$1
env_get(){ grep -E "^$1=" "$HOME/$API/.env" | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//"; }
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --ignore-missing SHA256SUMS10
    for z in $SZ visa-photos-j-*.zip; do [ -f "$z" ] || { echo "MISSING $z"; exit 1; }; done
    ls -d "$HOME/$SITE" "$HOME/$API"; echo CHECK-OK;;
  backup)
    mkdir -p "$B"; cd "$HOME"
    tar czf "$B/site.tgz" "$SITE"
    tar czf "$B/api.tgz" --exclude="$API/vendor" --exclude="$API/node_modules" --exclude="$API/storage/logs" \
      --exclude="$API/storage/framework/cache" --exclude="$API/storage/framework/sessions" --exclude="$API/storage/framework/views" --exclude="$API/storage/app" --exclude="$API/totalapp.zip" --exclude="$API/app.zip" "$API"
    if [ "$(env_get DB_CONNECTION)" = mysql ]; then
      MYSQL_PWD="$(env_get DB_PASSWORD)" mysqldump --single-transaction --no-tablespaces -h "$(env_get DB_HOST)" -P "$(env_get DB_PORT || echo 3306)" \
        -u "$(env_get DB_USERNAME)" "$(env_get DB_DATABASE)" | gzip > "$B/db.sql.gz"
    fi
    ls -la "$B"; gzip -t "$B"/*.gz; tar tzf "$B/site.tgz" | wc -l; echo BACKUP-OK;;
  apply)
    cd "$HOME/$SITE"
    for z in $U/$SZ; do unzip -o -q "$z"; done
    for z in $U/visa-photos-j-*.zip; do unzip -o -q "$z"; done
    BAD=$(sha256sum -c --quiet "$MAN" 2>&1 | grep -v ': OK' || true); rm -f "$MAN"
    if [ -n "$BAD" ]; then echo "SITE FILES THAT DIFFER:"; echo "$BAD" | head -40; else echo SITE-OK; fi
    echo "visa photos: $(ls img/visa/*-800.jpg | wc -l) countries"
    # Old 1280 px licensed photos are no longer used by the page.
    rm -f img/visa/??.jpg
    cd "$HOME/$API" && php artisan optimize:clear >/dev/null && echo API-CACHE-CLEARED;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
