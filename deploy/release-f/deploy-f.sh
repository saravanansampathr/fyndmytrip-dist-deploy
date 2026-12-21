#!/bin/bash
# FyndMyTrip release f (Dec 21 2026): back up, unpack and check one environment.
#   bash deploy-f.sh demo|live check|backup|apply
# Rollback (if needed):
#   cd ~ && tar xzf deploy-backups/f-<env>/site.tgz && tar xzf deploy-backups/f-<env>/api.tgz
#   gunzip < deploy-backups/f-<env>/db.sql.gz | mysql <db>   (database, only if the migration must be undone)
set -euo pipefail
U=$HOME/deploy-uploads/dec20
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=api-demo.fyndmytrip.in; SZ="site-demo-f1.zip site-demo-f2.zip site-demo-f3.zip"; MAN=site-demo.sha256;;
  live) echo "live is not part of release f yet"; exit 1;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
B=$HOME/deploy-backups/f-$1
env_get(){ grep -E "^$1=" "$HOME/$API/.env" | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//"; }
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c SHA256SUMS6
    ls -d "$HOME/$SITE" "$HOME/$API" "$HOME/$API/artisan"
    echo "db: $(env_get DB_CONNECTION) $(env_get DB_DATABASE)";;
  backup)
    mkdir -p "$B"; cd "$HOME"
    tar czf "$B/site.tgz" "$SITE"
    tar czf "$B/api.tgz" --exclude="$API/vendor" --exclude="$API/node_modules" --exclude="$API/storage/logs" \
      --exclude="$API/storage/framework/cache" --exclude="$API/storage/framework/sessions" --exclude="$API/storage/framework/views" --exclude="$API/storage/app" --exclude="$API/totalapp.zip" --exclude="$API/app.zip" "$API"
    if [ "$(env_get DB_CONNECTION)" = mysql ]; then
      MYSQL_PWD="$(env_get DB_PASSWORD)" mysqldump --single-transaction --no-tablespaces -h "$(env_get DB_HOST)" -P "$(env_get DB_PORT || echo 3306)" \
        -u "$(env_get DB_USERNAME)" "$(env_get DB_DATABASE)" | gzip > "$B/db.sql.gz"
    fi
    ls -la "$B"; gzip -t "$B"/*.gz 2>/dev/null; tar tzf "$B/site.tgz" | wc -l; echo BACKUP-OK;;
  apply)
    cd "$HOME/$SITE" && for z in $SZ; do unzip -o -q "$U/$z"; done
    BAD=$(sha256sum -c --quiet "$MAN" 2>&1 | grep -v ': OK' || true); rm -f "$MAN"
    if [ -n "$BAD" ]; then echo "SITE FILES THAT DIFFER:"; echo "$BAD" | head -40; else echo SITE-OK; fi
    cd "$HOME/$API" && unzip -o -q "$U/api-f.zip"
    php artisan migrate --force && php artisan optimize:clear && echo API-OK;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
