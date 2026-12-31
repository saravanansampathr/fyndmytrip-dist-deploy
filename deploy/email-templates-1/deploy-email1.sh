#!/bin/bash
# FyndMyTrip email-templates-1 (Dec 31 2026): every email in one branded layout.
# No database change. Nothing is sent by this script.
#  1. API, replaced whole (checked against the version this release replaces, base/):
#     - resources/views/emails/layout.blade.php  the one HTML email: logo on the brand colour,
#       headings, lists, details table, button, code box, signature, social icons, company line,
#       phone layout and dark mode
#     - app/Domains/Notifications/Services/EmailRenderer.php  plain text -> that layout
#  2. API, new files:
#     - app/Domains/Notifications/Services/BrandedMail.php  sends a built-in email in the layout
#     - app/Console/Commands/EmailPreviews.php  php artisan email:previews <dir> (sample emails as HTML files)
#  3. API, anchored edits (edits-email1.json, 38 edits in 15 files): visa checklist, holiday details
#     and customise request, sign-up code, password reset, wallet, credit terms, offline payment,
#     group bookings (flights and hotels), partner applications, KYC reminders, corporate trips,
#     login change notice, scheduled reports and the morning briefing move from plain text to BrandedMail.
#  4. Site: email/social/{facebook,instagram,x,linkedin,youtube,whatsapp}.png (footer icons; an icon
#     shows only for a link saved in Admin settings -> Platform settings -> Social links).
#   bash deploy-email1.sh demo|live check|backup|apply|verify
# Upload email1.tgz to ~/deploy-uploads/, then: mkdir -p email1 && tar xzf email1.tgz -C email1
# Rollback: cd <top>/api && tar xzf ~/deploy-backups/email1-<env>/api.tgz \
#             && rm -f app/Domains/Notifications/Services/BrandedMail.php app/Console/Commands/EmailPreviews.php \
#             && php artisan optimize:clear && php artisan view:clear
#           (the icons in <top>/site/email/social can stay; nothing else uses them)
set -euo pipefail
U=$HOME/deploy-uploads/email1
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com; HOST=demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com; HOST=fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$TOP/site
API=$TOP/api
B=$HOME/deploy-backups/email1-$1
REPLACED="resources/views/emails/layout.blade.php app/Domains/Notifications/Services/EmailRenderer.php"
NEW_API="app/Domains/Notifications/Services/BrandedMail.php app/Console/Commands/EmailPreviews.php"
ICONS="facebook instagram x linkedin youtube whatsapp"
EDITS=edits-email1.json
N_EDITS=$(python3 -c "import json,sys;print(len(json.load(open(sys.argv[1]))))" "$U/$EDITS")
EDIT_FILES=$(python3 -c "import json,sys;print(' '.join(sorted({e['file'] for e in json.load(open(sys.argv[1]))})))" "$U/$EDITS")
sha() { sha256sum "$1" | cut -d' ' -f1; }
artisan() { (cd "$API" && "$PHP" artisan "$@"); }
restore() { echo "$1: restoring api.tgz"; tar xzf "$B/api.tgz" -C "$API"; for n in $NEW_API; do rm -f "$API/$n"; done; artisan optimize:clear >/dev/null || true; exit 1; }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-email1 && echo "upload: OK"
    [ -d "$S" ] && [ -f "$API/artisan" ] || { echo "folders $S / $API not found: stop and check"; exit 1; }
    for f in $REPLACED; do
      case "$(sha "$API/$f")" in
        "$(sha "$U/base/$f")") echo "api $f: the version this release replaces, OK";;
        "$(sha "$U/api/$f")") echo "api $f: already this version";;
        *) echo "api $f differs from both versions: stop and check"; exit 1;;
      esac
    done
    for f in $NEW_API; do
      if [ ! -f "$API/$f" ]; then echo "api $f: new file, OK"
      elif [ "$(sha "$API/$f")" = "$(sha "$U/api/$f")" ]; then echo "api $f: already this version"
      else echo "api $f exists with other content: stop and check"; exit 1; fi
    done
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | tail -3 || { echo "api edits: stop and check"; exit 1; }
    [ -f "$API/app/Domains/Cms/Services/LegalDetails.php" ] && echo "api LegalDetails (company address): present" || { echo "LegalDetails missing: legal pages release first"; exit 1; }
    echo "emails take the logo and icons from: $(artisan tinker --execute="echo config('services.platform.site_url') ?: config('app.frontend_url');" 2>/dev/null | tail -1)"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"
    [ -f "$B/api.tgz" ] || { tar czf "$B/api.tgz" -C "$API" $REPLACED $EDIT_FILES; gzip -t "$B/api.tgz"; }
    if [ ! -f "$B/db.sql.gz" ]; then
      # No database change in this release; the dump is the usual safety copy.
      CNF=$(mktemp); DB=$(cd "$API" && "$PHP" "$TOP/tools/write_mycnf.php" "$CNF")
      mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"; rm -f "${CNF:?}"
      echo "db.sql.gz last line: $(zcat "$B/db.sql.gz" | tail -1)"
    fi
    chmod 600 "$B"/*; ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/api.tgz" ] && [ -f "$B/db.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }
    for f in $REPLACED $NEW_API; do mkdir -p "$(dirname "$API/$f")"; cp "$U/api/$f" "$API/$f"; done
    "$PHP" "$U/apply_edits.php" "$API" apply "$EDITS" | tail -2
    for f in $EDIT_FILES $NEW_API app/Domains/Notifications/Services/EmailRenderer.php; do "$PHP" -l "$API/$f" >/dev/null || restore "PHP ERROR in $f"; done
    artisan optimize:clear >/dev/null && artisan view:clear >/dev/null && echo "api caches cleared"
    # Renders every email with this server's real tenant details (sends nothing): stops on any error.
    M=$(artisan tinker --execute="echo App\\Domains\\Tenancy\\Models\\Tenant::where('type','master')->value('id');" 2>/dev/null | tail -1)
    artisan email:previews "$B/previews" --tenant="$M" | tail -1 || restore "EMAIL LAYOUT ERROR"
    mkdir -p "$S/email/social"
    for i in $ICONS; do cp "$U/site/email/social/$i.png" "$S/email/social/$i.png"; done
    chmod 644 "$S"/email/social/*.png
    echo APPLY-OK;;
  verify)
    ok=1
    for f in $REPLACED $NEW_API; do [ "$(sha "$API/$f")" = "$(sha "$U/api/$f")" ] && echo "api $f: in place" || { echo "api $f: not this version"; ok=0; }; done
    n=$("$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -c "already done" || true)
    [ "$n" = "$N_EDITS" ] && echo "api edits: $n of $N_EDITS in place" || { echo "api edits: $n of $N_EDITS in place"; ok=0; }
    left=$(grep -rlE '^\s*(\\Illuminate\\Support\\Facades\\)?Mail::raw\(' "$API/app" || true)
    [ -z "$left" ] && echo "api: no plain-text Mail::raw senders left" || echo "api: still Mail::raw in: $left"
    M=$(artisan tinker --execute="echo App\\Domains\\Tenancy\\Models\\Tenant::where('type','master')->value('id');" 2>/dev/null | tail -1)
    r=$(artisan email:previews /tmp/email1-verify --tenant="$M" 2>&1 | tail -1); echo "api: $r"
    case "$r" in *"previews written"*) ;; *) ok=0;; esac
    grep -q "Warm regards" /tmp/email1-verify/tenant-visa_checklist.html && echo "api: visa checklist renders with the signature" || ok=0
    grep -o 'email/social/[a-z]*\.png' /tmp/email1-verify/tenant-visa_checklist.html | sort -u | tr '\n' ' ' | sed 's/^/social icons in this site'"'"'s emails: /'; echo
    rm -rf /tmp/email1-verify
    for i in $ICONS; do
      c=$(curl -s -o /dev/null -w '%{http_code} %{content_type}' "https://$HOST/email/social/$i.png"); echo "$c https://$HOST/email/social/$i.png"
      case "$c" in "200 image/png"*) ;; *) ok=0;; esac
    done
    for u in "https://$HOST/" "https://$HOST/logo-light.png"; do
      c=$(curl -s -o /dev/null -w '%{http_code}' "$u"); echo "$c $u"; [ "$c" = 200 ] || ok=0
    done
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
