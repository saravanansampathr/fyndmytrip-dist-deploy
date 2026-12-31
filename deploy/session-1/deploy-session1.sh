#!/bin/bash
# FyndMyTrip session 1 (Dec 30 2026). API only, no database migration, no website change.
#  - Agents (agent, sub-agent, partner owner) in the phone app stay signed in 30 days,
#    renewed daily while they use it (Security > app_partner_session_days). On the website
#    they keep the staff hours. Staff (ours and agency staff) and admins are signed out
#    after 12 hours everywhere, app and website (Security > staff_session_hours).
#  - Customers stay signed in 30 days from their last use of the app (Security >
#    renew_session_roles, customer by default).
#  - New: POST /api/auth/refresh (the 1.1.5 app calls it once a day). Guest checkout
#    sessions and partner API keys are never renewed.
#  (anchored edits in User.php, SettingsService, AdminSettingsController, AuthController,
#   RestrictCustomerSessions, routes/api.php)
#   bash deploy-session1.sh demo|live check|backup|apply|verify
# Upload session1.tgz to ~/deploy-uploads/, then: mkdir -p session1 && tar xzf session1.tgz -C session1
# Rollback: cd <api> && tar xzf ~/deploy-backups/session1-<env>/api.tgz && php artisan optimize:clear
set -euo pipefail
U=$HOME/deploy-uploads/session1
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
API=$TOP/api
B=$HOME/deploy-backups/session1-$1
EDITS=edits-session.json
EDIT_FILES=$(python3 -c "import json,sys;print(' '.join(sorted({e['file'] for e in json.load(open(sys.argv[1]))})))" "$U/$EDITS")
N=$(python3 -c "import json,sys;print(len(json.load(open(sys.argv[1]))))" "$U/$EDITS")

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-session1 && echo "upload: OK"
    [ -f "$API/artisan" ] || { echo "api folder not found: stop and check"; exit 1; }
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | tail -8 || { echo "api edits: stop and check"; exit 1; }
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"
    [ -f "$B/api.tgz" ] || { tar czf "$B/api.tgz" -C "$API" $EDIT_FILES; gzip -t "$B/api.tgz"; }
    if [ ! -f "$B/db.sql.gz" ]; then
      CNF=$(mktemp); DB=$(cd "$API" && "$PHP" "$TOP/tools/write_mycnf.php" "$CNF")
      mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"; rm -f "${CNF:?}"
      echo "db.sql.gz last line: $(zcat "$B/db.sql.gz" | tail -1)"
    fi
    chmod 600 "$B"/*; ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/api.tgz" ] && [ -f "$B/db.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }
    "$PHP" "$U/apply_edits.php" "$API" apply "$EDITS" | tail -1
    for f in $EDIT_FILES; do "$PHP" -l "$API/$f" >/dev/null || { echo "PHP ERROR in $f: restoring api.tgz"; tar xzf "$B/api.tgz" -C "$API"; exit 1; }; done
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null) && echo "api caches cleared"
    echo APPLY-OK;;
  verify)
    ok=1
    n=$("$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -c "already done" || true)
    [ "$n" = "$N" ] && echo "api edits: $n of $N in place" || { echo "api edits: $n of $N"; ok=0; }
    (cd "$API" && "$PHP" artisan route:list --path=auth/refresh 2>/dev/null | grep -q refresh) && echo "route auth/refresh: OK" || { echo "route missing"; ok=0; }
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
