#!/bin/bash
# FyndMyTrip search forms (Dec 25 2026, PR 85):
#  - API: hotel search/hold take room_occupancy (rooms, adults, children, child ages); cab search/hold
#    take the trip (one way, round trip, multi-stop, airport, pickup/return times; prices in
#    config/cab.php); cruise month search takes adults/children/infants; /packages takes nights and
#    hotel_category. All optional: the app versions already installed keep working. No migration.
#  - Site: one new bundle + one stylesheet (tools/search-forms). index.html and seo/shell.html are
#    edited in place (bundle name + stylesheet link), so script tags other releases added stay.
#  - App preview (demo only): the new app at https://demo.fyndmytrip.com/app-preview/.
#   bash deploy-sf.sh demo|live check|backup|api|site|preview|verify
# Upload into ~/deploy-uploads/sf/: this script, SHA256SUMS-sf, api-sf.zip, api-base-sf.sha256,
#   api-sf.sha256, api-new-sf.txt, site-<env>-sf.zip (+ app-preview4.zip for demo).
# Rollback: cd ~ && tar xzf deploy-backups/sf-<env>/api.tgz; remove the files in api-new-sf.txt;
#   cp deploy-backups/sf-<env>/index.html <site>/; cp deploy-backups/sf-<env>/shell.html <site>/seo/shell.html;
#   (preview) rm -rf <site>/app-preview && tar xzf deploy-backups/sf-demo/app-preview.tgz -C <site>
set -euo pipefail
U=$HOME/deploy-uploads/sf
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=php
OLDJS=index-838f4298.js
case "${1:-}" in
  demo) SITE=$HOME/demo.fyndmytrip.com; API=$HOME/api-demo.fyndmytrip.in; APIHOST=api-demo.fyndmytrip.com; HOST=demo.fyndmytrip.com; SZ=site-demo-sf.zip;;
  live) SITE=$HOME/fyndmytrip.com;      API=$HOME/api.fyndmytrip.com;     APIHOST=api.fyndmytrip.com;      HOST=fyndmytrip.com;      SZ=site-live-sf.zip;;
  *) echo "usage: $0 demo|live check|backup|api|site|preview|verify"; exit 1;;
