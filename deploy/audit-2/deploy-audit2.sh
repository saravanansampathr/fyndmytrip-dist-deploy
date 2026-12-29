#!/bin/bash
# FyndMyTrip audit 2 (Dec 29 2026): two asks of the owner. Goes on after audit 1. No database migration.
#  1. Traveller forms ask only for the prefix (Mr, Mrs, Ms, Master, Miss): no male/female box.
#     The API fills gender from the prefix on every write, so suppliers and ladies-only bus seats
#     still get it. Dr stays accepted from old data and API users.
#  2. Every mobile number box is [flag ISO +code] then the number, India first, checked per
#     country, kept as +<code><number> (E.164). Old bare Indian numbers still read as +91.
#     Sign-in steps are left as typed; "number already on another account" matches every spelling.
#  API: new app/Http/Middleware/NormalizeTravellerInput.php, app/Support/Phone.php,
#       app/Support/Travellers/PassengerTitle.php, app/Rules/UniquePhone.php;
#       anchored edits (edits-audit2.json, 4 edits in 3 files: bootstrap/app.php, AuthController,
#       QuickSignupController).
#  Website (portal): fmt-phone.js + script tag (site/phone); fmt-profile.js (traveller edit: prefix
#       list, gender follows it); in the bundle already on the server, three layer sources are
#       swapped (site/swap_layers.py: footer country names, holiday booking, saved travellers),
#       then site/name_bundle.py renames it.
#  Storefront (site/store, if present): js/services.js edits and fmt-phone.js on every page.
#   bash deploy-audit2.sh demo|live check|backup|apply|verify
# Upload audit2.tgz to ~/deploy-uploads/, then: mkdir -p audit2 && tar xzf audit2.tgz -C audit2
# Rollback: cd <top>/site && tar xzf ~/deploy-backups/audit2-<env>/site.tgz && rm -f fmt-phone.js store/js/fmt-phone.js
#           cd <top>/api && tar xzf ~/deploy-backups/audit2-<env>/api.tgz && rm -f <the 4 new files> && php artisan optimize:clear
set -euo pipefail
U=$HOME/deploy-uploads/audit2
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$TOP/site
API=$TOP/api
B=$HOME/deploy-backups/audit2-$1
NEW_API="app/Http/Middleware/NormalizeTravellerInput.php app/Support/Phone.php app/Support/Travellers/PassengerTitle.php app/Rules/UniquePhone.php"
LAYERS="home_polish holiday_booking trip_tools"
EDITS=edits-audit2.json
N_EDITS=$(python3 -c "import json,sys;print(len(json.load(open(sys.argv[1]))))" "$U/$EDITS")
EDIT_FILES=$(python3 -c "import json,sys;print(' '.join(sorted({e['file'] for e in json.load(open(sys.argv[1]))})))" "$U/$EDITS")
STORE=""; [ -f "$S/store/js/services.js" ] && STORE="$S/store"
sha() { sha256sum "$1" | cut -d' ' -f1; }
main_bundle() { grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1; }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-audit2 && echo "upload: OK"
    [ -d "$S" ] && [ -f "$API/artisan" ] || { echo "folders $S / $API not found: stop and check"; exit 1; }
    [ -f "$API/app/Domains/Reporting/Services/ProfileHistoryService.php" ] || { echo "audit 1 is not on this server: run it first"; exit 1; }
    for f in $NEW_API; do
      if [ ! -f "$API/$f" ]; then echo "api $f: new file, OK"
      elif [ "$(sha "$API/$f")" = "$(sha "$U/api/$f")" ]; then echo "api $f: already this version"
      else echo "api $f exists with other content: stop and check"; exit 1; fi
    done
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | tail -3 || { echo "api edits: stop and check"; exit 1; }
    python3 "$U/site/swap_layers.py" "$S" check $LAYERS
    python3 "$U/site/profile/patch_profile.py" "$S" check
    python3 "$U/site/phone/patch_phone.py" "$S" check
    if [ -n "$STORE" ]; then python3 "$U/site/store/patch_store_prefix.py" "$STORE" check; python3 "$U/site/phone/patch_phone.py" "$STORE" check
    else echo "storefront: no site/store folder here, skipped"; fi
    echo "site bundle now: $(main_bundle)"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"
    EXTRA=""; for f in fmt-profile.js fmt-phone.js; do [ -f "$f" ] && EXTRA="$EXTRA $f"; done
    [ -n "$STORE" ] && EXTRA="$EXTRA store/js/services.js $(cd "$S" && ls store/*.html)"
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" index.html seo/shell.html assets $EXTRA; gzip -t "$B/site.tgz"; }
    [ -f "$B/api.tgz" ] || { tar czf "$B/api.tgz" -C "$API" $EDIT_FILES; gzip -t "$B/api.tgz"; }
    if [ ! -f "$B/db.sql.gz" ]; then
      CNF=$(mktemp); DB=$(cd "$API" && "$PHP" "$TOP/tools/write_mycnf.php" "$CNF")
      mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"; rm -f "${CNF:?}"
      echo "db.sql.gz last line: $(zcat "$B/db.sql.gz" | tail -1)"
    fi
    chmod 600 "$B"/*; ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] && [ -f "$B/api.tgz" ] && [ -f "$B/db.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }
    for f in $NEW_API; do mkdir -p "$(dirname "$API/$f")"; cp "$U/api/$f" "$API/$f"; done
    "$PHP" "$U/apply_edits.php" "$API" apply "$EDITS" | tail -2
    for f in $EDIT_FILES $NEW_API; do "$PHP" -l "$API/$f" >/dev/null || { echo "PHP ERROR in $f: restoring api.tgz"; tar xzf "$B/api.tgz" -C "$API"; (cd "$API" && rm -f $NEW_API); exit 1; }; done
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null) && echo "api caches cleared"
    python3 "$U/site/swap_layers.py" "$S" apply $LAYERS
    python3 "$U/site/name_bundle.py" "$S"
    MAIN=$(main_bundle)
    if command -v node >/dev/null && ! node --check "$S/assets/$MAIN" 2>/dev/null; then echo "NEW BUNDLE DOES NOT PARSE: restoring site.tgz"; (cd "$S" && tar xzf "$B/site.tgz"); exit 1; fi
    python3 "$U/site/profile/patch_profile.py" "$S"
    python3 "$U/site/phone/patch_phone.py" "$S"
    if [ -n "$STORE" ]; then python3 "$U/site/store/patch_store_prefix.py" "$STORE" apply; python3 "$U/site/phone/patch_phone.py" "$STORE"; fi
    echo "site bundle: $MAIN"; echo APPLY-OK;;
  verify)
    ok=1
    for f in $NEW_API; do [ -f "$API/$f" ] && echo "api $f: in place" || { echo "api $f: missing"; ok=0; }; done
    n=$("$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -c "already done" || true)
    [ "$n" = "$N_EDITS" ] && echo "api edits: $n of $N_EDITS in place" || { echo "api edits: $n of $N_EDITS in place"; ok=0; }
    grep -q 'NormalizeTravellerInput' "$API/bootstrap/app.php" && echo "api: prefix and phone step switched on" || { echo "api: prefix and phone step NOT switched on"; ok=0; }
    MAIN=$(main_bundle)
    nl=$(python3 "$U/site/swap_layers.py" "$S" check $LAYERS | grep -c "already the new version" || true)
    [ "$nl" = "3" ] && echo "bundle: footer, holiday booking and saved-traveller layers are the new version" || { echo "bundle: $nl of 3 layers new"; ok=0; }
    for h in index.html seo/shell.html; do grep -q "$MAIN" "$S/$h" && grep -q 'fmt-phone.js' "$S/$h" && grep -q 'fmt-profile.js' "$S/$h" && echo "$h: bundle, phone and profile tags OK" || { echo "$h: NOT OK"; ok=0; }; done
    grep -q "genderOf" "$S/fmt-profile.js" && echo "fmt-profile.js: prefix list in place" || { echo "fmt-profile.js: old version"; ok=0; }
    if [ -n "$STORE" ]; then
      python3 "$U/site/store/patch_store_prefix.py" "$STORE" check | grep -c "already done" | grep -qx 3 && echo "storefront: prefix edits in place" || { echo "storefront: prefix edits missing"; ok=0; }
      grep -q 'fmt-phone.js' "$STORE/index.html" && echo "storefront: phone tag OK" || { echo "storefront: phone tag missing"; ok=0; }
    fi
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
