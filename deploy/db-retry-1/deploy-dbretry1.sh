#!/bin/bash
# FyndMyTrip db-retry-1 (Dec 30 2026): stop "Too many connections" errors. No database change.
# Cause: the hosting MySQL server allows 151 connections for every site on it together (and other
# customers of the host); it fills for a second or two, mostly in the first seconds of a minute when
# every cron job on the server starts, and whatever connects then fails with error 1040.
#  1. API: new app/Database/RetryingMySqlConnector.php waits and tries again (0.25, 0.5, 1, 2 s) when
#     the server is full; anchored edits register it (AppServiceProvider) and add connect_retries
#     (DB_CONNECT_RETRIES, default 4) to config/database.php (edits-dbretry1.json).
#  2. Cron: this site's "schedule:run" line starts 30 seconds into the minute (sleep 30;), away from
#     the minute-start rush. Only that one line changes; the whole crontab is saved first.
#   bash deploy-dbretry1.sh demo|live check|backup|apply|verify
# Upload dbretry1.tgz to ~/deploy-uploads/, then: mkdir -p dbretry1 && tar xzf dbretry1.tgz -C dbretry1
# Rollback: cd <top>/api && tar xzf ~/deploy-backups/dbretry1-<env>/api.tgz && rm -f app/Database/RetryingMySqlConnector.php && php artisan optimize:clear
#           crontab ~/deploy-backups/dbretry1-<env>/crontab.txt
set -euo pipefail
U=$HOME/deploy-uploads/dbretry1
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
API=$TOP/api
B=$HOME/deploy-backups/dbretry1-$1
NEW_API=app/Database/RetryingMySqlConnector.php
EDITS=edits-dbretry1.json
EDIT_FILES="app/Providers/AppServiceProvider.php config/database.php"
OLD_CRON="* * * * * cd $API && "
NEW_CRON="* * * * * sleep 30; cd $API && "
sha() { sha256sum "$1" | cut -d' ' -f1; }
cron_old() { crontab -l 2>/dev/null | grep -cF -- "$OLD_CRON" || true; }
cron_new() { crontab -l 2>/dev/null | grep -cF -- "$NEW_CRON" || true; }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-dbretry1 && echo "upload: OK"
    [ -f "$API/artisan" ] || { echo "$API not found: stop and check"; exit 1; }
    if [ ! -f "$API/$NEW_API" ]; then echo "api $NEW_API: new file, OK"
    elif [ "$(sha "$API/$NEW_API")" = "$(sha "$U/api/$NEW_API")" ]; then echo "api $NEW_API: already this version"
    else echo "api $NEW_API exists with other content: stop and check"; exit 1; fi
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | tail -3 || { echo "api edits: stop and check"; exit 1; }
    o=$(cron_old); n=$(cron_new)
    if [ "$n" = 1 ]; then echo "cron: already starts at 30 s"
    elif [ "$o" = 1 ]; then echo "cron: one schedule:run line for $API, will start it at 30 s"
    else echo "cron: expected one line starting '$OLD_CRON', found $o: stop and check"; exit 1; fi
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"
    [ -f "$B/api.tgz" ] || { tar czf "$B/api.tgz" -C "$API" $EDIT_FILES; gzip -t "$B/api.tgz"; }
    [ -f "$B/crontab.txt" ] || crontab -l > "$B/crontab.txt"
    if [ ! -f "$B/db.sql.gz" ]; then
      CNF=$(mktemp); DB=$(cd "$API" && "$PHP" "$TOP/tools/write_mycnf.php" "$CNF")
      mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"; rm -f "${CNF:?}"
      echo "db.sql.gz last line: $(zcat "$B/db.sql.gz" | tail -1)"
    fi
    chmod 600 "$B"/*; ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/api.tgz" ] && [ -f "$B/crontab.txt" ] && [ -f "$B/db.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }
    mkdir -p "$(dirname "$API/$NEW_API")"; cp "$U/api/$NEW_API" "$API/$NEW_API"
    "$PHP" "$U/apply_edits.php" "$API" apply "$EDITS" | tail -2
    for f in $EDIT_FILES $NEW_API; do "$PHP" -l "$API/$f" >/dev/null || { echo "PHP ERROR in $f: restoring api.tgz"; tar xzf "$B/api.tgz" -C "$API"; rm -f "$API/$NEW_API"; exit 1; }; done
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null) && echo "api caches cleared"
    if [ "$(cron_old)" = 1 ] && [ "$(cron_new)" = 0 ]; then
      T=$(mktemp); crontab -l | awk -v o="$OLD_CRON" -v n="$NEW_CRON" 'index($0,o)==1 {print n substr($0,length(o)+1); next} {print}' > "$T"
      [ "$(wc -l < "$T")" = "$(crontab -l | wc -l)" ] && crontab "$T" && echo "cron: schedule:run now starts at 30 s"; rm -f "$T"
    fi
    echo APPLY-OK;;
  verify)
    ok=1
    [ -f "$API/$NEW_API" ] && echo "api $NEW_API: in place" || { echo "api $NEW_API: missing"; ok=0; }
    n=$("$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -c "already done" || true)
    [ "$n" = 2 ] && echo "api edits: 2 of 2 in place" || { echo "api edits: $n of 2 in place"; ok=0; }
    r=$(cd "$API" && "$PHP" artisan tinker --execute="echo get_class(app('db.connector.mysql')), ' ', DB::selectOne('select 1 as ok')->ok;" 2>&1 | tail -1)
    [ "$r" = "App\\Database\\RetryingMySqlConnector 1" ] && echo "api: retrying connector in use, database answers" || { echo "api: $r"; ok=0; }
    [ "$(cron_new)" = 1 ] && echo "cron: schedule:run starts at 30 s" || { echo "cron: not changed"; ok=0; }
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