esac
B=$HOME/deploy-backups/sf-$1
NEWJS=$(cd "$U" && unzip -Z1 "$SZ" | grep -E '^assets/index-[0-9a-f]+\.js$' | head -1 | sed 's#assets/##')
CSS=$(cd "$U" && unzip -Z1 "$SZ" | grep -E '^assets/fmt-search-forms-[0-9a-f]+\.css$' | head -1 | sed 's#assets/##')
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet --ignore-missing SHA256SUMS-sf && [ -f "$SZ" ] && echo "upload: OK"
    # API files must be the versions this release was made from, or already this release.
    while read -r h f; do have=$(sha256sum "$API/$f" | cut -c1-64); new=$(grep "  $f\$" "$U/api-sf.sha256" | cut -c1-64)
      [ "$have" = "$h" ] && echo "$f: base (OK)" || { [ "$have" = "$new" ] && echo "$f: already this release (OK)" || { echo "$f differs from the release base: stop and compare"; exit 1; }; }
    done < "$U/api-base-sf.sha256"
    for f in $(cat "$U/api-new-sf.txt"); do [ -e "$API/$f" ] && { grep -q "$(sha256sum "$API/$f" | cut -c1-64)  $f" "$U/api-sf.sha256" && echo "$f: already this release (OK)" || { echo "$f already on the server and different: stop"; exit 1; }; } || true; done
    # The site must still run the bundle this release was built on (or already this release).
    for p in "$SITE/index.html" "$SITE/seo/shell.html"; do grep -qE "/assets/($OLDJS|$NEWJS)" "$p" || { echo "$p runs another bundle: stop and compare"; grep -o '/assets/index-[0-9a-f]*\.js' "$p"; exit 1; }; done
    [ -f "$SITE/assets/$OLDJS" ] && [ "$(sha256sum "$SITE/assets/$OLDJS" | cut -c1-64)" = 977d01001ab53f286d64fae55209e745f20b63fda2168441fe69b266f81b02e4 ] && echo "site bundle: base (OK)" || grep -q "$NEWJS" "$SITE/index.html" || { echo "site bundle differs from the base: stop"; exit 1; }
    grep -o 'src="[^"]*"' "$SITE/index.html" | sed 's/^/kept script: /'
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$HOME"
    [ -f "$B/index.html" ] || { cp "$SITE/index.html" "$B/index.html"; cp "$SITE/seo/shell.html" "$B/shell.html"; }
    [ -f "$B/api.tgz" ] || (cd "$API" && tar czf "$B/api.tgz" $(cut -c67- "$U/api-base-sf.sha256"))
    [ "$1" = demo ] && [ -d "$SITE/app-preview" ] && [ ! -f "$B/app-preview.tgz" ] && tar czf "$B/app-preview.tgz" -C "$SITE" app-preview || true
    ls -la "$B"; echo BACKUP-OK;;
  api)
    [ -f "$B/api.tgz" ] || { echo "RUN backup FIRST"; exit 1; }
    cd "$API" && unzip -o -q "$U/api-sf.zip" && sha256sum -c --quiet "$U/api-sf.sha256"
    for f in $(cut -c67- "$U/api-sf.sha256"); do "$PHP" -l "$f" | grep -q 'No syntax errors' || { echo "PHP ERROR in $f: restoring"; tar xzf "$B/api.tgz"; exit 1; }; done
    "$PHP" artisan config:clear >/dev/null 2>&1 || true; "$PHP" artisan route:clear >/dev/null 2>&1 || true
    echo API-OK;;
  site)
    [ -f "$B/index.html" ] || { echo "RUN backup FIRST"; exit 1; }
    cd "$SITE" && unzip -o -q "$U/$SZ" "assets/*"
    for p in "$SITE/index.html" "$SITE/seo/shell.html"; do
      sed -i "s#/assets/$OLDJS#/assets/$NEWJS#" "$p"
      grep -q "$CSS" "$p" || sed -i "0,/<\/head>/s##    <link rel=\"stylesheet\" href=\"/assets/$CSS\">\n  </head>#" "$p"
      [ "$(grep -c "/assets/$NEWJS" "$p")" = 1 ] && [ "$(grep -c "$CSS" "$p")" = 1 ] || { echo "$p not updated once: restoring"; cp "$B/index.html" "$SITE/index.html"; cp "$B/shell.html" "$SITE/seo/shell.html"; exit 1; }
    done
    echo SITE-OK;;
  preview)
    [ "$1" = demo ] || { echo "the app preview is for demo only"; exit 1; }
    rm -rf "$SITE/app-preview.new" && mkdir "$SITE/app-preview.new" && unzip -q "$U/app-preview4.zip" -d "$SITE/app-preview.new"
    [ -f "$SITE/app-preview/.htaccess" ] && cp "$SITE/app-preview/.htaccess" "$SITE/app-preview.new/.htaccess" || true
    rm -rf "$SITE/app-preview.old"; [ -d "$SITE/app-preview" ] && mv "$SITE/app-preview" "$SITE/app-preview.old"; mv "$SITE/app-preview.new" "$SITE/app-preview"; rm -rf "$SITE/app-preview.old"
    echo PREVIEW-OK;;
  verify)
    curl -s "https://$HOST/" | grep -c "$NEWJS" | sed 's/^/home page runs the new bundle: /'
    curl -s "https://$HOST/assets/$CSS" | grep -c 'fsf-pick' | sed 's/^/stylesheet served: /'
    curl -s "https://$APIHOST/api/health" | head -c 160; echo
    (cd "$API" && "$PHP" -r 'require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); echo "cab round trip factor: ", App\Support\Search\CabTrip::factor(["trip_type"=>"round_trip","return_date"=>date("Y-m-d"),"stops"=>[]], date("Y-m-d")), "\n";')
    echo VERIFY-DONE;;
  *) echo "usage: $0 demo|live check|backup|api|site|preview|verify"; exit 1;;
esac
