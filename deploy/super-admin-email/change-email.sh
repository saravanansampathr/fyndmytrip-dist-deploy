#!/usr/bin/env bash
# Moves the live super admin login from admin@fyndmytrip.com to
# saravanan@afynd.com (same login, same password), with a backup first.
#   bash ~/deploy-uploads/saemail/change-email.sh plan     # shows what would change
#   bash ~/deploy-uploads/saemail/change-email.sh backup   # users table to ~/deploy-backups/saemail-live/
#   bash ~/deploy-uploads/saemail/change-email.sh apply    # makes the change (refuses without today's backup)
#   bash ~/deploy-uploads/saemail/change-email.sh check
# Undo: gunzip -c <backup> | mysql --defaults-extra-file=... <db>   (restores the users table)
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
API="$HOME/api.fyndmytrip.com"
BK="$HOME/deploy-backups/saemail-live"
CNF="$BK/.my.cnf"
mkdir -p "$BK"; chmod 700 "$BK"
cd "$API"
case "${1:-}" in
  plan|check) php "$HERE/change_super_admin_email.php" "$1" ;;
  backup)
    DB="$(php "$HERE/write_mycnf.php" "$CNF")"
    F="$BK/users-$(date +%Y%m%d-%H%M).sql.gz"
    mysqldump --defaults-extra-file="$CNF" --single-transaction --no-tablespaces "$DB" users | gzip > "$F"
    rm -f "$CNF"
    gunzip -c "$F" | tail -1 | grep -q 'Dump completed' && echo "BACKUP-OK $F" || { echo "backup looks incomplete"; exit 1; } ;;
  apply)
    ls "$BK"/users-$(date +%Y%m%d)-*.sql.gz >/dev/null 2>&1 || { echo "No backup from today: run backup first"; exit 1; }
    php "$HERE/change_super_admin_email.php" apply ;;
  *) echo "usage: $0 plan|backup|apply|check"; exit 1 ;;
esac
