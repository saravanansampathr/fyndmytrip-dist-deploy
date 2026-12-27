#!/bin/bash
# FyndMyTrip booking activity and accounts 2 (Dec 26 2026). Goes on top of booking accounts 1. No database change.
#  Who sees what
#   - Supplier cost, selling price and profit (money statement, supplier lines, Booking accounts page, profit
#     report): super admins and logins with the new right "Booking accounts" (accounts.view, given by a super
#     admin in Users > Rights). Staff without it see the full history, supplier used and response times.
#   - Partners and agents: their bookings' steps, no supplier, no internal notes, our staff shown as "Our team".
#   - Travellers: their own trip's steps in Manage trip (website; the app with its next build).
#   - Staff alert emails no longer carry supplier amounts.
#  Website
#   - Booking activity fits the screen: the left column (milestones, timeline) and the right column (money,
#     refunds) end with the screen and scroll on their own. Phones keep one page.
#   - /booking-activity and /booking-accounts open from a direct link (listed in seo/pages.json).
#   bash deploy-ba2.sh demo|live check|backup|apply|verify
# Upload deploy-ba2.sh, SHA256SUMS-ba2, previous-files.sha256, edits.json, apply_edits.php, api/ and site/
# to ~/deploy-uploads/ba2/. Live: deploy-ba1.sh first (check, backup, apply, verify), then this.
# Rollback: cd ~/<site folder> && tar xzf ~/deploy-backups/ba2-<env>/site.tgz && cp ~/deploy-backups/ba2-<env>/pages.json seo/
#           cd <api folder> && tar xzf ~/deploy-backups/ba2-<env>/api.tgz && php artisan optimize:clear
set -euo pipefail
U=$HOME/deploy-uploads/ba2
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=$HOME/api-demo.fyndmytrip.in;;
  live) SITE=fyndmytrip.com;      API=$HOME/api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$HOME/$SITE
