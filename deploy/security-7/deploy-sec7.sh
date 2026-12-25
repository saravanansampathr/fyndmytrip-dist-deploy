#!/bin/bash
# FyndMyTrip security release 7 (Dec 25 2026): copy and clone deterrents.
# docs/security/ANTI_COPY.md says what this does and what it can't stop. In short:
#  - API: guests, travellers and agents see stand-in supplier codes (HideSupplierCodes);
#    AI training crawlers get 403 (BlockAiCrawlers, config security.ai_crawlers); AI search may read it.
#  - Website: robots.txt tells AI training crawlers no and stops listing back-office pages (seo.php);
#    .htaccess refuses AI training crawlers, scraping tools and *.map files, sends no-AI / TDM headers;
#    /.well-known/tdmrep.json; fmt-guard.js (no picture dragging or right-click save, console notice)
#    on the portal pages and the storefront.
# Builds on release 6 (bootstrap/app.php and config/security.php must be release 6's).
# No database migration. Nothing in .env must change.
#   bash deploy-sec7.sh demo|live check|backup|apply|verify
# Upload this folder to ~/deploy-uploads/sec7/.
# Rollback: cd ~ && tar xzf deploy-backups/sec7-<env>/site.tgz && tar xzf deploy-backups/sec7-<env>/api.tgz -C <api folder>
#   then delete the files in api-new-sec7.txt from the api folder, delete <site>/fmt-guard.js and
#   <site>/.well-known/tdmrep.json, and run: php artisan config:clear && php artisan route:clear
set -euo pipefail
U=$HOME/deploy-uploads/sec7
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=$HOME/api-demo.fyndmytrip.in; APIHOST=api-demo.fyndmytrip.com;;
  live) SITE=fyndmytrip.com;      API=$HOME/api.fyndmytrip.com;     APIHOST=api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$HOME/$SITE
B=$HOME/deploy-backups/sec7-$1
SITEFILES=".htaccess index.html seo/shell.html seo.php"
[ -f "$S/store/index.html" ] && SITEFILES="$SITEFILES store/index.html"
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-sec7 && echo "upload: OK"
    while read -r h f; do
      now="$(sha256sum "$API/$f" | cut -d' ' -f1)"
      if [ "$now" = "$h" ]; then :; elif grep -q "$now" "$U/api-sec7.sha256"; then echo "$f: already this version"; elif grep -q "$now" "$U/sec7-previous.sha256"; then echo "$f: earlier copy of this release (replaced)"; else echo "API $f DIFFERS FROM RELEASE 6: stop and check"; exit 1; fi
    done < "$U/api-base-sec7.sha256"
    echo "api files: OK"
    while read -r h f; do
      now="$(sha256sum "$S/$f" | cut -d' ' -f1)"
      if [ "$now" = "$h" ]; then echo "site $f: OK"; elif [ "$now" = "$(sha256sum "$U/site/$f" | cut -d' ' -f1)" ]; then echo "site $f: already this version"; elif grep -q "$now" "$U/sec7-previous.sha256"; then echo "site $f: earlier copy of this release (replaced)"; else echo "site $f DIFFERS FROM RELEASE 6: stop and check"; exit 1; fi
    done < "$U/site-base-sec7.sha256"
    grep -q '^RewriteBase /' "$S/.htaccess" || { echo ".htaccess has no RewriteBase line: stop and check"; exit 1; }
    T2=$(mktemp -d); mkdir -p "$T2/seo" "$T2/store"; for f in $SITEFILES; do cp "$S/$f" "$T2/$f"; done; cp "$U/site/fmt-guard.js" "$T2/"
    python3 "$U/site/patch_anticopy.py" "$T2"; rm -rf "$T2"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$HOME"
    if [ ! -f "$B/site.tgz" ]; then tar czf "$B/site.tgz" $(for f in $SITEFILES; do echo "$SITE/$f"; done); gzip -t "$B/site.tgz"; fi
    if [ ! -f "$B/api.tgz" ]; then tar czf "$B/api.tgz" -C "$API" $(awk '{print $2}' "$U/api-base-sec7.sha256"); gzip -t "$B/api.tgz"; fi
    ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] && [ -f "$B/api.tgz" ] || { echo "RUN backup FIRST"; exit 1; }
    T=$(mktemp -d "$HOME/deploy-uploads/sec7-XXXX"); trap 'rm -rf "$T"' EXIT
    (cd "$T" && unzip -q "$U/api-sec7.zip" && sha256sum -c --quiet "$U/api-sec7.sha256")
    while read -r f; do "$PHP" -l "$T/$f" | grep -q 'No syntax errors' || { echo "PHP ERROR in $f: nothing changed"; exit 1; }; done < "$U/api-files.txt"
    while read -r f; do mkdir -p "$API/$(dirname "$f")"; cp "$T/$f" "$API/$f"; done < "$U/api-files.txt"
    (cd "$API" && "$PHP" artisan config:clear >/dev/null && "$PHP" artisan route:clear >/dev/null && "$PHP" artisan route:list --path=security/csp-report | grep -q csp-report) || { echo "API FAILED: restore with the rollback line"; exit 1; }
    echo API-OK
    cp "$U/site/seo.php" "$S/seo.php"; cp "$U/site/fmt-guard.js" "$S/fmt-guard.js"
    python3 "$U/site/patch_anticopy.py" "$S"
    echo SITE-OK; echo APPLY-OK;;
  verify)
    ua='Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36'
    bot='Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)'
    srch='Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; OAI-SearchBot/1.0; +https://openai.com/searchbot'
    home=$(curl -s -o /dev/null -w '%{http_code}' -A "$ua" "https://$SITE/")
    sbot=$(curl -s -o /dev/null -w '%{http_code}' -A "$bot" "https://$SITE/")
    rob=$(curl -s -A "$bot" "https://$SITE/robots.txt" | grep -c 'User-agent: GPTBot' || true)
    adm=$(curl -s -A "$ua" "https://$SITE/robots.txt" | grep -c 'Disallow: /accounting' || true)
    hdr=$(curl -sI -A "$ua" "https://$SITE/" | grep -ci 'x-robots-tag: noai' || true)
    tdm=$(curl -s -o /dev/null -w '%{http_code}' -A "$ua" "https://$SITE/.well-known/tdmrep.json")
    grd=$(curl -s -A "$ua" "https://$SITE/" | grep -c 'fmt-guard.js' || true)
    ssrch=$(curl -s -o /dev/null -w '%{http_code}' -A "$srch" "https://$SITE/")
    api=$(curl -s -o /dev/null -w '%{http_code}' -A "$ua" "https://$APIHOST/api/packages")
    abot=$(curl -s -o /dev/null -w '%{http_code}' -A "$bot" "https://$APIHOST/api/packages")
    echo "site=$home (want 200) site-ai-bot=$sbot (want 403) site-ai-search=$ssrch (want 200) robots-ai-rule=$rob (want 1) robots-admin-map=$adm (want 0) no-ai-header=$hdr (want 1+) tdmrep=$tdm (want 200) guard=$grd (want 1) api=$api (want 200) api-ai-bot=$abot (want 403)"
    [ "$home" = 200 ] && [ "$sbot" = 403 ] && [ "$ssrch" = 200 ] && [ "$rob" -ge 1 ] && [ "$adm" = 0 ] && [ "$hdr" -ge 1 ] && [ "$tdm" = 200 ] && [ "$grd" -ge 1 ] && [ "$api" = 200 ] && [ "$abot" = 403 ] && echo VERIFY-OK;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
