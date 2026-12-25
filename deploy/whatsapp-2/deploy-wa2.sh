#!/bin/bash
# FyndMyTrip WhatsApp CRM, release 2 (Dec 25 2026): connect numbers with Meta's
# Embedded Signup (a number can stay on the WhatsApp Business app and its last
# 6 months of chats are copied), phone replies in the CRM, traveller/agent
# history, teams, broadcasts, ticket PDF in the chat. On top of release 1.
# Nothing new reaches customers until a number is connected and Meta approves
# the templates; broadcasts only start when a manager confirms one.
#   bash deploy-wa2.sh demo|live check|backup|apply|verify
# Upload this folder to ~/deploy-uploads/wa2/.
# Rollback: cd ~ && tar xzf deploy-backups/wa2-<env>/api.tgz ; remove the files in api-new-wa2.txt ;
#   cd <api> && php artisan migrate:rollback --step=1 --force (drops the release-2 tables and columns) && php artisan optimize:clear
set -euo pipefail
U=$HOME/deploy-uploads/wa2
case "${1:-}" in
  demo) API=api-demo.fyndmytrip.in; APIHOST=api-demo.fyndmytrip.com;;
  live) API=api.fyndmytrip.com;     APIHOST=api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
B=$HOME/deploy-backups/wa2-$1
R="$HOME/$API"
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-wa2 && echo "upload: OK"
    while read -r h f; do
      now="$(sha256sum "$R/$f" | cut -d' ' -f1)"
      if [ "$now" = "$h" ]; then echo "$f: OK"; elif grep -q "$now" "$U/api-wa2.sha256"; then echo "$f: already this version (OK)"; else echo "$f DIFFERS FROM THE EXPECTED VERSION: stop and check"; exit 1; fi
    done < "$U/api-base-wa2.sha256"
    for f in $(cat "$U/api-new-wa2.txt"); do
      if [ -e "$R/$f" ]; then grep -q "$(sha256sum "$R/$f" | cut -d' ' -f1)" "$U/api-wa2.sha256" && echo "$f: already this version (OK)" || { echo "$f already on server and different: stop and check"; exit 1; }; fi
    done
    (cd "$R" && php artisan migrate:status 2>/dev/null | grep -c Pending || true) | sed 's/^/pending migrations before this release: /'
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$HOME"
    tar czf "$B/api.tgz" $(awk -v a="$API" '{print a"/"$2}' "$U/api-base-wa2.sha256")
    CNF="$(mktemp)"; trap 'rm -f "$CNF"' EXIT
    DB="$(cd "$R" && php "$U/write_mycnf.php" "$CNF")"
    mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"
    gunzip -c "$B/db.sql.gz" | tail -1 | grep -q 'Dump completed' || { echo "database backup incomplete"; exit 1; }
    ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/db.sql.gz" ] && [ -f "$B/api.tgz" ] || { echo "RUN backup FIRST"; exit 1; }
    cd "$R" && unzip -o -q "$U/api-wa2.zip" && sha256sum -c --quiet "$U/api-wa2.sha256" && echo FILES-OK
    php artisan migrate --force
    php artisan optimize:clear >/dev/null
    php artisan whatsapp:templates check | tail -3
    echo APPLY-OK;;
  verify)
    v=$(curl -s -o /dev/null -w '%{http_code}' "https://$APIHOST/api/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=not-the-token-000000&hub.challenge=1")
    p=$(curl -s -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' -H 'X-Hub-Signature-256: sha256=forged' --data '{"object":"whatsapp_business_account","entry":[{"id":"1","changes":[{"field":"account_update","value":{"event":"ACCOUNT_OFFBOARDED","waba_info":{"waba_id":"1"}}}]}]}' "https://$APIHOST/api/whatsapp/webhook")
    c=$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "https://$APIHOST/api/whatsapp/connect")
    i=$(curl -s "https://$APIHOST/wa/" | grep -c 'wa-crm.js' || true)
    j=$(curl -s -o /dev/null -w '%{http_code}' "https://$APIHOST/wa/wa-crm.js")
    t=$(cd "$R" && php artisan whatsapp:templates check | grep -c '✓' || true)
    s=$(cd "$R" && php artisan schedule:list 2>/dev/null | grep -c 'whatsapp:broadcasts' || true)
    echo "verify-token-wrong=$v (want 403) forged-account-update=$p (want 403) connect-signed-out=$c (want 401) inbox-page-new=$i (want 1+) wa-crm-js=$j (want 200) templates-ok=$t (want 25) broadcast-schedule=$s (want 1)"
    echo "health: $(curl -s "https://$APIHOST/api/health")"
    [ "$v" = 403 ] && [ "$p" = 403 ] && [ "$c" = 401 ] && [ "$i" -ge 1 ] && [ "$j" = 200 ] && [ "$t" -ge 25 ] && [ "$s" -ge 1 ] && echo VERIFY-OK;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
