#!/bin/bash
# FyndMyTrip booking activity and accounts 1 (Dec 26 2026). One database migration (two new tables).
#  API
#   - Every supplier hold / confirm / cancel / retrieve call is timed (supplier response time).
#   - Supplier money per booking: cost on ticketing, refund expected on cancellation, received / charge lines.
#   - GET /api/admin/bookings/{id}/activity (timeline, milestones, money statement), /api/admin/booking-accounts
#     (list, totals, CSV, supplier dues, settings), POST /api/admin/supplier-lines/{id}/settle.
#   - Emails: refund started (customer), cancellation + late-refund reminder (supplier, once its email is set in
#     Booking accounts > Settings), a line to the alert list at each money step. Daily 10:00 reminder job.
#   - My bookings cancel: refund to the wallet or back to the card / UPI (when the card payment covers it).
#   Shared files are changed by anchored edits (edits.json), so WhatsApp, assistant and legal pages changes stay.
#  Website
#   - Pages /booking-activity and /booking-accounts with menu entries; refund choice in the cancel dialog.
#   - The bundle already on the server is patched (site/apply_site.py), then renamed (site/name_bundle.py).
# No money moves: these are records and emails. Gateway refunds use whatever gateway mode the server has (demo: test).
#   bash deploy-ba1.sh demo|live check|backup|apply|verify
# Upload deploy-ba1.sh, SHA256SUMS-ba1, edits.json, apply_edits.php, write_mycnf.php, api/ and site/ to ~/deploy-uploads/ba1/.
# Rollback: cd ~/<site folder> && tar xzf ~/deploy-backups/ba1-<env>/site.tgz
#           cd <api folder> && tar xzf ~/deploy-backups/ba1-<env>/api.tgz && rm -rf app/Domains/BookingAccounts && php artisan optimize:clear
#           (the two new tables stay; they are unused once the code is rolled back: php artisan migrate:rollback --step=1 drops them)
set -euo pipefail
U=$HOME/deploy-uploads/ba1
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=$HOME/api-demo.fyndmytrip.in;;
  live) SITE=fyndmytrip.com;      API=$HOME/api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$HOME/$SITE
B=$HOME/deploy-backups/ba1-$1
NEW_FILES=$(cd "$U/api" && find . -type f | sed 's#^\./##' | sort)
EDITED=$(python3 -c "import json;print(' '.join(sorted({e['file'] for e in json.load(open('$U/edits.json'))})))")
main_bundle() { grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1; }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-ba1 && echo "upload: OK"
    "$PHP" "$U/apply_edits.php" "$API" check
    for f in $NEW_FILES; do
      if [ -f "$API/$f" ] && ! cmp -s "$API/$f" "$U/api/$f"; then echo "api $f EXISTS AND DIFFERS: stop and check"; exit 1; fi
    done
    T=$(mktemp -d); mkdir -p "$T/assets" "$T/seo"; MAIN=$(main_bundle)
    cp "$S/index.html" "$T/"; cp "$S/seo/shell.html" "$T/seo/"; cp "$S/assets/$MAIN" "$T/assets/"
    python3 "$U/site/apply_site.py" "$T" check || { rm -rf "$T"; echo "site: the bundle changed, stop and check"; exit 1; }
    rm -rf "$T"
    (cd "$API" && "$PHP" artisan migrate:status 2>/dev/null | grep -q 000190 && echo "migration 000190: already run" || echo "migration 000190: will run")
    echo "site bundle now: $MAIN"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" index.html seo/shell.html assets; gzip -t "$B/site.tgz"; }
    [ -f "$B/api.tgz" ] || { tar czf "$B/api.tgz" -C "$API" $EDITED; gzip -t "$B/api.tgz"; }
    # Database copy before the migration (login written to a private temp file, never on screen).
    if [ ! -f "$B/db.sql.gz" ]; then
      CNF="$(mktemp)"; trap 'rm -f "$CNF"' EXIT
      DB="$(cd "$API" && "$PHP" "$U/write_mycnf.php" "$CNF")"
      mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"
      gunzip -c "$B/db.sql.gz" | tail -1 | grep -q 'Dump completed' || { rm -f "$B/db.sql.gz"; echo "database backup incomplete"; exit 1; }
    fi
    ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] && [ -f "$B/api.tgz" ] && [ -f "$B/db.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }
    for f in $NEW_FILES; do "$PHP" -l "$U/api/$f" >/dev/null; done
    for f in $NEW_FILES; do mkdir -p "$API/$(dirname "$f")"; cp "$U/api/$f" "$API/$f"; done
    "$PHP" "$U/apply_edits.php" "$API" apply
    for f in $EDITED; do "$PHP" -l "$API/$f" >/dev/null || { echo "$f DOES NOT PARSE: restoring api.tgz"; tar xzf "$B/api.tgz" -C "$API"; exit 1; }; done
    (cd "$API" && "$PHP" artisan migrate --force && "$PHP" artisan accounts:backfill-supplier-costs && "$PHP" artisan optimize:clear >/dev/null && echo "api: updated, migrated, caches cleared")
    cp "$U/site/fmt-booking-accounts.js" "$S/fmt-booking-accounts.js"
    python3 "$U/site/apply_site.py" "$S" apply
    python3 "$U/site/name_bundle.py" "$S"
    MAIN=$(main_bundle)
    if command -v node >/dev/null && ! node --check "$S/assets/$MAIN" 2>/dev/null; then
      echo "NEW BUNDLE DOES NOT PARSE: restoring site.tgz"; (cd "$S" && tar xzf "$B/site.tgz"); exit 1
    fi
    echo "site bundle: $MAIN"
    echo APPLY-OK;;
  verify)
    ok=1
    for f in $NEW_FILES; do cmp -s "$API/$f" "$U/api/$f" || { echo "api $f: NOT the new version"; ok=0; }; done
    "$PHP" "$U/apply_edits.php" "$API" check | grep -c "already done" | xargs -I{} echo "api edits in place: {} of $(python3 -c "import json;print(len(json.load(open('$U/edits.json'))))")"
    (cd "$API" && "$PHP" artisan route:list --path=admin/booking-accounts 2>/dev/null | grep -q booking-accounts && echo "routes: booking-accounts listed") || { echo "routes: MISSING"; ok=0; }
    MAIN=$(main_bundle)
    grep -q FmtBookingAccountsPage "$S/assets/$MAIN" && echo "pages: in $MAIN" || { echo "pages: MISSING"; ok=0; }
    grep -q 'refund_to:refundTo' "$S/assets/$MAIN" && echo "refund choice: in $MAIN" || { echo "refund choice: MISSING"; ok=0; }
    for h in index.html seo/shell.html; do grep -q "fmt-booking-accounts.js?v=" "$S/$h" && grep -q "$MAIN" "$S/$h" && echo "$h: script tag and bundle OK" || { echo "$h: NOT updated"; ok=0; }; done
    for tag in fmt-assistant fmt-guard fmt-money-approvals; do grep -q "$tag" "$S/index.html" && echo "index.html keeps $tag"; done
    grep -q 'fyndmytrip legal pages layer' "$S/assets/$MAIN" && echo "legal pages layer: kept"
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
