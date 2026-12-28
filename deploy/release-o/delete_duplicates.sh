#!/bin/bash
# Delete the duplicate holiday packages listed by holiday_duplicates.php (Saravanan's OK, Dec 22 2026).
#   bash delete_duplicates.sh demo|live <expected GO ids, comma separated>
# 1. full database dump to ~/deploy-backups/holiday-dups-<env>/db.sql.gz
# 2. re-runs the report and stops unless the copies to delete are exactly the expected ones
# 3. deletes them (children cascade) and prints the package count before and after
# Undo: gunzip -c ~/deploy-backups/holiday-dups-<env>/db.sql.gz | mysql <database>
set -euo pipefail
U=$HOME/deploy-uploads/dec20
case "${1:-}" in demo) API=api-demo.fyndmytrip.in;; live) API=api.fyndmytrip.com;; *) echo "usage: $0 demo|live ids"; exit 1;; esac
WANT="${2:?expected ids}"; B=$HOME/deploy-backups/holiday-dups-$1; mkdir -p "$B"; cd "$HOME/$API"
val() { grep -E "^$1=" .env | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//"; }
MYSQL_PWD="$(val DB_PASSWORD)" mysqldump --single-transaction --no-tablespaces --routines -h "$(val DB_HOST)" -P "$(val DB_PORT)" -u "$(val DB_USERNAME)" "$(val DB_DATABASE)" | gzip > "$B/db.sql.gz"
gzip -t "$B/db.sql.gz"; [ "$(stat -c %s "$B/db.sql.gz")" -gt 100000 ] || { echo "DATABASE DUMP TOO SMALL"; exit 1; }; ls -la "$B"
GOT=$(php "$U/holiday_duplicates.php" | sed -n 's/^GO_IDS=//p')
[ "$GOT" = "$WANT" ] || { echo "STOP: report now says GO_IDS=$GOT, expected $WANT"; exit 1; }
echo "before: $(php -r 'require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo Illuminate\Support\Facades\DB::table("holiday_packages")->count();')"
php "$U/holiday_duplicates.php" --delete | tail -3
echo "after: $(php -r 'require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo Illuminate\Support\Facades\DB::table("holiday_packages")->count();')"
php "$U/holiday_duplicates.php" | grep -E "^TOTAL|^GO_IDS"
