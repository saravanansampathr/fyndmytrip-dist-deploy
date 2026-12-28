#!/bin/bash
# FyndMyTrip security release 5 (Dec 23 2026): compulsory two-factor for admin
# logins (super admin, staff, partner admins), and working nightly database backups
# (the backup now runs where the host disables shell_exec).
# On top of security release 4. No code that runs today changes: two server
# commands are added, and the portal opens Login security when two-factor
# setup is required.
#   bash deploy-sec5.sh demo|live check|backup|apply|require2fa|backups|verify
#   require2fa: refuses until a super admin has set up two-factor (Login security
#               page), so nobody is locked out. Undo: php artisan security:require-two-factor --off
#   backups:    adds a nightly backup job only if no scheduler/backup job exists,
#               then takes one backup now and checks the file is complete.
# Upload this folder to ~/deploy-uploads/sec5/.
# Rollback: cp deploy-backups/sec5-<env>/{index.html,fmt-money-approvals.js} <site>/ ;
#   cp deploy-backups/sec5-<env>/shell.html <site>/seo/shell.html ; remove the two files in api-new-sec5.txt ;
#   cd ~ && tar xzf deploy-backups/sec5-<env>/api.tgz ;
#   crontab deploy-backups/sec5-<env>/crontab.txt
set -euo pipefail
U=$HOME/deploy-uploads/sec5
NEWV=8e0ae00b
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=api-demo.fyndmytrip.in; APIHOST=api-demo.fyndmytrip.com;;
  live) SITE=fyndmytrip.com;      API=api.fyndmytrip.com;     APIHOST=api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|require2fa|backups|verify"; exit 1;;
esac
B=$HOME/deploy-backups/sec5-$1
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-sec5 && echo "upload: OK"
    while read -r h f; do
      now="$(sha256sum "$HOME/$API/$f" | cut -d' ' -f1)"
      if [ "$now" = "$h" ]; then echo "$f: OK"; elif grep -q "$now" "$U/api-sec5.sha256"; then echo "$f: already this version (OK)"; else echo "$f DIFFERS FROM THE EXPECTED VERSION: stop and check"; exit 1; fi
    done < "$U/api-base-sec5.sha256"
    for f in $(cat "$U/api-new-sec5.txt"); do
      if [ -e "$HOME/$API/$f" ]; then grep -q "$(sha256sum "$HOME/$API/$f" | cut -d' ' -f1)" "$U/api-sec5.sha256" && echo "$f: already this version (OK)" || { echo "$f already on server and different: stop and check"; exit 1; }; fi
    done
    grep -qx "$(sha256sum "$HOME/$SITE/fmt-money-approvals.js" | cut -d' ' -f1)" "$U/site-base-sec5.sha256" && echo "page script: a known earlier version (OK)" || { echo "page script is not a known earlier version"; exit 1; }
    echo "cron jobs now:"; crontab -l 2>/dev/null | grep -v '^#' | grep . || echo "  (none)"
    echo "newest backups:"; ls -t "$HOME/$API/storage/app/backups" 2>/dev/null | head -3 || echo "  (none)"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$HOME"
    [ -f "$B/shell.html" ] || { cp "$SITE/index.html" "$SITE/fmt-money-approvals.js" "$B/"; cp "$SITE/seo/shell.html" "$B/shell.html"; }
    tar czf "$B/api.tgz" "$API/$(awk '{print $2}' "$U/api-base-sec5.sha256")"
    crontab -l > "$B/crontab.txt" 2>/dev/null || true
    CNF="$(mktemp)"; trap 'rm -f "$CNF"' EXIT
    DB="$(cd "$HOME/$API" && php "$U/write_mycnf.php" "$CNF")"
    mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"
    gunzip -c "$B/db.sql.gz" | tail -1 | grep -q 'Dump completed' || { echo "database backup incomplete"; exit 1; }
    ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/shell.html" ] && [ -f "$B/db.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }
    cd "$HOME/$API" && unzip -o -q "$U/api-sec5.zip" && sha256sum -c --quiet "$U/api-sec5.sha256"
    php artisan optimize:clear >/dev/null && echo API-OK
    cp "$U/fmt-money-approvals.js" "$HOME/$SITE/fmt-money-approvals.js"
    sed -i -E "s#fmt-money-approvals\.js\?v=[0-9a-f]+#fmt-money-approvals.js?v=$NEWV#" "$HOME/$SITE/index.html" "$HOME/$SITE/seo/shell.html"
    php artisan security:require-two-factor --list
    echo SITE-OK;;
  require2fa)
    cd "$HOME/$API" && php artisan security:require-two-factor && echo REQUIRE2FA-OK;;
  backups)
    cd "$HOME/$API"
    PHPBIN=$(command -v php)
    if crontab -l 2>/dev/null | grep -F "$HOME/$API" | grep -qE 'backup:run|schedule:run'; then
      echo "a backup or scheduler cron job for $API already exists:"; crontab -l | grep -F "$HOME/$API"
    else
      (crontab -l 2>/dev/null; echo "30 1 * * * cd $HOME/$API && $PHPBIN artisan backup:run --no-files >> $HOME/$API/storage/logs/backup-cron.log 2>&1") | crontab -
      echo "added: nightly database backup at 01:30 server time"
    fi
    "$PHPBIN" artisan backup:run --no-files
    ls -lt storage/app/backups | head -4
    f=$(ls -t storage/app/backups/database_*.sql.gz | head -1)
    t=$(gunzip -c "$f" | grep -c '^CREATE TABLE' || true)
    gunzip -c "$f" | tail -1 | grep -qE 'FOREIGN_KEY_CHECKS=1|Dump completed' && [ "$t" -gt 20 ] && echo "backup complete: $t tables in $(basename "$f")" || { echo "backup file looks incomplete"; exit 1; }
    echo BACKUPS-OK;;
  verify)
    h=$(curl -s "https://$APIHOST/api/health")
    l=$(curl -s "https://$SITE/fmt-money-approvals.js" | grep -c 'two_factor_setup_required' || true)
    p=$(curl -s "https://$SITE/" | grep -c "fmt-money-approvals.js?v=$NEWV" || true)
    c=$(cd "$HOME/$API" && php artisan list security 2>/dev/null | grep -c 'two-factor' || true)
    echo "page-script=$l (want 1+) linked=$p (want 1) commands=$c (want 2)"
    echo "health: $h"
    (cd "$HOME/$API" && php artisan security:require-two-factor --list)
    [ "$l" -ge 1 ] && [ "$p" -ge 1 ] && [ "$c" -ge 2 ] && echo VERIFY-OK;;
  *) echo "usage: $0 demo|live check|backup|apply|require2fa|backups|verify"; exit 1;;
esac
