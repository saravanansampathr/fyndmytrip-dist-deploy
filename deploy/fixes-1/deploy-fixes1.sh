#!/bin/bash
# FyndMyTrip fixes 1 (Dec 26 2026). No database migration.
#  Website
#   - My bookings / agent Bookings: one line per booking; Manage, Invoice, Download
#     (and Cancel) are icon buttons with tooltips; travel date on one line; the icons
#     stay in view when the table scrolls (site/patch_booking_list.py, run on the
#     bundle already on the server, then site/name_bundle.py renames it).
#   - Checkout polish (page-audit task): Review & pay opens at the top; guests get no
#     "View wallet" button and no wallet cashback line (site/patch_checkout_polish.py).
#   - fmt-data-transfer.js: no list "Export" bar on public pages written in
#     Admin settings > Website pages (the cookie policy table showed it to admins).
#   - bot-check.js: the security-check box sits bottom-left on wide screens (it covered
#     Save and Pay bars) and leaves once passed.
#   - fmt-assistant.js: room under the footer on desktop so the chat button does not
#     cover the copyright line.
#   store/js copies of bot-check.js and fmt-assistant.js are updated when they match.
#  API
#   - Booking ids: FMT + product code + YYMMDD + a running number per product that
#     never starts over (was: started over every day). Ids already given out stay.
#   - My bookings rows name what was booked: airline(s) on every flight, bus operator,
#     cab type, insurer, ship, visa country.
#   - Find my booking (page-audit task): guests open, download and cancel their booking
#     from a one-time emailed link (/manage-booking page, link on the sign-in page).
#     New ManageBookingController.php; five shared API files get small anchored edits
#     (apply_edits.php + edits-find-my-booking.json), so other releases' changes to them stay.
#     Needs a cache that lasts between requests (file/database/redis, not array).
# Every other layer on the server (legal pages, assistant, WhatsApp, security) stays.
#   bash deploy-fixes1.sh demo|live check|backup|apply|verify
# Upload fixes1.tgz to ~/deploy-uploads/fixes1/ and extract it there.
# Rollback: cd ~/<site folder> && tar xzf ~/deploy-backups/fixes1c-<env>/site.tgz
#           cd <api folder> && tar xzf ~/deploy-backups/fixes1c-<env>/api.tgz && php artisan optimize:clear
#           (store-*.js in the backup go back to store/js/; delete ManageBookingController.php
#           if the backup's new-files.txt lists it)
set -euo pipefail
U=$HOME/deploy-uploads/fixes1
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=$HOME/api-demo.fyndmytrip.in;;
  live) SITE=fyndmytrip.com;      API=$HOME/api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$HOME/$SITE
B=$HOME/deploy-backups/fixes1c-$1
SITE_FILES="bot-check.js fmt-data-transfer.js fmt-assistant.js"
NEW_API_FILES="app/Http/Controllers/Api/ManageBookingController.php"
EDITS=edits-find-my-booking.json
EDIT_FILES=$(python3 -c "import json,sys;print(' '.join(sorted({e['file'] for e in json.load(open(sys.argv[1]))})))" "$U/$EDITS")
STORE_FILES="bot-check.js fmt-assistant.js"
API_FILES="app/Domains/Booking/Models/Booking.php app/Http/Controllers/Api/MyBookingsController.php"
sha() { sha256sum "$1" | cut -d' ' -f1; }
base() { grep "  $1\$" "$U/base-fixes1.sha256" | cut -d' ' -f1; }
main_bundle() { grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1; }
SEO_PAGES="/manage-booking"   # new app pages seo.php must know (else it answers 404); kept out of search
POLISH_DONE='!fmtGuest()&&(0,U.jsx)(J,{variant:`secondary`,onClick:()=>e(`/wallet`)'

# Checkout polish on one bundle file (the polish script itself works on a folder and is not safe twice).
polish() {  # polish <bundle path> check|apply
  if grep -qF "$POLISH_DONE" "$1"; then echo "checkout polish: already in $(basename "$1")"; return 0; fi
  local T; T=$(mktemp -d); mkdir -p "$T/assets"; cp "$1" "$T/assets/$(basename "$1")"
  python3 "$U/site/patch_checkout_polish.py" "$T" || { rm -rf "$T"; return 1; }
  [ "$2" = apply ] && cp "$T/assets/$(basename "$1")" "$1"
  rm -rf "$T"
}

# seo/pages.json: seo.php answers 404 for a path it does not list. New pages go in "routes" and "private".
seo_pages() {
  python3 - "$S/seo/pages.json" $SEO_PAGES <<'PY'
import json, sys
p, paths = sys.argv[1], sys.argv[2:]
d = json.load(open(p, encoding='utf-8'))
added = [x for x in paths if x not in d['routes'] or x not in d['private']]
for x in paths:
    for k in ('routes', 'private'):
        if x not in d[k]:
            d[k].append(x)
if added:
    open(p, 'w', encoding='utf-8').write(json.dumps(d, ensure_ascii=False, indent=4))
print('seo pages:', ('added ' + ' '.join(added)) if added else 'already listed')
PY
}

