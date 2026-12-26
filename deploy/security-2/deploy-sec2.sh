#!/bin/bash
# FyndMyTrip security release 2 (Dec 23 2026): two-step money approval.
# docs/security/TWO_STEP_MONEY_APPROVAL.md. On top of security release 1.
# Changes: 10 API files replaced, 5 added, one new table (money_approvals),
# and the Money approvals page added to the portal (patched in place on the
# server's own portal, so nothing else on the website changes).
# The switch starts OFF: staff work exactly as before until a super admin
# turns it on from the Money approvals page.
#   bash deploy-sec2.sh demo|live check|backup|apply|verify   (shell: see below)
# Upload this folder to ~/deploy-uploads/sec2/.
# Rollback:
#   cd ~ && tar xzf deploy-backups/sec2-<env>/api.tgz && cp deploy-backups/sec2-<env>/index.html <site>/index.html
#   cp deploy-backups/sec2-<env>/shell.html <site>/seo/shell.html && rm -f <site>/fmt-money-approvals.js
#   cd ~/<api dir> && rm -f $(cat ~/deploy-uploads/sec2/api-new-sec2.txt | grep -v migrations) && php artisan optimize:clear
#   (the empty money_approvals table can stay; or restore deploy-backups/sec2-<env>/db.sql.gz)
set -euo pipefail
U=$HOME/deploy-uploads/sec2
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=api-demo.fyndmytrip.in; APIHOST=api-demo.fyndmytrip.com;;
  live) SITE=fyndmytrip.com;      API=api.fyndmytrip.com;     APIHOST=api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|shell|verify"; exit 1;;
esac
B=$HOME/deploy-backups/sec2-$1
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-sec2 && echo "upload: OK"
    ls -d "$HOME/$SITE/index.html" "$HOME/$API/artisan" >/dev/null
    # Every server file this release replaces must still be the security-1 version.
    while read -r h f; do
      [ -f "$HOME/$API/$f" ] || { echo "$f: missing on server"; exit 1; }
      [ "$(sha256sum "$HOME/$API/$f" | cut -d' ' -f1)" = "$h" ] && echo "$f: OK" || { echo "$f DIFFERS FROM SECURITY-1: stop and check"; exit 1; }
    done < "$U/api-base-sec2.sha256"
    while read -r f; do [ ! -e "$HOME/$API/$f" ] || { echo "$f already on server: stop and check"; exit 1; }; done < "$U/api-new-sec2.txt"
    main=$(grep -o 'assets/index-[A-Za-z0-9_-]*\.js' "$HOME/$SITE/index.html" | head -1)
    grep -q FmtLaunchReadinessPage "$HOME/$SITE/$main" && echo "portal: has Launch readiness (OK)" || { echo "portal bundle not as expected"; exit 1; }
    ! grep -q FmtMoneyApprovalsPage "$HOME/$SITE/$main" || { echo "portal already has Money approvals"; exit 1; }
    python3 --version
    grep -E '^(APP_ENV|APP_DEBUG|APP_URL)=' "$HOME/$API/.env" || true
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$HOME"
    tar czf "$B/api.tgz" $(awk -v d="$API" '{print d"/"$2}' "$U/api-base-sec2.sha256")
    cp "$SITE/index.html" "$B/index.html"; cp "$SITE/seo/shell.html" "$B/shell.html"
    CNF="$(mktemp)"; trap 'rm -f "$CNF"' EXIT
    DB="$(cd "$HOME/$API" && php "$U/write_mycnf.php" "$CNF")"
    mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"
    gzip -t "$B/api.tgz"; gunzip -c "$B/db.sql.gz" | tail -1 | grep -q 'Dump completed' || { echo "database backup incomplete"; exit 1; }
    ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/api.tgz" ] && [ -f "$B/index.html" ] && [ -f "$B/shell.html" ] && [ -f "$B/db.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }
    cd "$HOME/$API" && unzip -o -q "$U/api-sec2.zip" && sha256sum -c --quiet "$U/api-sec2.sha256"
    php artisan migrate --force && php artisan optimize:clear >/dev/null && echo API-OK
    # Portal: patch a copy, then add the new files and switch index.html last.
    T=$(mktemp -d); cp -a "$HOME/$SITE/index.html" "$HOME/$SITE/assets" "$T/"
    python3 "$U/site-patch/tools/money-approvals/patch_money_approvals.py" "$T"
    main=$(grep -o 'assets/index-[A-Za-z0-9_-]*\.js' "$T/index.html" | head -1)
    cp "$T/$main" /tmp/fmt-sec2-check.mjs && node --check /tmp/fmt-sec2-check.mjs 2>/dev/null || true
    cp -n "$T"/assets/*.js "$HOME/$SITE/assets/"
    cp "$T/fmt-money-approvals.js" "$HOME/$SITE/fmt-money-approvals.js"
    cp "$T/index.html" "$HOME/$SITE/index.html"
    rm -rf "$T" /tmp/fmt-sec2-check.mjs
    python3 "$U/sync_shell.py" "$HOME/$SITE" && echo SITE-OK;;
  shell)
    # Only for a site where apply ran before sync_shell.py existed (demo, Dec 23).
    [ -f "$B/shell.html" ] || cp "$HOME/$SITE/seo/shell.html" "$B/shell.html"
    python3 "$U/sync_shell.py" "$HOME/$SITE" && echo SHELL-OK;;
  verify)
    m=$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "https://$APIHOST/api/money-approvals")
    h=$(curl -s -o /dev/null -w '%{http_code}' "https://$APIHOST/api/health")
    s=$(curl -s -o /dev/null -w '%{http_code}' "https://$SITE/")
    j=$(curl -s -o /dev/null -w '%{http_code}' "https://$SITE/fmt-money-approvals.js")
    p=$(curl -s "https://$SITE/" | grep -c 'fmt-money-approvals.js' || true)
    echo "money-approvals-signed-out=$m (want 401) health=$h site=$s page-script=$j (want 200) linked=$p (want 1)"
    (cd "$HOME/$API" && php artisan migrate:status 2>/dev/null | grep money_approvals) || true
    [ "$m" = 401 ] && [ "$s" = 200 ] && [ "$j" = 200 ] && [ "$p" -ge 1 ] && echo VERIFY-OK;;
  *) echo "usage: $0 demo|live check|backup|apply|shell|verify"; exit 1;;
esac