B=$HOME/deploy-backups/ba2-$1
OWN=$(cd "$U/api" && find . -type f | sed 's#^\./##' | sort)
EDITED=$(python3 -c "import json;print(' '.join(sorted({e['file'] for e in json.load(open('$U/edits.json'))})))")
main_bundle() { grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1; }
# seo.php answers "page not found" for a path that seo/pages.json does not list.
SEO_ROUTES="/booking-activity /booking-activity/:id /booking-accounts"
SEO_PRIVATE="/booking-activity /booking-accounts"
seo_pages() {  # seo_pages check|apply
  python3 - "$S/seo/pages.json" "$1" "$SEO_ROUTES" "$SEO_PRIVATE" <<'PY'
import json, sys
p, mode, routes, private = sys.argv[1], sys.argv[2], sys.argv[3].split(), sys.argv[4].split()
d = json.load(open(p, encoding='utf-8'))
added = []
for key, paths in (('routes', routes), ('private', private)):
    for x in paths:
        if x not in d[key]:
            d[key].append(x); added.append(f'{key}:{x}')
if added and mode == 'apply':
    open(p, 'w', encoding='utf-8').write(json.dumps(d, ensure_ascii=False, indent=4))
print(('seo pages: ' + ('will add ' if mode == 'check' else 'added ') + ' '.join(added)) if added else 'seo pages: already listed')
PY
}
# Each file booking accounts 1 added must still be ba1's (or already ba2's) before it is replaced.
own_state() {  # prints "ba1", "ba2" or "OTHER" for $1
  local f=$1 h; h=$(sha256sum "$API/$f" 2>/dev/null | cut -d' ' -f1)
  if cmp -s "$API/$f" "$U/api/$f"; then echo ba2
  elif grep -q "^$h  $f\$" "$U/previous-files.sha256"; then echo ba1
  else echo OTHER; fi
}

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-ba2 && echo "upload: OK"
    [ -f "$API/app/Domains/BookingAccounts/Services/BookingActivityService.php" ] || { echo "booking accounts 1 is not on this API: run deploy-ba1.sh first"; exit 1; }
    for f in $OWN; do st=$(own_state "$f"); echo "api $f: $st"; [ "$st" != OTHER ] || { echo "api $f: changed on the server since booking accounts 1: stop and check"; exit 1; }; done
    "$PHP" "$U/apply_edits.php" "$API" check
    T=$(mktemp -d); mkdir -p "$T/assets" "$T/seo"; MAIN=$(main_bundle)
    cp "$S/index.html" "$T/"; cp "$S/seo/shell.html" "$T/seo/"; cp "$S/assets/$MAIN" "$T/assets/"
    python3 "$U/site/apply_site2.py" "$T" check || { rm -rf "$T"; echo "site: stop and check"; exit 1; }
    rm -rf "$T"
    seo_pages check
    echo "site bundle now: $MAIN"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"; MAIN=$(main_bundle)
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" index.html seo/shell.html fmt-booking-accounts.js "assets/$MAIN"; gzip -t "$B/site.tgz"; }
    [ -f "$B/pages.json" ] || cp -p "$S/seo/pages.json" "$B/pages.json"
    [ -f "$B/api.tgz" ] || { tar czf "$B/api.tgz" -C "$API" $OWN $EDITED; gzip -t "$B/api.tgz"; }
    ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] && [ -f "$B/api.tgz" ] && [ -f "$B/pages.json" ] || { echo "RUN backup FIRST"; exit 1; }
    for f in $OWN; do "$PHP" -l "$U/api/$f" >/dev/null; [ "$(own_state "$f")" != OTHER ] || { echo "api $f changed since check: stop"; exit 1; }; done
    for f in $OWN; do cp "$U/api/$f" "$API/$f"; done
    "$PHP" "$U/apply_edits.php" "$API" apply
    for f in $OWN $EDITED; do "$PHP" -l "$API/$f" >/dev/null || { echo "$f DOES NOT PARSE: restoring api.tgz"; tar xzf "$B/api.tgz" -C "$API"; exit 1; }; done
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null && echo "api: updated, caches cleared")
    cp "$U/site/fmt-booking-accounts.js" "$S/fmt-booking-accounts.js"
    python3 "$U/site/apply_site2.py" "$S" apply
    python3 "$U/site/name_bundle.py" "$S"
    seo_pages apply
    MAIN=$(main_bundle)
    if command -v node >/dev/null && ! node --check "$S/assets/$MAIN" 2>/dev/null; then
      echo "NEW BUNDLE DOES NOT PARSE: restoring site.tgz"; (cd "$S" && tar xzf "$B/site.tgz"); exit 1
    fi
    echo "site bundle: $MAIN"
    echo APPLY-OK;;
  verify)
    ok=1
    for f in $OWN; do cmp -s "$API/$f" "$U/api/$f" && echo "api $f: new version" || { echo "api $f: NOT the new version"; ok=0; }; done
    n=$("$PHP" "$U/apply_edits.php" "$API" check | grep -c "already done" || true)
    echo "api edits in place: $n of $(python3 -c "import json;print(len(json.load(open('$U/edits.json'))))")"
    (cd "$API" && "$PHP" artisan tinker --execute="echo array_key_exists('accounts.view', array_merge(...array_values(config('permissions')))) ? 'right accounts.view: listed' : 'right accounts.view: MISSING';" 2>/dev/null) || true
    MAIN=$(main_bundle)
    grep -q 'mt-activity' "$S/assets/$MAIN" && echo "manage trip timeline: in $MAIN" || { echo "manage trip timeline: MISSING"; ok=0; }
    grep -q FmtBookingAccountsPage "$S/assets/$MAIN" && echo "booking pages: in $MAIN" || { echo "booking pages: MISSING"; ok=0; }
    cmp -s "$S/fmt-booking-accounts.js" "$U/site/fmt-booking-accounts.js" && echo "fmt-booking-accounts.js: new version" || { echo "fmt-booking-accounts.js: NOT the new version"; ok=0; }
    V=$(sha256sum "$U/site/fmt-booking-accounts.js" | cut -c1-8)
    for h in index.html seo/shell.html; do grep -q "fmt-booking-accounts.js?v=$V" "$S/$h" && grep -q "$MAIN" "$S/$h" && echo "$h: script tag and bundle OK" || { echo "$h: NOT updated"; ok=0; }; done
    for x in $SEO_ROUTES; do python3 -c "import json,sys;d=json.load(open(sys.argv[1]));sys.exit(0 if sys.argv[2] in d['routes'] else 1)" "$S/seo/pages.json" "$x" && echo "seo pages: $x listed" || { echo "seo pages: $x MISSING"; ok=0; }; done
    grep -q 'fyndmytrip legal pages layer' "$S/assets/$MAIN" && echo "legal pages layer: kept"
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
