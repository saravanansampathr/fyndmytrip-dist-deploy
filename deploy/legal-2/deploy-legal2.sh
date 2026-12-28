#!/bin/bash
# FyndMyTrip legal wording 2 (Dec 28 2026). No database migration, no site files.
#  - Cookie Policy: Analytics (Google Analytics, Tag Manager) and Advertising (Google Ads,
#    Meta Pixel) rows, set only after Accept; Cookie settings link; how long they last.
#  - Refund Policy: refund started within 1 working day of the Supplier releasing money;
#    bank 5-7, up to 14 working days; no-show = airline-refunded taxes minus our fee, 90 days.
#  - Cancellation Policy: cabs free until 2 h before pick-up (24 h outstation); full fare back
#    if the cab is over 30 minutes late or does not come.
#  - Terms of Use: partner credit interest 18% a year (1.5% a month) from the due date.
# Replaces api/config/cms_pages.php and republishes those four pages, only where the saved
# text is still the Dec 25 default (an admin edit stops the script).
#   bash deploy-legal2.sh demo|live check|backup|apply|verify
# Upload legal2.tgz to ~/deploy-uploads/, then: mkdir -p legal2 && tar xzf legal2.tgz -C legal2
# Rollback: cp ~/deploy-backups/legal2-<env>/cms_pages.php <api>/config/ && php artisan config:clear
#           then restore the cms_pages table from db.sql.gz (or re-run cms:publish-legal --replace=...).
set -euo pipefail
U=$HOME/deploy-uploads/legal2
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
API=$TOP/api; B=$HOME/deploy-backups/legal2-$1
PAGES=terms-and-conditions,cancellation-policy,refund-policy,cookie-policy
OLD_SHA=$(sha256sum "$U/old/cms_pages.php" | cut -d' ' -f1)
NEW_SHA=$(sha256sum "$U/api/config/cms_pages.php" | cut -d' ' -f1)

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-legal2 && echo "upload: OK"
    [ -f "$API/artisan" ] || { echo "api folder not found: stop"; exit 1; }
    CUR=$(sha256sum "$API/config/cms_pages.php" | cut -d' ' -f1)
    if [ "$CUR" = "$NEW_SHA" ]; then echo "config: already the new text"
    elif [ "$CUR" = "$OLD_SHA" ]; then echo "config: Dec 25 text, ready to replace"
    else echo "config/cms_pages.php differs from the Dec 25 file: stop and check"; exit 1; fi
    (cd "$API" && "$PHP" "$U/compare_pages.php" "$API" "$U/old/cms_pages.php" "$PAGES") | tee /tmp/legal2-check.txt
    grep -q PAGES-OK /tmp/legal2-check.txt || { rm -f /tmp/legal2-check.txt; echo "a page was edited on the site: stop and ask"; exit 1; }
    rm -f /tmp/legal2-check.txt; echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"
    [ -f "$B/cms_pages.php" ] || cp "$API/config/cms_pages.php" "$B/cms_pages.php"
    if [ ! -f "$B/db.sql.gz" ]; then
      CNF=$(mktemp); DB=$(cd "$API" && "$PHP" "$TOP/tools/write_mycnf.php" "$CNF")
      mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"; rm -f "${CNF:?}"
      echo "db.sql.gz last line: $(zcat "$B/db.sql.gz" | tail -1)"
    fi
    chmod 600 "$B"/*; ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/cms_pages.php" ] && [ -f "$B/db.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }
    bash "$0" "$1" check
    cp "$U/api/config/cms_pages.php" "$API/config/cms_pages.php"
    "$PHP" -l "$API/config/cms_pages.php" >/dev/null || { cp "$B/cms_pages.php" "$API/config/"; echo "PHP ERROR: restored"; exit 1; }
    cd "$API" && "$PHP" artisan config:clear >/dev/null && "$PHP" artisan optimize:clear >/dev/null
    "$PHP" artisan cms:publish-legal --apply --only="$PAGES" --replace="$PAGES" | grep -v "^$"
    echo APPLY-OK;;
  verify)
    ok=1
    [ "$(sha256sum "$API/config/cms_pages.php" | cut -d' ' -f1)" = "$NEW_SHA" ] && echo "config: new text" || { echo "config: not replaced"; ok=0; }
    (cd "$API" && "$PHP" "$U/compare_pages.php" "$API" "$U/api/config/cms_pages.php" "$PAGES") | tee /tmp/legal2-v.txt
    grep -q PAGES-OK /tmp/legal2-v.txt && echo "pages: new text published" || { echo "pages: not all new"; ok=0; }
    rm -f /tmp/legal2-v.txt
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
