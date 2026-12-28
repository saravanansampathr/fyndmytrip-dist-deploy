#!/bin/bash
# FyndMyTrip release i (Dec 21 2026, logo-colour buttons, insurance travellers, scroll to top, services bar, holiday cards): back up, unpack and check one environment.
#   bash deploy-g.sh demo|live check|backup|apply
# Rollback (if needed):
#   cd ~ && tar xzf deploy-backups/i-<env>/site.tgz && tar xzf deploy-backups/i-<env>/api.tgz
#   gunzip < deploy-backups/i-<env>/db.sql.gz | mysql <db>   (database, only if the migration must be undone)
set -euo pipefail
U=$HOME/deploy-uploads/dec20
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=api-demo.fyndmytrip.in; SZ="site-demo-i.zip"; MAN=site-demo.sha256;;
  live) echo "live is not part of release i"; exit 1;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
B=$HOME/deploy-backups/i-$1
env_get(){ grep -E "^$1=" "$HOME/$API/.env" | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//"; }
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c SHA256SUMS9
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
    # No server code changes since release g: only clear the API caches.
    cd "$HOME/$API" && php artisan optimize:clear && echo API-OK;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