# Find my booking on the bundle: patched in a temp copy (the patcher renames files), then the
# content goes back under the current name; name_bundle.py renames everything at the end.
manage_booking() {  # manage_booking check|apply
  local MAIN T NEW TAG; MAIN=$(main_bundle)
  if grep -q 'FmtManageBookingPage' "$S/assets/$MAIN"; then echo "find my booking: already in $MAIN"; return 0; fi
  T=$(mktemp -d); mkdir -p "$T/assets"; cp "$S/index.html" "$T/"; cp "$S/assets/$MAIN" "$T/assets/"
  python3 "$U/site/manage-booking/patch_manage_booking.py" "$T" >/dev/null || { rm -rf "$T"; return 1; }
  if [ "$1" = apply ]; then
    NEW=$(grep -o 'index-[0-9a-f]*\.js' "$T/index.html" | head -1)
    TAG=$(grep -o '<script src="/fmt-manage-booking.js?v=[0-9a-f]*" defer></script>' "$T/index.html")
    cp "$T/assets/$NEW" "$S/assets/$MAIN"; cp "$T/fmt-manage-booking.js" "$S/fmt-manage-booking.js"
    for h in "$S/index.html" "$S/seo/shell.html"; do
      grep -q 'fmt-manage-booking.js' "$h" || python3 -c "import sys;p,m,t=sys.argv[1:];s=open(p).read();a='<script type=\"module\" crossorigin src=\"/assets/'+m+'\"';assert s.count(a)==1,p;open(p,'w').write(s.replace(a,t+'\n    '+a))" "$h" "$MAIN" "$TAG"
    done
    echo "find my booking: added"
  fi
  rm -rf "$T"
}

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-fixes1 && echo "upload: OK"
    for f in $SITE_FILES; do
      now=$(sha "$S/$f")
      if [ "$now" = "$(base "site:$f")" ]; then echo "site $f: OK"
      elif [ "$now" = "$(sha "$U/site/$f")" ]; then echo "site $f: already this version"
      else echo "site $f DIFFERS FROM THE EXPECTED VERSION: stop and check"; exit 1; fi
    done
    for f in $API_FILES; do
      now=$(sha "$API/$f")
      if [ "$now" = "$(base "api:$f")" ]; then echo "api $f: OK"
      elif [ "$now" = "$(sha "$U/api/$f")" ]; then echo "api $f: already this version"
      else echo "api $f DIFFERS FROM THE EXPECTED VERSION: stop and check"; exit 1; fi
    done
    for f in $NEW_API_FILES; do
      if [ ! -f "$API/$f" ]; then echo "api $f: new file, OK"
      elif [ "$(sha "$API/$f")" = "$(sha "$U/api/$f")" ]; then echo "api $f: already this version"
      else echo "api $f exists with other content: stop and check"; exit 1; fi
    done
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" || { echo "api edits: stop and check"; exit 1; }
    C=$(grep -E '^CACHE_(STORE|DRIVER)=' "$API/.env" | tail -1 | cut -d= -f2 | tr -d '"' || true)
    case "$C" in array|null) echo "cache store is '$C': find my booking links need a lasting cache: stop and check"; exit 1;; *) echo "cache store: ${C:-default (database)}";; esac
    for f in $STORE_FILES; do
      [ -f "$S/store/js/$f" ] || continue
      now=$(sha "$S/store/js/$f")
      if [ "$now" = "$(base "site:$f")" ]; then echo "store $f: OK"; elif [ "$now" = "$(sha "$U/site/$f")" ]; then echo "store $f: already this version"; else echo "store $f: other version, left as it is"; fi
    done
    for f in $SITE_FILES; do grep -q "$f" "$S/index.html" || { echo "index.html has no script tag for $f: stop and check"; exit 1; }; done
    T=$(mktemp -d); mkdir -p "$T/assets"; MAIN=$(main_bundle)
    cp "$S/index.html" "$T/"; cp "$S/assets/$MAIN" "$T/assets/"
    python3 "$U/site/patch_booking_list.py" "$T" check || { rm -rf "$T"; echo "booking list: the bundle changed, stop and check"; exit 1; }
    polish "$T/assets/$MAIN" check || { rm -rf "$T"; echo "checkout polish: the bundle changed, stop and check"; exit 1; }
    rm -rf "$T"
    manage_booking check || { echo "find my booking: the bundle changed, stop and check"; exit 1; }
    echo "site bundle now: $MAIN"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"
    EXTRA=""; [ -f fmt-manage-booking.js ] && EXTRA=fmt-manage-booking.js
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" index.html seo/shell.html seo/pages.json assets $SITE_FILES $EXTRA; gzip -t "$B/site.tgz"; }
    for f in $STORE_FILES; do [ -f "$S/store/js/$f" ] && { [ -f "$B/store-$f" ] || cp -p "$S/store/js/$f" "$B/store-$f"; }; done
    if [ ! -f "$B/api.tgz" ]; then
      : > "$B/new-files.txt"; OLD=""
      for f in $API_FILES $EDIT_FILES $NEW_API_FILES; do if [ -f "$API/$f" ]; then OLD="$OLD $f"; else echo "$f" >> "$B/new-files.txt"; fi; done
      tar czf "$B/api.tgz" -C "$API" $OLD; gzip -t "$B/api.tgz"
    fi
    ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] && [ -f "$B/api.tgz" ] || { echo "RUN backup FIRST"; exit 1; }
    # API
    for f in $API_FILES $NEW_API_FILES; do "$PHP" -l "$U/api/$f" >/dev/null; done
    for f in $API_FILES $NEW_API_FILES; do cp "$U/api/$f" "$API/$f"; done
    "$PHP" "$U/apply_edits.php" "$API" apply "$EDITS"
    for f in $EDIT_FILES; do "$PHP" -l "$API/$f" >/dev/null || { echo "$f DOES NOT PARSE: restoring api.tgz"; tar xzf "$B/api.tgz" -C "$API"; exit 1; }; done
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null && echo "api: files updated, caches cleared")
    # Website files and their ?v= numbers
    for f in $SITE_FILES; do cp "$U/site/$f" "$S/$f"; done
    for f in $STORE_FILES; do
      if [ -f "$S/store/js/$f" ] && [ "$(sha "$S/store/js/$f")" = "$(base "site:$f")" ]; then cp "$U/site/$f" "$S/store/js/$f"; echo "store $f: updated"; fi
    done
    for f in $SITE_FILES; do
      V=$(sha "$S/$f" | cut -c1-8); E=${f//./\\.}
      sed -i -E "s#src=\"/$E(\?v=[0-9a-f]+)?\"#src=\"/$f?v=$V\"#" "$S/index.html" "$S/seo/shell.html"
    done
    # Bundle: checkout polish + booking list layer, then the bundle is named after its new content.
    MAIN=$(main_bundle)
    polish "$S/assets/$MAIN" apply
    python3 "$U/site/patch_booking_list.py" "$S"
    manage_booking apply
    python3 "$U/site/name_bundle.py" "$S"
    seo_pages
    MAIN=$(main_bundle)
    if command -v node >/dev/null && ! node --check "$S/assets/$MAIN" 2>/dev/null; then
      echo "NEW BUNDLE DOES NOT PARSE: restoring site.tgz"; (cd "$S" && tar xzf "$B/site.tgz"); exit 1
    fi
    echo "site bundle: $MAIN"
    echo APPLY-OK;;
  verify)
    ok=1; MAIN=$(main_bundle)
    for f in $SITE_FILES; do [ "$(sha "$S/$f")" = "$(sha "$U/site/$f")" ] && echo "site $f: new version" || { echo "site $f: NOT the new version"; ok=0; }; done
    for f in $API_FILES $NEW_API_FILES; do [ "$(sha "$API/$f")" = "$(sha "$U/api/$f")" ] && echo "api $(basename "$f"): new version" || { echo "api $f: NOT the new version"; ok=0; }; done
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -c 'already done' | xargs -I{} echo "api edits: {} of $(python3 -c "import json,sys;print(len(json.load(open(sys.argv[1]))))" "$U/$EDITS") in place"
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -q 'will change' && { echo "api edits: NOT all in place"; ok=0; }
    (cd "$API" && "$PHP" artisan route:list --path=manage-booking 2>/dev/null | grep -c 'manage-booking' | xargs -I{} echo "api routes for manage-booking: {}")
    grep -q 'FmtManageBookingPage' "$S/assets/$MAIN" && echo "find my booking: in $MAIN" || { echo "find my booking: MISSING"; ok=0; }
    for h in index.html seo/shell.html; do grep -q 'fmt-manage-booking.js' "$S/$h" || { echo "$h: no find my booking script"; ok=0; }; done
    for x in $SEO_PAGES; do python3 -c "import json,sys;d=json.load(open(sys.argv[1]));sys.exit(0 if sys.argv[2] in d['routes'] and sys.argv[2] in d['private'] else 1)" "$S/seo/pages.json" "$x" && echo "seo pages: $x listed" || { echo "seo pages: $x MISSING"; ok=0; }; done
    MAIN=$(main_bundle)
    grep -q 'fyndmytrip booking list layer' "$S/assets/$MAIN" && echo "booking list layer: in $MAIN" || { echo "booking list layer: MISSING"; ok=0; }
    grep -qF "$POLISH_DONE" "$S/assets/$MAIN" && echo "checkout polish: in $MAIN" || { echo "checkout polish: MISSING"; ok=0; }
    grep -q "$MAIN" "$S/seo/shell.html" && echo "seo/shell.html: same bundle" || { echo "seo/shell.html: other bundle"; ok=0; }
    for h in index.html seo/shell.html; do
      for f in $SITE_FILES; do grep -q "$f?v=$(sha "$S/$f" | cut -c1-8)" "$S/$h" || { echo "$h: $f version NOT updated"; ok=0; }; done
    done
    for tag in fmt-assistant fmt-guard fmt-money-approvals; do grep -q "$tag" "$S/index.html" && echo "index.html keeps $tag"; done
    grep -q 'fyndmytrip legal pages layer' "$S/assets/$MAIN" && echo "legal pages layer: kept"
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
