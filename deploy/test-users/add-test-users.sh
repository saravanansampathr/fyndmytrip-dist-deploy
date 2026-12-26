#!/bin/bash
# Adds the six missing test logins on the live API, with a database backup
# first. Upload this folder to ~/deploy-uploads/testusers/, then in cPanel
# Terminal:
#   bash ~/deploy-uploads/testusers/add-test-users.sh plan     # shows what would be added, changes nothing
#   bash ~/deploy-uploads/testusers/add-test-users.sh backup   # live database to ~/deploy-backups/testusers-live/
#   bash ~/deploy-uploads/testusers/add-test-users.sh apply    # adds them (refuses without today's backup)
#   bash ~/deploy-uploads/testusers/add-test-users.sh check    # read-only list of the 8 test logins
# Undo: restore the backup (gunzip -c db.sql.gz | mysql ...) or follow REMOVE.md.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
API="$HOME/api.fyndmytrip.com"
BK="$HOME/deploy-backups/testusers-live"
cd "$API"
grep -q '^APP_URL=.*api\.fyndmytrip\.com' .env || { echo "This is not the live API folder"; exit 1; }

case "${1:-}" in
  plan)  php "$HERE/add_test_users.php" ;;
  backup)
    mkdir -p "$BK"; CNF="$(mktemp)"; trap 'rm -f "$CNF"' EXIT
    DB="$(php "$HERE/write_mycnf.php" "$CNF")"
    mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$BK/db-$(date +%Y%m%d-%H%M).sql.gz"
    ls -la "$BK" | tail -3
    gunzip -c "$(ls -t "$BK"/db-*.sql.gz | head -1)" | tail -1 | grep -q 'Dump completed' && echo "backup OK" || { echo "backup looks incomplete"; exit 1; } ;;
  apply)
    ls "$BK"/db-$(date +%Y%m%d)-*.sql.gz >/dev/null 2>&1 || { echo "No backup from today: run backup first"; exit 1; }
    php "$HERE/add_test_users.php" --apply ;;
  check) php "$HERE/check_test_users.php" ;;
  *) echo "usage: $0 plan|backup|apply|check"; exit 1 ;;
esac
