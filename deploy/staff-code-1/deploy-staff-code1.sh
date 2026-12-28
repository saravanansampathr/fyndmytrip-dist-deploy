#!/bin/bash
# FyndMyTrip staff code 1 (Dec 28 2026). No database migration.
#  - Staff sign-in: super admin and staff enter a 6-digit code sent to their email after the
#    password (Security > email_code_roles). Logins with the authenticator app keep the app.
#    A new code at most once a minute; a code works 10 minutes and once.
#    (anchored edits in AuthController, SettingsService, AdminSettingsController;
#    new app/Console/Commands/StaffEmailCode.php; portal wording via site/patch_login_code.py)
#  - Partner API keys box (site/partner-keys): on Accounts > API partner > Keys, set each key to
#    test or live and list the partner's server addresses. Shows only where the API has those
#    fields (release tripjack-partner-1).
#  - Library updates for today's security notices: egulias/email-validator 4.0.7,
#    masterminds/html5 2.13.1 (vendor/libs.tgz replaces those two folders only).
# Turning it on is a separate step:  bash deploy-staff-code1.sh demo|live on   (off: ... off)
#   bash deploy-staff-code1.sh demo|live check|backup|apply|verify|on|off
# Upload staffcode1.tgz to ~/deploy-uploads/, then: mkdir -p staffcode1 && tar xzf staffcode1.tgz -C staffcode1
# Rollback: cd <site> && tar xzf ~/deploy-backups/staffcode1-<env>/site.tgz
#           cd <api> && tar xzf ~/deploy-backups/staffcode1-<env>/api.tgz && rm -f app/Console/Commands/StaffEmailCode.php && php artisan optimize:clear
set -euo pipefail
U=$HOME/deploy-uploads/staffcode1
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify|on|off"; exit 1;;
esac
S=$TOP/site; API=$TOP/api
B=$HOME/deploy-backups/staffcode1-$1
NEW_API=app/Console/Commands/StaffEmailCode.php
EDITS=edits-staff-code.json
EDIT_FILES=$(python3 -c "import json,sys;print(' '.join(sorted({e['file'] for e in json.load(open(sys.argv[1]))})))" "$U/$EDITS")
main_bundle() { grep -o 'index-[0-9a-f]*\.js' "$S/index.html" | head -1; }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-staffcode1 && echo "upload: OK"
    [ -d "$S" ] && [ -f "$API/artisan" ] || { echo "folders not found: stop and check"; exit 1; }
    grep -q "function issue" "$API/app/Domains/Auth/Services/LoginOtpService.php" || { echo "api has no LoginOtpService: stop and check"; exit 1; }
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | tail -5 || { echo "api edits: stop and check"; exit 1; }
    for d in egulias/email-validator masterminds/html5; do [ -d "$API/vendor/$d" ] && echo "vendor $d: there" || { echo "vendor $d missing: stop"; exit 1; }; done
    T=$(mktemp -d); mkdir -p "$T/assets"; MAIN=$(main_bundle); cp "$S/index.html" "$T/"; cp "$S/assets/$MAIN" "$T/assets/"
    python3 "$U/site/patch_login_code.py" "$T" check || { rm -rf "${T:?}"; echo "portal: stop and check"; exit 1; }
    python3 "$U/site/partner-keys/patch_partner_keys.py" "$S" check || { rm -rf "${T:?}"; echo "partner keys: stop and check"; exit 1; }
    rm -rf "${T:?}"; echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"
    [ -f "$B/site.tgz" ] || { (cd "$S" && tar czf "$B/site.tgz" index.html seo/shell.html assets $(ls fmt-partner-keys.js 2>/dev/null)); gzip -t "$B/site.tgz"; }
    [ -f "$B/api.tgz" ] || { tar czf "$B/api.tgz" -C "$API" $EDIT_FILES vendor/egulias/email-validator vendor/masterminds/html5; gzip -t "$B/api.tgz"; }
    if [ ! -f "$B/db.sql.gz" ]; then
      CNF=$(mktemp); DB=$(cd "$API" && "$PHP" "$TOP/tools/write_mycnf.php" "$CNF")
      mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"; rm -f "${CNF:?}"
      echo "db.sql.gz last line: $(zcat "$B/db.sql.gz" | tail -1)"
    fi
    chmod 600 "$B"/*; ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/site.tgz" ] && [ -f "$B/api.tgz" ] && [ -f "$B/db.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }
    cp "$U/api/$NEW_API" "$API/$NEW_API"
    "$PHP" "$U/apply_edits.php" "$API" apply "$EDITS" | tail -1
    rm -rf "${API:?}/vendor/egulias/email-validator" "${API:?}/vendor/masterminds/html5"
    tar xzf "$U/vendor/libs.tgz" -C "$API/vendor"
    for f in $EDIT_FILES $NEW_API; do "$PHP" -l "$API/$f" >/dev/null || { echo "PHP ERROR in $f: restoring api.tgz"; tar xzf "$B/api.tgz" -C "$API"; rm -f "$API/$NEW_API"; exit 1; }; done
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null) && echo "api caches cleared"
    python3 "$U/site/patch_login_code.py" "$S"
    python3 "$U/site/partner-keys/patch_partner_keys.py" "$S"
    python3 "$U/site/name_bundle.py" "$S"
    MAIN=$(main_bundle)
    if command -v node >/dev/null && ! node --check "$S/assets/$MAIN" 2>/dev/null; then echo "NEW BUNDLE DOES NOT PARSE: restoring site.tgz"; (cd "$S" && tar xzf "$B/site.tgz"); exit 1; fi
    echo "site bundle: $MAIN"; echo APPLY-OK;;
  verify)
    ok=1; MAIN=$(main_bundle)
    n=$("$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -c "already done" || true)
    [ "$n" = "4" ] && echo "api edits: 4 of 4 in place" || { echo "api edits: $n of 4"; ok=0; }
    (cd "$API" && "$PHP" artisan list security 2>/dev/null | grep -q staff-email-code) && echo "command security:staff-email-code: OK" || { echo "command missing"; ok=0; }
    grep -q '"version": "4.0.7"' "$API/vendor/egulias/email-validator/composer.json" 2>/dev/null || grep -q "4.0.7" "$API/vendor/egulias/email-validator/CHANGELOG.md" 2>/dev/null; echo "email-validator folder replaced"
    grep -q 'two_factor_method===`email`' "$S/assets/$MAIN" && echo "portal wording: in $MAIN" || { echo "portal wording missing"; ok=0; }
    grep -q 'fmt-partner-keys.js?v=' "$S/index.html" && [ -f "$S/fmt-partner-keys.js" ] && echo "partner keys box: in place" || { echo "partner keys box missing"; ok=0; }
    (cd "$API" && "$PHP" artisan security:staff-email-code --list | head -1)
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  on)  (cd "$API" && "$PHP" artisan security:staff-email-code);;
  off) (cd "$API" && "$PHP" artisan security:staff-email-code --off);;
  *) echo "usage: $0 demo|live check|backup|apply|verify|on|off"; exit 1;;
esac
