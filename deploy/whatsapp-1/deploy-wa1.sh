#!/bin/bash
# FyndMyTrip WhatsApp CRM, release 1 (Dec 25 2026): Meta WhatsApp Cloud API,
# signed webhook, auto-reply menu, booking stage messages, agents' inbox
# (public/wa, served at wa.fyndmytrip.com once that subdomain points to the
# API's public folder). On top of security pass 2 (PR 83) and the travel assistant (PR 84).
# Nothing is sent to customers on WhatsApp until a "Meta WhatsApp Cloud API"
# number is saved in Notification gateways and Meta has approved the templates.
#   bash deploy-wa1.sh demo|live check|backup|apply|verify
# Upload this folder to ~/deploy-uploads/wa1/.
# Rollback: cd ~ && tar xzf deploy-backups/wa1-<env>/api.tgz ; remove the files in api-new-wa1.txt ;
#   cp deploy-backups/wa1-<env>/htaccess <api>/public/.htaccess ;
#   cd <api> && php artisan migrate:rollback --step=1 --force (drops the 3 WhatsApp tables) && php artisan optimize:clear
set -euo pipefail
U=$HOME/deploy-uploads/wa1
case "${1:-}" in
  demo) API=api-demo.fyndmytrip.in; APIHOST=api-demo.fyndmytrip.com;;
  live) API=api.fyndmytrip.com;     APIHOST=api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
B=$HOME/deploy-backups/wa1-$1
R="$HOME/$API"
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-wa1 && echo "upload: OK"
    while read -r h f; do
      now="$(sha256sum "$R/$f" | cut -d' ' -f1)"
      if [ "$now" = "$h" ]; then echo "$f: OK"; elif grep -q "$now" "$U/api-wa1.sha256"; then echo "$f: already this version (OK)"; else echo "$f DIFFERS FROM THE EXPECTED VERSION: stop and check"; exit 1; fi
    done < "$U/api-base-wa1.sha256"
    for f in $(cat "$U/api-new-wa1.txt"); do
      if [ -e "$R/$f" ]; then grep -q "$(sha256sum "$R/$f" | cut -d' ' -f1)" "$U/api-wa1.sha256" && echo "$f: already this version (OK)" || { echo "$f already on server and different: stop and check"; exit 1; }; fi
    done
    (cd "$R" && php artisan migrate:status 2>/dev/null | grep -c Pending || true) | sed 's/^/pending migrations before this release: /'
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$HOME"
    tar czf "$B/api.tgz" $(awk -v a="$API" '{print a"/"$2}' "$U/api-base-wa1.sha256")
    cp "$R/public/.htaccess" "$B/htaccess"
    CNF="$(mktemp)"; trap 'rm -f "$CNF"' EXIT
    DB="$(cd "$R" && php "$U/write_mycnf.php" "$CNF")"
    mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"
    gunzip -c "$B/db.sql.gz" | tail -1 | grep -q 'Dump completed' || { echo "database backup incomplete"; exit 1; }
    ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/db.sql.gz" ] && [ -f "$B/htaccess" ] || { echo "RUN backup FIRST"; exit 1; }
    cd "$R" && unzip -o -q "$U/api-wa1.zip" && sha256sum -c --quiet "$U/api-wa1.sha256" && echo FILES-OK
    # Add only the wa.* rule to the server's own .htaccess (it has cPanel's PHP lines).
    if ! grep -q 'wa/index.html' public/.htaccess; then
      python3 - public/.htaccess <<'PY'
import sys
p = sys.argv[1]; s = open(p).read()
anchor = "RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\n"
rule = "\n    # WhatsApp inbox: on wa.* hosts the home page is the inbox; /api/... stays the API.\n    RewriteCond %{HTTP_HOST} ^wa\\. [NC]\n    RewriteRule ^$ wa/index.html [L]\n"
assert anchor in s, "anchor line not found in .htaccess"
open(p, "w").write(s.replace(anchor, anchor + rule, 1))
PY
    fi
    grep -q 'wa/index.html' public/.htaccess && echo HTACCESS-OK
    php artisan migrate --force
    php artisan db:seed --class=RolePermissionSeeder --force
    php artisan optimize:clear >/dev/null
    php artisan whatsapp:templates check | tail -3
    echo APPLY-OK;;
  verify)
    v=$(curl -s -o /dev/null -w '%{http_code}' "https://$APIHOST/api/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=not-the-token-000000&hub.challenge=1")
    p=$(curl -s -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' -H 'X-Hub-Signature-256: sha256=forged' --data '{"object":"whatsapp_business_account","entry":[]}' "https://$APIHOST/api/whatsapp/webhook")
    a=$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "https://$APIHOST/api/whatsapp/conversations")
    i=$(curl -s "https://$APIHOST/wa/" | grep -c 'WhatsApp inbox' || true)
    t=$(cd "$R" && php artisan whatsapp:templates check | grep -c '✓' || true)
    echo "verify-token-wrong=$v (want 403) webhook-empty=$p (want 200) inbox-api-signed-out=$a (want 401) inbox-page=$i (want 1+) templates-ok=$t (want 25)"
    echo "health: $(curl -s "https://$APIHOST/api/health")"
    [ "$v" = 403 ] && [ "$p" = 200 ] && [ "$a" = 401 ] && [ "$i" -ge 1 ] && [ "$t" -ge 25 ] && echo VERIFY-OK;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
