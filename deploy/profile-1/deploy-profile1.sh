#!/bin/bash
# FyndMyTrip profile 1 (Dec 28 2026): profile pages from any name. No database migration.
#  Website (portal logins only; website travellers see no change)
#   - Click an account's, a login's or a traveller's name to open its profile: a panel on
#     the right on a computer, full screen on a phone and in the apps. Back or Esc closes it.
#     Account: details + Edit, money, services on/off, suspend/activate, bookings, logins
#     (open, add), accounts under it, links to its users page, website and API keys, and
#     Delete (exact name typed; refused when it has bookings, money or accounts under it).
#     Login: details + Edit (name, email, phone, role, status), wallet, bookings, Delete
#     (refused with bookings or money; offers Deactivate). Traveller: details (passport
#     last 4 only), booking, who booked it, other trips, Edit only before the ticket is issued.
#     (site/profile: fmt-profile.js and its script tag; the bundle gets two small edits:
#     bookings list traveller name and accounts list name, then site/name_bundle.py renames it.)
#  API
#   - New app/Http/Controllers/Api/ProfileController.php; routes /admin/profiles/... and
#     lead_passenger_id on bookings list rows (anchored edits, edits-profile.json).
# Every other layer on the server stays.
#   bash deploy-profile1.sh demo|live check|backup|apply|verify
# Upload profile1.tgz to ~/deploy-uploads/, then: mkdir -p profile1 && tar xzf profile1.tgz -C profile1
# Rollback: cd <site> && tar xzf ~/deploy-backups/profile1-<env>/site.tgz && rm -f fmt-profile.js
#           cd <api> && tar xzf ~/deploy-backups/profile1-<env>/api.tgz && rm -f app/Http/Controllers/Api/ProfileController.php && php artisan optimize:clear
set -euo pipefail
U=$HOME/deploy-uploads/profile1
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$TOP/site
API=$TOP/api
B=$HOME/deploy-backups/profile1-$1
NEW_API=app/Http/Controllers/Api/ProfileController.php
EDITS=edits-profile.json
EDIT_FILES=$(python3 -c "import json,sys;print(' '.join(sorted({e['file'] for e in json.load(open(sys.argv[1]))})))" "$U/$EDITS")
sha() { sha256sum "$1" | cut -d' ' -f1; }
main_bundle() { grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1; }
needs() { grep -q "$2" "$API/$1" || { echo "api $1 has no $2: stop and check"; exit 1; }; }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-profile1 && echo "upload: OK"
    [ -d "$S" ] && [ -f "$API/artisan" ] || { echo "folders $S / $API not found: stop and check"; exit 1; }
    if [ ! -f "$API/$NEW_API" ]; then echo "api ProfileController.php: new file, OK"
    elif [ "$(sha "$API/$NEW_API")" = "$(sha "$U/api/$NEW_API")" ]; then echo "api ProfileController.php: already this version"
    else echo "api ProfileController.php exists with other content: stop and check"; exit 1; fi
    needs app/Support/Security/SafeText.php "const NAME"
    needs app/Domains/Tenancy/Services/TenantService.php "getDescendantIdsRobust"
    needs app/Domains/Tenancy/Services/InventoryAccessService.php "function canManage"
    needs app/Models/User.php "function assignableRolesFor"
    needs app/Http/Controllers/Api/AccountInventoryController.php "'services'"
    (cd "$API" && "$PHP" -r 'require "vendor/autoload.php"; $a=require "bootstrap/app.php"; $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); $m=array_diff(["legal_name","support_email","support_phone","business_address","business_registration_no","pan","enabled_modules"], Illuminate\Support\Facades\Schema::getColumnListing("tenants")); echo $m ? "tenants table lacks ".implode(",",$m)."\n" : "tenants table: all columns there\n"; exit($m?1:0);') || { echo "stop and check"; exit 1; }
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | tail -3 || { echo "api edits: stop and check"; exit 1; }
    T=$(mktemp -d); mkdir -p "$T/assets"; MAIN=$(main_bundle)
    cp "$S/index.html" "$T/"; cp "$S/assets/$MAIN" "$T/assets/"
    python3 "$U/site/booking-list/patch_booking_list.py" "$T" check || { rm -rf "${T:?}"; echo "booking list: the bundle changed, stop and check"; exit 1; }
    python3 "$U/site/tenant_name_link.py" "$T" check || { rm -rf "${T:?}"; echo "accounts list: stop and check"; exit 1; }
    rm -rf "${T:?}"
    python3 "$U/site/profile/patch_profile.py" "$S" check
    echo "site bundle now: $MAIN"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"
    EXTRA=""; [ -f fmt-profile.js ] && EXTRA=fmt-profile.js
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
    cp "$U/api/$NEW_API" "$API/$NEW_API"
    "$PHP" "$U/apply_edits.php" "$API" apply "$EDITS" | tail -2
    for f in $EDIT_FILES $NEW_API; do "$PHP" -l "$API/$f" >/dev/null || { echo "PHP ERROR in $f: restoring api.tgz"; tar xzf "$B/api.tgz" -C "$API"; rm -f "$API/$NEW_API"; exit 1; }; done
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null) && echo "api caches cleared"
    python3 "$U/site/booking-list/patch_booking_list.py" "$S"
    python3 "$U/site/tenant_name_link.py" "$S"
    python3 "$U/site/profile/patch_profile.py" "$S"
    python3 "$U/site/name_bundle.py" "$S"
    MAIN=$(main_bundle)
    if command -v node >/dev/null && ! node --check "$S/assets/$MAIN" 2>/dev/null; then echo "NEW BUNDLE DOES NOT PARSE: restoring site.tgz"; (cd "$S" && tar xzf "$B/site.tgz"); exit 1; fi
    echo "site bundle: $MAIN"; echo APPLY-OK;;
  verify)
    ok=1; MAIN=$(main_bundle)
    [ -f "$API/$NEW_API" ] && echo "api ProfileController.php: in place" || { echo "api ProfileController.php: missing"; ok=0; }
    n=$("$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -c "already done" || true)
    [ "$n" = "2" ] && echo "api edits: 2 of 2 in place" || { echo "api edits: $n of 2 in place"; ok=0; }
    r=$(cd "$API" && "$PHP" artisan route:list --path=admin/profiles 2>/dev/null | grep -c ProfileController || true)
    [ "$r" = "7" ] && echo "api routes admin/profiles: 7" || { echo "api routes admin/profiles: $r of 7"; ok=0; }
    c=$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' "https://$( [ "$1" = live ] && echo api.fyndmytrip.com || echo api-demo.fyndmytrip.com )/api/admin/profiles/accounts/1")
    [ "$c" = "401" ] && echo "profile endpoint without sign-in: 401 (closed)" || { echo "profile endpoint without sign-in: $c"; ok=0; }
    [ -f "$S/fmt-profile.js" ] && echo "fmt-profile.js: in place" || { echo "fmt-profile.js: missing"; ok=0; }
    for h in index.html seo/shell.html; do
      grep -q 'fmt-profile.js' "$S/$h" && grep -q "$MAIN" "$S/$h" && echo "$h: script tag and bundle OK" || { echo "$h: NOT OK"; ok=0; }
    done
    grep -q 'FmtBkDet' "$S/assets/$MAIN" && echo "bookings list: traveller name link in $MAIN" || { echo "bookings list: traveller name link missing"; ok=0; }
    grep -q 'data-fmt-profile": `account:' "$S/assets/$MAIN" && echo "accounts list: name link in $MAIN" || { echo "accounts list: name link missing"; ok=0; }
    for tag in fmt-assistant fmt-guard fmt-money-approvals fmt-manage-booking fmt-tracking fmt-agent-price; do grep -q "$tag" "$S/index.html" && echo "index.html keeps $tag"; done
    grep -q 'fmt-bk-acts' "$S/assets/$MAIN" && echo "booking list layer: kept"
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
