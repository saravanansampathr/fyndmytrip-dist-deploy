#!/bin/bash
# FyndMyTrip audit-3 (Dec 30 2026): security follow-ups from the 29 Dec audit. No database change.
#  1. API (edits-audit3.json, 11 anchored edits in 9 files):
#     - a traveller changing email or mobile needs the password, or a code sent to the old email/mobile
#       (new POST /api/auth/profile/contact-code); business logins keep the password rule (SEC-10)
#     - a partner's custom domain is trusted (visitors, CORS, payment return) only after its DNS check (SEC-12)
#     - a Razorpay payment below the order passes only by what our own offer gives (SEC-13)
#  2. Site: fmt-money-approvals.js (confirm box offers travellers the code), Holidays filter boxes named
#     for screen readers (site/patch_holiday_filter_names.py), then the bundle is renamed (site/name_bundle.py).
#  3. Partner domains: tools/partner_domains.php lists them at check; at apply, a domain not yet marked
#     checked that already points at this server is marked checked (as Admin's DNS check would).
#   bash deploy-audit3.sh demo|live check|backup|apply|verify
# Upload audit3.tgz to ~/deploy-uploads/, then: mkdir -p audit3 && tar xzf audit3.tgz -C audit3
# Rollback: cd <top>/site && tar xzf ~/deploy-backups/audit3-<env>/site.tgz
#           cd <top>/api && tar xzf ~/deploy-backups/audit3-<env>/api.tgz && php artisan optimize:clear
#           (dns marks: zcat db.sql.gz has the tenants table as it was)
set -euo pipefail
U=$HOME/deploy-uploads/audit3
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com; HOST=demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com; HOST=fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$TOP/site
API=$TOP/api
B=$HOME/deploy-backups/audit3-$1
EDITS=edits-audit3.json
N_EDITS=$(python3 -c "import json,sys;print(len(json.load(open(sys.argv[1]))))" "$U/$EDITS")
EDIT_FILES=$(python3 -c "import json,sys;print(' '.join(sorted({e['file'] for e in json.load(open(sys.argv[1]))})))" "$U/$EDITS")
JS=fmt-money-approvals.js
NEWV=$(sha256sum "$U/site/$JS.new" 2>/dev/null | cut -c1-8 || true)
sha() { sha256sum "$1" | cut -d' ' -f1; }
main_bundle() { grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1; }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-audit3 && echo "upload: OK"
    [ -d "$S" ] && [ -f "$API/artisan" ] || { echo "folders $S / $API not found: stop and check"; exit 1; }
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | tail -3 || { echo "api edits: stop and check"; exit 1; }
    case "$(sha "$S/$JS")" in
      "$(sha "$U/site/$JS.old")") echo "site $JS: the version this release replaces, OK";;
      "$(sha "$U/site/$JS.new")") echo "site $JS: already the new version";;
      *) echo "site $JS differs from both versions: stop and check"; exit 1;;
    esac
    grep -q "$JS?v=" "$S/index.html" || { echo "index.html does not load $JS: stop and check"; exit 1; }
    python3 "$U/site/patch_holiday_filter_names.py" "$S" --check
    "$PHP" "$U/tools/partner_domains.php" "$API" "$HOST" list
    echo "site bundle now: $(main_bundle)"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$S"
    [ -f "$B/site.tgz" ] || { tar czf "$B/site.tgz" index.html seo/shell.html assets $JS; gzip -t "$B/site.tgz"; }
    [ -f "$B/api.tgz" ] || { tar czf "$B/api.tgz" -C "$API" $EDIT_FILES; gzip -t "$B/api.tgz"; }
    if [ ! -f "$B/db.sql.gz" ]; then
      CNF=$(mktemp); DB=$(cd "$API" && "$PHP" "$TOP/tools/write_mycnf.php" "$CNF")
      mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"; rm -f "${CNF:?}"
      echo "db.sql.gz last line: $(zcat "$B/db.sql.gz" | tail -1)"
    fi
    chmod 600 "$B"/*; ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] && [ -f "$B/api.tgz" ] && [ -f "$B/db.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }
    "$PHP" "$U/apply_edits.php" "$API" apply "$EDITS" | tail -2
    for f in $EDIT_FILES; do "$PHP" -l "$API/$f" >/dev/null || { echo "PHP ERROR in $f: restoring api.tgz"; tar xzf "$B/api.tgz" -C "$API"; exit 1; }; done
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null) && echo "api caches cleared"
    cp "$U/site/$JS.new" "$S/$JS"
    for f in index.html seo/shell.html; do [ -f "$S/$f" ] && sed -i -E "s#$JS\?v=[0-9a-f]+#$JS?v=$NEWV#g" "$S/$f"; done
    echo "site: $JS v=$NEWV"
    python3 "$U/site/patch_holiday_filter_names.py" "$S"
    python3 "$U/site/name_bundle.py" "$S"
    for f in "$S/assets/$(main_bundle)"; do cp "$f" /tmp/audit3-check.mjs; done
    command -v node >/dev/null && node --check /tmp/audit3-check.mjs; rm -f /tmp/audit3-check.mjs
    "$PHP" "$U/tools/partner_domains.php" "$API" "$HOST" mark
    echo APPLY-OK;;
  verify)
    ok=1
    n=$("$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -c "already done" || true)
    [ "$n" = "$N_EDITS" ] && echo "api edits: $n of $N_EDITS in place" || { echo "api edits: $n of $N_EDITS in place"; ok=0; }
    (cd "$API" && "$PHP" artisan route:list --path=auth/profile 2>/dev/null | grep -q contact-code) && echo "api: contact-code route answers" || { echo "api: contact-code route missing"; ok=0; }
    [ "$(sha "$S/$JS")" = "$(sha "$U/site/$JS.new")" ] && grep -q "$JS?v=$NEWV" "$S/index.html" && echo "site: $JS new version loaded" || { echo "site: $JS not updated"; ok=0; }
    nn=$(python3 "$U/site/patch_holiday_filter_names.py" "$S" --check | grep -o "already named" | wc -l)
    [ "$nn" -ge 4 ] && echo "site: Holidays filter boxes named" || { echo "site: Holidays filter names missing"; ok=0; }
    echo "site bundle now: $(main_bundle)"
    for u in "https://$HOST/" "https://$HOST/packages" "https://$HOST/assets/$(main_bundle)" "https://$HOST/$JS?v=$NEWV"; do
      c=$(curl -s -o /dev/null -w '%{http_code}' "$u"); echo "$c $u"; [ "$c" = 200 ] || ok=0
    done
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
