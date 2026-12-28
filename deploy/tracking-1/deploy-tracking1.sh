#!/bin/bash
# FyndMyTrip analytics and ads tags (Dec 26 2026). No database migration.
#  Website
#   - fmt-tracking.js: loads Google Analytics 4, Tag Manager, Google Ads and the Meta Pixel for the IDs
#     saved in Admin settings -> Analytics & ads, after the visitor accepts the cookie banner (when
#     "Ask visitors first" is on, the default). Reports page views, searches, holiday views, checkout,
#     enquiries and paid bookings. Staff and partner admins are not tracked. Nothing loads until IDs
#     are saved.
#   - Admin settings -> Analytics & ads: website picker for super admin and staff, Google Ads enquiry
#     label, the consent switch, and which tags are live (the bundle already on the server is patched
#     by site/patch_tracking.py, then renamed by site/name_bundle.py).
#   - store/js/extras.js (the /store pages) follows the same cookie choice.
#  API
#   - MarketingTagsController.php: ask_consent and google_ads_lead_label, and what is live.
# Every other layer on the server stays.
#   bash deploy-tracking1.sh demo|live check|backup|apply|verify
# Upload tracking1.tgz to ~/deploy-uploads/ and extract it into ~/deploy-uploads/tracking1/.
# Rollback: cd ~/<site folder> && tar xzf ~/deploy-backups/tracking1-<env>/site.tgz && rm -f fmt-tracking.js
#           cd <api folder> && tar xzf ~/deploy-backups/tracking1-<env>/api.tgz && php artisan optimize:clear
#           (store-extras.js in the backup goes back to store/js/extras.js)
set -euo pipefail
U=$HOME/deploy-uploads/tracking1
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=$HOME/api-demo.fyndmytrip.in;;
  live) SITE=fyndmytrip.com;      API=$HOME/api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$HOME/$SITE
B=$HOME/deploy-backups/tracking1-$1
API_FILE=app/Http/Controllers/Api/MarketingTagsController.php
STORE=$S/store/js/extras.js
sha() { sha256sum "$1" | cut -d' ' -f1; }
base() { grep "  $1\$" "$U/base-tracking1.sha256" | cut -d' ' -f1; }
main_bundle() { grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1; }
temp_copy() {  # a copy of the pages and main bundle, for checks
  local T; T=$(mktemp -d); mkdir -p "$T/assets" "$T/seo"
  cp "$S/index.html" "$T/"; cp "$S/seo/shell.html" "$T/seo/"; cp "$S/assets/$(main_bundle)" "$T/assets/"
  echo "$T"
}

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-tracking1 && echo "upload: OK"
    now=$(sha "$API/$API_FILE")
    if [ "$now" = "$(base "api:$API_FILE")" ]; then echo "api MarketingTagsController.php: OK"
    elif [ "$now" = "$(sha "$U/api/$API_FILE")" ]; then echo "api MarketingTagsController.php: already this version"
    else echo "api MarketingTagsController.php DIFFERS FROM THE EXPECTED VERSION: stop and check"; exit 1; fi
    if [ -f "$STORE" ]; then
      now=$(sha "$STORE")
      if [ "$now" = "$(base store:extras.js)" ]; then echo "store extras.js: OK"; elif [ "$now" = "$(sha "$U/store/extras.js")" ]; then echo "store extras.js: already this version"; else echo "store extras.js: other version, left as it is"; fi
    fi
    T=$(temp_copy)
    python3 "$U/site/patch_tracking.py" "$T" check || { rm -rf "$T"; exit 1; }
    rm -rf "$T"
    echo "site bundle now: $(main_bundle)"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" index.html seo/shell.html assets; gzip -t "$B/site.tgz"; }
    [ -f "$B/api.tgz" ] || { tar czf "$B/api.tgz" -C "$API" "$API_FILE"; gzip -t "$B/api.tgz"; }
    [ -f "$STORE" ] && { [ -f "$B/store-extras.js" ] || cp -p "$STORE" "$B/store-extras.js"; }
    ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] && [ -f "$B/api.tgz" ] || { echo "RUN backup FIRST"; exit 1; }
    "$PHP" -l "$U/api/$API_FILE" >/dev/null
    cp "$U/api/$API_FILE" "$API/$API_FILE"
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null && echo "api: updated, caches cleared")
    if [ -f "$STORE" ] && [ "$(sha "$STORE")" = "$(base store:extras.js)" ]; then cp "$U/store/extras.js" "$STORE"; echo "store extras.js: updated"; fi
    python3 "$U/site/patch_tracking.py" "$S"
    python3 "$U/site/name_bundle.py" "$S"
    MAIN=$(main_bundle)
    for f in "$S/assets/$MAIN" "$S/fmt-tracking.js"; do
      if command -v node >/dev/null && ! node --check "$f" 2>/dev/null; then
        echo "$(basename "$f") DOES NOT PARSE: restoring site.tgz"; (cd "$S" && tar xzf "$B/site.tgz" && rm -f fmt-tracking.js); exit 1
      fi
    done
    echo "site bundle: $MAIN"
    echo APPLY-OK;;
  verify)
    ok=1; MAIN=$(main_bundle)
    [ "$(sha "$API/$API_FILE")" = "$(sha "$U/api/$API_FILE")" ] && echo "api MarketingTagsController.php: new version" || { echo "api: NOT the new version"; ok=0; }
    [ -f "$S/fmt-tracking.js" ] && cmp -s "$S/fmt-tracking.js" "$U/site/fmt-tracking.src.js" && echo "fmt-tracking.js: in place" || { echo "fmt-tracking.js: MISSING"; ok=0; }
    for h in index.html seo/shell.html; do grep -q 'fmt-tracking.js?v=' "$S/$h" && grep -q "$MAIN" "$S/$h" && echo "$h: script tag and bundle OK" || { echo "$h: NOT updated"; ok=0; }; done
    grep -q 'fmt-tag-sites' "$S/assets/$MAIN" && echo "Analytics & ads screen: new version in $MAIN" || { echo "Analytics & ads screen: OLD"; ok=0; }
    (cd "$API" && "$PHP" artisan route:list --path=marketing-tags 2>/dev/null | grep -c marketing-tags | xargs -I{} echo "api routes for marketing-tags: {}")
    for tag in fmt-assistant fmt-guard fmt-money-approvals fmt-manage-booking; do grep -q "$tag" "$S/index.html" && echo "index.html keeps $tag"; done
    grep -q 'fyndmytrip legal pages layer' "$S/assets/$MAIN" && echo "legal pages layer: kept"
    grep -q 'fyndmytrip booking list layer' "$S/assets/$MAIN" && echo "booking list layer: kept"
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
