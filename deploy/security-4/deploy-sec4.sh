#!/bin/bash
# FyndMyTrip security release 4 (Dec 23 2026): money approval ON from the start,
# a lone super admin can approve, impossible refunds refused up front. On top of security release 3. docs/security/TWO_STEP_MONEY_APPROVAL.md
# Changes: 4 API files replaced, 1 migration (switches money approval on),
# and the Money approvals page script. Staff money actions without a limit then wait for approval.
#   bash deploy-sec4.sh demo|live check|backup|apply|verify
# Upload this folder to ~/deploy-uploads/sec4/.
# Rollback:
#   cd ~ && tar xzf deploy-backups/sec4-<env>/api.tgz && cp deploy-backups/sec4-<env>/{index.html,fmt-money-approvals.js} <site>/ && cp deploy-backups/sec4-<env>/shell.html <site>/seo/shell.html
#   cd ~/<api dir> && php artisan optimize:clear   then switch money approval off on the Money approvals page if needed
set -euo pipefail
U=$HOME/deploy-uploads/sec4
NEWV=01ce0e84
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=api-demo.fyndmytrip.in; APIHOST=api-demo.fyndmytrip.com;;
  live) SITE=fyndmytrip.com;      API=api.fyndmytrip.com;     APIHOST=api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
B=$HOME/deploy-backups/sec4-$1
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-sec4 && echo "upload: OK"
    # Security release 2 must already be on this server.
    while read -r h f; do
      [ -f "$HOME/$API/$f" ] || { echo "$f: missing on server (is security-3 applied?)"; exit 1; }
      [ "$(sha256sum "$HOME/$API/$f" | cut -d' ' -f1)" = "$h" ] && echo "$f: OK" || { echo "$f DIFFERS FROM SECURITY-3: stop and check"; exit 1; }
    done < "$U/api-base-sec4.sha256"
    while read -r f; do [ ! -e "$HOME/$API/$f" ] || { echo "$f already on server: stop and check"; exit 1; }; done < "$U/api-new-sec4.txt"
    [ "$(sha256sum "$HOME/$SITE/fmt-money-approvals.js" | cut -d' ' -f1)" = "$(cat "$U/site-base-sec4.sha256")" ] && echo "page script: security-3 version (OK)" || { echo "page script not the security-3 version"; exit 1; }
    grep -q 'fmt-money-approvals.js?v=' "$HOME/$SITE/index.html" && grep -q 'fmt-money-approvals.js?v=' "$HOME/$SITE/seo/shell.html" && echo "page linked in index.html and seo/shell.html (OK)" || { echo "security-2 page not linked: run security-2 and 3 first"; exit 1; }
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$HOME"
    tar czf "$B/api.tgz" $(awk -v d="$API" '{print d"/"$2}' "$U/api-base-sec4.sha256")
    cp "$SITE/index.html" "$SITE/fmt-money-approvals.js" "$B/"; cp "$SITE/seo/shell.html" "$B/shell.html"
    CNF="$(mktemp)"; trap 'rm -f "$CNF"' EXIT
    DB="$(cd "$HOME/$API" && php "$U/write_mycnf.php" "$CNF")"
    mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"
    gzip -t "$B/api.tgz"; gunzip -c "$B/db.sql.gz" | tail -1 | grep -q 'Dump completed' || { echo "database backup incomplete"; exit 1; }
    ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/api.tgz" ] && [ -f "$B/shell.html" ] && [ -f "$B/db.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }
    cd "$HOME/$API" && unzip -o -q "$U/api-sec4.zip" && sha256sum -c --quiet "$U/api-sec4.sha256"
    php artisan migrate --force && php artisan optimize:clear >/dev/null && echo API-OK
    cp "$U/fmt-money-approvals.js" "$HOME/$SITE/fmt-money-approvals.js"
    # New version number on the script address, so browsers fetch the new page.
    sed -i -E "s#fmt-money-approvals\.js\?v=[0-9a-f]+#fmt-money-approvals.js?v=$NEWV#" "$HOME/$SITE/index.html" "$HOME/$SITE/seo/shell.html"
    echo SITE-OK;;
  verify)
    c=$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "https://$APIHOST/api/money-approvals")
    h=$(curl -s -o /dev/null -w '%{http_code}' "https://$APIHOST/api/health")
    s=$(curl -s -o /dev/null -w '%{http_code}' "https://$SITE/")
    l=$(curl -s "https://$SITE/fmt-money-approvals.js" | grep -c "Staff without a limit" || true)
    p=$(curl -s "https://$SITE/" | grep -c "fmt-money-approvals.js?v=$NEWV" || true)
    echo "approvals-signed-out=$c (want 401) health=$h site=$s new-page-script=$l (want 1+) linked=$p (want 1)"
    (cd "$HOME/$API" && php artisan migrate:status 2>/dev/null | grep turn_on_money_approval) || true
    a=$(cd "$HOME/$API" && php artisan tinker --execute='echo app(App\Domains\Settings\Services\SettingsService::class)->value("security","two_step_money_approval") ? "on" : "off";' 2>/dev/null | tail -1)
    echo "money approval: $a (want on)"
    [ "$c" = 401 ] && [ "$s" = 200 ] && [ "$l" -ge 1 ] && [ "$p" -ge 1 ] && [ "$a" = on ] && echo VERIFY-OK;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
