#!/bin/bash
# FyndMyTrip release l (Dec 22 2026): logo with the ™ drawn in (release k, versioned so browsers
# drop the old cached logo), insurance type and home country, the visa popup and card details,
# leads (holiday itinerary by email, visa checklist by email, quick sign-up at visa Apply,
# CRM → Leads). Adds one table (marketing_leads).
#   bash deploy-l.sh demo|live check|backup|apply
# Upload into ~/deploy-uploads/dec20/: this script, SHA256SUMS12, api-base-l.sha256, site-<env>-l.zip, api-l.zip
# Rollback:
#   cd ~ && tar xzf deploy-backups/l-<env>/site.tgz && tar xzf deploy-backups/l-<env>/api.tgz
#   (the new marketing_leads table can stay; or: php artisan migrate:rollback --step=1)
set -euo pipefail
U=$HOME/deploy-uploads/dec20
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=api-demo.fyndmytrip.in; SZ=site-demo-l.zip; MAN=site-demo.sha256;;
  live) SITE=fyndmytrip.com;      API=api.fyndmytrip.com;     SZ=site-live-l.zip; MAN=site-live.sha256;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
B=$HOME/deploy-backups/l-$1
env_get(){ grep -E "^$1=" "$HOME/$API/.env" | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//"; }
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --ignore-missing SHA256SUMS12 && [ -f "$SZ" ] && [ -f api-l.zip ]
    ls -d "$HOME/$SITE" "$HOME/$API/artisan"
    # The three server files this release replaces must be the versions it was built on
    # (or this release's own, when it is applied again).
    for f in $(awk '{print $2}' "$U/api-base-l.sha256" | sort -u); do
      h=$(sha256sum "$HOME/$API/$f" | cut -d' ' -f1)
      grep -q "^$h  $f$" "$U/api-base-l.sha256" && echo "$f: OK" || { echo "$f DIFFERS FROM THE BUILD BASE: stop and check"; exit 1; }
    done
    echo "db: $(env_get DB_CONNECTION) $(env_get DB_DATABASE)"; echo CHECK-OK;;
  backup)
    mkdir -p "$B"; cd "$HOME"
    tar czf "$B/site.tgz" --exclude="$SITE/img/visa" "$SITE"
    tar czf "$B/api.tgz" --exclude="$API/vendor" --exclude="$API/node_modules" --exclude="$API/storage" --exclude="$API/totalapp.zip" --exclude="$API/app.zip" "$API"
    if [ "$(env_get DB_CONNECTION)" = mysql ]; then
      MYSQL_PWD="$(env_get DB_PASSWORD)" mysqldump --single-transaction --no-tablespaces -h "$(env_get DB_HOST)" -P "$(env_get DB_PORT || echo 3306)" \
        -u "$(env_get DB_USERNAME)" "$(env_get DB_DATABASE)" | gzip > "$B/db.sql.gz"
    fi
    ls -la "$B"; gzip -t "$B"/*gz; echo BACKUP-OK;;
  apply)
    cd "$HOME/$SITE" && unzip -o -q "$U/$SZ"
    BAD=$(sha256sum -c --quiet "$MAN" 2>&1 | grep -v ': OK' || true); rm -f "$MAN"
    if [ -n "$BAD" ]; then echo "SITE FILES THAT DIFFER:"; echo "$BAD" | head -40; else echo SITE-OK; fi
    cd "$HOME/$API" && unzip -o -q "$U/api-l.zip" && sha256sum -c --quiet api-l.sha256 && rm -f api-l.sha256
    php artisan migrate --force && php artisan optimize:clear >/dev/null && echo API-OK;;
  *) echo "usage: $0 demo|live check|backup|apply"; exit 1;;
esac
