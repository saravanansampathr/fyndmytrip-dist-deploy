#!/bin/bash
# FyndMyTrip supplier-names-1 (Jan 1 2027): the public never learns which suppliers we use.
#  API: HideSupplierCodes covers the partner API, agent accounts' admins and margin viewers
#    outside the master account; codes and names under supplier, supplier_name and
#    *_supplier_code are swapped, and brand words in any text read "our supplier"
#    (config security.supplier_brand_words). Two files replaced whole (only if the server
#    has the version this replaces, BASE-SHA256), one anchored edit in config/security.php.
#  Site: site/patch_supplier_names.py swaps supplier names in staff hints in the public
#    bundle and portal files, then name_bundle.py renames the bundle. Run "site" again after
#    any later release that patches the site. No database change.
#   bash deploy-supnames.sh demo|live check|backup|api|site|verify
# Upload supnames.tgz to ~/deploy-uploads/, then: mkdir -p supnames && tar xzf supnames.tgz -C supnames
# Rollback: cd <top>/api && tar xzf ~/deploy-backups/supnames-<env>/api.tgz && php artisan optimize:clear
#           cd <top>/site && tar xzf ~/deploy-backups/supnames-<env>/site.tgz
set -euo pipefail
U=$HOME/deploy-uploads/supnames
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com; HOST=demo.fyndmytrip.com; APIHOST=api-demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com; HOST=fyndmytrip.com; APIHOST=api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|api|site|verify"; exit 1;;
esac
S=$TOP/site; API=$TOP/api; B=$HOME/deploy-backups/supnames-$1
WHOLE="app/Http/Middleware/HideSupplierCodes.php app/Support/Security/SupplierAlias.php"
EDITS=edits-supnames.json
sha() { sha256sum "$1" | cut -d' ' -f1; }
base_sha() { awk -v f="$1" '$2==f{print $1}' "$U/BASE-SHA256"; }
main_bundle() { grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1; }
whole_state() { local f=$1; if [ "$(sha "$API/$f")" = "$(sha "$U/api/$f")" ]; then echo new; elif [ "$(sha "$API/$f")" = "$(base_sha "$f")" ]; then echo base; else echo other; fi; }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-supnames && echo "upload: OK"
    for f in $WHOLE; do s=$(whole_state "$f"); echo "api $f: $s"; [ "$s" != other ] || { echo "stop and check"; exit 1; }; done
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | tail -2 || { echo "api edits: stop and check"; exit 1; }
    python3 "$U/site/patch_supplier_names.py" "$S" --check || true
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"
    [ -f "$B/api.tgz" ] || { tar czf "$B/api.tgz" -C "$API" $WHOLE config/security.php; gzip -t "$B/api.tgz"; }
    [ -f "$B/site.tgz" ] || { (cd "$S" && tar czf "$B/site.tgz" index.html seo/shell.html fmt-*.js assets/*.js); gzip -t "$B/site.tgz"; }
    chmod 600 "$B"/*; ls -la "$B"; echo BACKUP-OK;;
  api)
    [ -f "$B/api.tgz" ] || { echo "RUN backup FIRST"; exit 1; }
    for f in $WHOLE; do [ "$(whole_state "$f")" = other ] && { echo "$f changed on the server since check: stop"; exit 1; }; cp "$U/api/$f" "$API/$f"; done
    "$PHP" "$U/apply_edits.php" "$API" apply "$EDITS" | tail -1
    for f in $WHOLE config/security.php; do "$PHP" -l "$API/$f" >/dev/null || { echo "PHP ERROR in $f: restoring"; tar xzf "$B/api.tgz" -C "$API"; exit 1; }; done
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null) && echo "api caches cleared"
    echo API-OK;;
  site)
    [ -f "$B/site.tgz" ] || { echo "RUN backup FIRST"; exit 1; }
    before=$(main_bundle)
    python3 "$U/site/patch_supplier_names.py" "$S" || { echo "names left: restoring site.tgz"; (cd "$S" && tar xzf "$B/site.tgz"); exit 1; }
    python3 "$U/site/name_bundle.py" "$S"
    for f in fmt-booking-accounts.js fmt-data-transfer.js fmt-gaps.js; do
      [ -f "$S/$f" ] || continue; v=$(sha "$S/$f" | cut -c1-8)
      for p in index.html seo/shell.html; do [ -f "$S/$p" ] && sed -i -E "s#$f\?v=[0-9a-zA-Z]+#$f?v=$v#g" "$S/$p"; done
    done
    cp "$S/assets/$(main_bundle)" /tmp/supnames-check.mjs
    if command -v node >/dev/null; then node --check /tmp/supnames-check.mjs || { echo "BUNDLE SYNTAX ERROR: restoring site.tgz"; (cd "$S" && tar xzf "$B/site.tgz"); exit 1; }; fi
    rm -f /tmp/supnames-check.mjs
    echo "site bundle: $before -> $(main_bundle)"; echo SITE-OK;;
  verify)
    ok=1
    for f in $WHOLE; do [ "$(whole_state "$f")" = new ] && echo "api $f: new version" || { echo "api $f: not the new version"; ok=0; }; done
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -q "already done" && echo "api config: brand words in place" || { echo "api config: missing"; ok=0; }
    r=$(cd "$API" && "$PHP" artisan tinker --execute='echo count((array) config("security.supplier_brand_words"))." ".App\Http\Middleware\HideSupplierCodes::scrubText("Sent to TripJack");' 2>&1 | tail -1)
    echo "api: $r"; case "$r" in *"Sent to our supplier") ;; *) ok=0;; esac
    python3 "$U/site/patch_supplier_names.py" "$S" --check | tail -1 || ok=0
    for f in fmt-booking-accounts.js fmt-data-transfer.js fmt-gaps.js; do
      [ -f "$S/$f" ] || continue
      c=$(curl -s "https://$HOST/$f" | grep -c -i -E 'tripjack|akbar' || true); c=${c:-0}; echo "$f as served: $c supplier name(s)"; [ "$c" = 0 ] || ok=0
    done
    c=$(curl -s "https://$HOST/assets/$(main_bundle)" | grep -c -i -E 'tripjack|akbar|tripsafe' || true); echo "bundle as served: $c line(s) with a supplier name"; [ "$c" = 0 ] || ok=0
    q=$(curl -s -X POST -H 'Content-Type: application/json' -H 'Accept: application/json' -d "{\"origin\":\"DEL\",\"destination\":\"BOM\",\"departure_date\":\"$(date -d '+20 days' +%F)\"}" "https://$APIHOST/api/flights/search" || true)
    n=$(printf '%s' "$q" | grep -o -i -E 'tripjack|akbar|"TBO"|tripsafe' | wc -l || true); echo "flight search as a guest: $n supplier name(s), $(printf '%s' "$q" | grep -o '"supplier_code":"[^"]*"' | sort -u | head -5 | tr '\n' ' ')"
    [ "$n" = 0 ] || ok=0
    for u in "https://$HOST/" "https://$HOST/assets/$(main_bundle)"; do c=$(curl -s -o /dev/null -w '%{http_code}' "$u"); echo "$c $u"; [ "$c" = 200 ] || ok=0; done
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|api|site|verify"; exit 1;;
esac
