#!/bin/bash
# FyndMyTrip legal pages, release 1 (Dec 25 2026):
#  - API: company details for the legal pages (Admin settings → Website pages → Company details),
#    filled into every page from {{tokens}}; new starter text for terms, privacy, cancellation,
#    refund, cookie, disclaimer and grievance pages; `php artisan cms:publish-legal` to publish it.
#    Three shared files are edited in place (apply_legal1.php); two new files; config/cms_pages.php replaced.
#  - Site: the running bundle is patched in place (patch_legal_pages.php), so every other release's
#    layer stays: new Pages screen (visual editor, company details), every published page opens at
#    its own address, footer gets Cookie policy and Grievance redressal. Written under new file
#    names; index.html, seo/shell.html and seo/pages.json updated.
#   bash deploy-legal1.sh demo|live check|backup|api|publish|site|verify
#   publish: dry run first; then  bash deploy-legal1.sh <env> publish apply [slugs to replace, comma-separated]
# Upload this folder to ~/deploy-uploads/legal1/.
# Rollback: cd ~ && tar xzf deploy-backups/legal1-<env>/api.tgz ; rm the two new files listed in api-legal1.sha256 (not config) ;
#   cp deploy-backups/legal1-<env>/index.html <site>/ ; cp deploy-backups/legal1-<env>/shell.html <site>/seo/shell.html ;
#   cp deploy-backups/legal1-<env>/pages.json <site>/seo/pages.json ; pages: gunzip < deploy-backups/legal1-<env>/db.sql.gz | mysql ... ;
#   cd <api> && php artisan optimize:clear
set -euo pipefail
U=$HOME/deploy-uploads/legal1
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=php
case "${1:-}" in
  demo) SITE=$HOME/demo.fyndmytrip.com; API=$HOME/api-demo.fyndmytrip.in; APIHOST=api-demo.fyndmytrip.com; HOST=demo.fyndmytrip.com;;
  live) SITE=$HOME/fyndmytrip.com;      API=$HOME/api.fyndmytrip.com;     APIHOST=api.fyndmytrip.com;      HOST=fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|api|publish|site|verify"; exit 1;;
esac
B=$HOME/deploy-backups/legal1-$1
EDITED="routes/api.php app/Domains/Seo/Services/SeoService.php app/Http/Controllers/Api/CmsPageController.php config/cms_pages.php"
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-legal1 && echo "upload: OK"
    "$PHP" "$U/apply_legal1.php" "$API" check
    for f in $(cut -c67- "$U/api-legal1.sha256"); do [ "$f" = config/cms_pages.php ] && continue
      [ -e "$API/$f" ] && { grep -q "$(sha256sum "$API/$f" | cut -c1-64)  $f" "$U/api-legal1.sha256" && echo "$f: already this release (OK)" || { echo "$f already on the server and different: stop"; exit 1; }; } || echo "$f: new (OK)"; done
    "$PHP" "$U/patch_legal_pages.php" "$SITE" "$U/legal_pages.src.js" check
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"
    [ -f "$B/index.html" ] || { cp "$SITE/index.html" "$B/index.html"; cp "$SITE/seo/shell.html" "$B/shell.html"; cp "$SITE/seo/pages.json" "$B/pages.json"; }
    [ -f "$B/api.tgz" ] || (cd "$HOME" && tar czf "$B/api.tgz" $(for f in $EDITED; do echo "${API#$HOME/}/$f"; done))
    if [ ! -f "$B/db.sql.gz" ]; then
      CNF="$(mktemp)"; trap 'rm -f "$CNF"' EXIT
      DB="$(cd "$API" && "$PHP" "$U/write_mycnf.php" "$CNF")"
      mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" cms_pages tenants | gzip > "$B/db.sql.gz"
      gunzip -c "$B/db.sql.gz" | tail -1 | grep -q 'Dump completed' || { rm -f "$B/db.sql.gz"; echo "database backup incomplete"; exit 1; }
    fi
    ls -la "$B"; echo BACKUP-OK;;
  api)
    [ -f "$B/api.tgz" ] && [ -f "$B/db.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }
    cd "$API" && unzip -o -q "$U/api-legal1.zip" && sha256sum -c --quiet "$U/api-legal1.sha256"
    "$PHP" "$U/apply_legal1.php" "$API" apply
    for f in $EDITED $(cut -c67- "$U/api-legal1.sha256"); do "$PHP" -l "$f" > /dev/null 2>&1 || { echo "PHP ERROR in $f: restoring"; (cd "$HOME" && tar xzf "$B/api.tgz"); exit 1; }; done
    "$PHP" artisan config:clear > /dev/null 2>&1 || true; "$PHP" artisan route:clear > /dev/null 2>&1 || true
    "$PHP" artisan route:list --path=page-legal-details | grep -c page-legal-details | sed 's/^/new admin routes: /'
    echo API-OK;;
  publish)
    cd "$API"
    if [ "${3:-}" = apply ]; then "$PHP" artisan cms:publish-legal --apply ${4:+--replace="$4"}; else "$PHP" artisan cms:publish-legal; fi;;
  site)
    [ -f "$B/index.html" ] || { echo "RUN backup FIRST"; exit 1; }
    "$PHP" "$U/patch_legal_pages.php" "$SITE" "$U/legal_pages.src.js" apply;;
  verify)
    for s in terms-and-conditions privacy-policy cancellation-policy refund-policy cookie-policy disclaimer grievance-redressal; do
      printf '%-22s api %s, site %s\n' "$s" "$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' -H "X-Storefront-Host: $HOST" "https://$APIHOST/api/pages/$s")" "$(curl -s -o /dev/null -w '%{http_code}' "https://$HOST/$s")"
    done
    JS=$(grep -o '/assets/index-[0-9A-Za-z_-]*\.js' "$SITE/index.html" | head -1)
    curl -s "https://$HOST$JS" | grep -c 'fyndmytrip legal pages layer' | sed "s#^#$JS has the legal layer: #"
    echo VERIFY-DONE;;
  *) echo "usage: $0 demo|live check|backup|api|publish|site|verify"; exit 1;;
esac
