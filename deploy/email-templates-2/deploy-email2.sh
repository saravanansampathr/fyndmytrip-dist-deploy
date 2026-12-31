#!/bin/bash
# FyndMyTrip email-templates-2 (Dec 31 2026): every email in one branded layout, with
# Saravanan's changes of Dec 31: no phone number in the signature (a "Chat with us or get
# help" button to the website's contact page with the chat open, new tab), and the same
# wordmark with TM in the email header and footer, ticket/voucher footers and the storefront.
# Installs over a server with or without email-templates-1. No database change. Sends nothing.
#
#  1. API, replaced whole (checked against the version it replaces: base0 = before email
#     templates, base1 = email-templates-1):
#       resources/views/emails/layout.blade.php, app/Domains/Notifications/Services/EmailRenderer.php,
#       app/Domains/Notifications/Services/BrandedMail.php (new on a server without email-templates-1),
#       app/Console/Commands/EmailPreviews.php (php artisan email:previews <dir>, new likewise)
#  2. API, anchored edits: edits-api-full.json (40 edits in 17 files) on a server without
#     email-templates-1, or edits-api-after1.json (4 edits) on top of it. The built-in emails
#     (visa checklist, holiday details and customise request, sign-up code, password reset,
#     wallet, credit terms, offline payment, group bookings, partner applications, KYC reminders,
#     corporate trips, login change, reports, briefing) send through BrandedMail; the built-in
#     message texts (config/notification_templates.php) point to the website chat, not a phone; the PDF footer
#     strip (pdf/partials/brand-footer.blade.php) shows the header's logo.
#  3. Site: email/social/*.png (footer icons, shown only for links saved in Admin settings ->
#     Platform settings -> Social links); fmt-assistant.js: ?chat=1 or #chat opens the chat
#     (edits-site.json), new ?v= in index.html and seo/shell.html.
#  4. Storefront (site/store, if present): FyndMyTrip's wordmark with TM in header and footer on
#     FyndMyTrip's own hosts, and the same chat link. One edits file per storefront file
#     (edits-store-chrome.json, edits-store-polish.json, edits-store-assistant.json); a file this
#     server doesn't have is skipped (the storefront may load the site's own /fmt-assistant.js).
#   bash deploy-email2.sh demo|live check|backup|apply|verify
# Upload email2.tgz to ~/deploy-uploads/, then: mkdir -p email2 && tar xzf email2.tgz -C email2
# Rollback: cd <top>/api && tar xzf ~/deploy-backups/email2-<env>/api.tgz && php artisan optimize:clear && php artisan view:clear
#             (on a server that had no email-templates-1, also: rm -f app/Domains/Notifications/Services/BrandedMail.php app/Console/Commands/EmailPreviews.php)
#           cd <top>/site && tar xzf ~/deploy-backups/email2-<env>/site.tgz
set -euo pipefail
U=$HOME/deploy-uploads/email2
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com; HOST=demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com; HOST=fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
S=$TOP/site
API=$TOP/api
B=$HOME/deploy-backups/email2-$1
REPLACED="resources/views/emails/layout.blade.php app/Domains/Notifications/Services/EmailRenderer.php"
ADDED="app/Domains/Notifications/Services/BrandedMail.php app/Console/Commands/EmailPreviews.php"
ICONS="facebook instagram x linkedin youtube whatsapp"
JS=fmt-assistant.js
STORE=""; [ -d "$S/store" ] && STORE="$S/store"
# storefront file -> its edits (only the files this server has)
STORE_EDITS="js/chrome.js:edits-store-chrome.json css/polish.css:edits-store-polish.json js/$JS:edits-store-assistant.json"
store_present() { for p in $STORE_EDITS; do [ -f "$STORE/${p%%:*}" ] && echo "$p"; done; }
sha() { sha256sum "$1" | cut -d' ' -f1; }
artisan() { (cd "$API" && "$PHP" artisan "$@"); }
# Which API edits: on top of email-templates-1 (BrandedMail.php is that release's), or the full set.
if [ -f "$API/app/Domains/Notifications/Services/BrandedMail.php" ] && [ "$(sha "$API/app/Domains/Notifications/Services/BrandedMail.php")" != "$(sha "$U/api/app/Domains/Notifications/Services/BrandedMail.php")" ]; then
  EDITS=edits-api-after1.json; HAD1=yes
elif [ -f "$API/app/Domains/Notifications/Services/BrandedMail.php" ]; then
  EDITS=$(cat "$B/edits-used" 2>/dev/null || echo edits-api-full.json); HAD1=$(cat "$B/had1" 2>/dev/null || echo no)
else
  EDITS=edits-api-full.json; HAD1=no
fi
N_EDITS=$(python3 -c "import json,sys;print(len(json.load(open(sys.argv[1]))))" "$U/$EDITS")
EDIT_FILES=$(python3 -c "import json,sys;print(' '.join(sorted({e['file'] for e in json.load(open(sys.argv[1]))})))" "$U/$EDITS")
master_id() { artisan tinker --execute="echo App\\Domains\\Tenancy\\Models\\Tenant::where('type','master')->value('id');" 2>/dev/null | tail -1; }
restore_api() { echo "$1: restoring api.tgz"; tar xzf "$B/api.tgz" -C "$API"; [ "$HAD1" = no ] && for n in $ADDED; do rm -f "$API/$n"; done; artisan optimize:clear >/dev/null || true; exit 1; }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-email2 && echo "upload: OK"
    [ -d "$S" ] && [ -f "$API/artisan" ] || { echo "folders $S / $API not found: stop and check"; exit 1; }
    echo "email-templates-1 on this server: $HAD1 (API edits: $EDITS)"
    for f in $REPLACED; do
      case "$(sha "$API/$f")" in
        "$(sha "$U/base0/$f")") echo "api $f: the pre-email-templates version, OK";;
        "$(sha "$U/base1/$f")") echo "api $f: the email-templates-1 version, OK";;
        "$(sha "$U/api/$f")") echo "api $f: already this version";;
        *) echo "api $f differs from all known versions: stop and check"; exit 1;;
      esac
    done
    for f in $ADDED; do
      if [ ! -f "$API/$f" ]; then echo "api $f: new file, OK"
      elif [ "$(sha "$API/$f")" = "$(sha "$U/api/$f")" ]; then echo "api $f: already this version"
      elif [ "$(sha "$API/$f")" = "$(sha "$U/base1/$f")" ]; then echo "api $f: the email-templates-1 version, OK"
      else echo "api $f exists with other content: stop and check"; exit 1; fi
    done
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | tail -2 || { echo "api edits: stop and check"; exit 1; }
    "$PHP" "$U/apply_edits.php" "$S" check edits-site.json | tail -1 || { echo "site $JS: stop and check"; exit 1; }
    if [ -n "$STORE" ]; then
      for p in $STORE_EDITS; do
        if [ -f "$STORE/${p%%:*}" ]; then "$PHP" "$U/apply_edits.php" "$STORE" check "${p#*:}" | tail -1 | sed "s#^#storefront ${p%%:*}: #" || { echo "storefront ${p%%:*}: stop and check"; exit 1; }
        else echo "storefront ${p%%:*}: not on this server, skipped"; fi
      done
    else echo "storefront: no site/store folder here, skipped"; fi
    echo "emails take the logo and icons from: $(artisan tinker --execute="echo config('services.platform.site_url') ?: config('app.frontend_url');" 2>/dev/null | tail -1)"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"
    echo "$EDITS" > "$B/edits-used"; echo "$HAD1" > "$B/had1"
    EXIST=""; for f in $ADDED; do [ -f "$API/$f" ] && EXIST="$EXIST $f"; done
    [ -f "$B/api.tgz" ] || { tar czf "$B/api.tgz" -C "$API" $REPLACED $EDIT_FILES $EXIST; gzip -t "$B/api.tgz"; }
    SITEF="index.html seo/shell.html $JS"; [ -n "$STORE" ] && for p in $(store_present); do SITEF="$SITEF store/${p%%:*}"; done
    [ -f "$B/site.tgz" ] || { (cd "$S" && tar czf "$B/site.tgz" $SITEF); gzip -t "$B/site.tgz"; }
    if [ ! -f "$B/db.sql.gz" ]; then
      # No database change in this release; the dump is the usual safety copy.
      CNF=$(mktemp); DB=$(cd "$API" && "$PHP" "$TOP/tools/write_mycnf.php" "$CNF")
      mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"; rm -f "${CNF:?}"
      echo "db.sql.gz last line: $(zcat "$B/db.sql.gz" | tail -1)"
    fi
    chmod 600 "$B"/*; ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/api.tgz" ] && [ -f "$B/site.tgz" ] && [ -f "$B/db.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }
    for f in $REPLACED $ADDED; do mkdir -p "$(dirname "$API/$f")"; cp "$U/api/$f" "$API/$f"; done
    "$PHP" "$U/apply_edits.php" "$API" apply "$EDITS" | tail -1
    for f in $EDIT_FILES $ADDED app/Domains/Notifications/Services/EmailRenderer.php; do
      case "$f" in *.php) [[ "$f" == *.blade.php ]] || "$PHP" -l "$API/$f" >/dev/null || restore_api "PHP ERROR in $f";; esac
    done
    artisan optimize:clear >/dev/null && artisan view:clear >/dev/null && echo "api caches cleared"
    # Renders every email with this server's real tenant details (sends nothing): stops on any error.
    artisan email:previews "$B/previews" --tenant="$(master_id)" | tail -1 || restore_api "EMAIL LAYOUT ERROR"
    mkdir -p "$S/email/social"
    for i in $ICONS; do cp "$U/site/email/social/$i.png" "$S/email/social/$i.png"; done
    chmod 644 "$S"/email/social/*.png
    "$PHP" "$U/apply_edits.php" "$S" apply edits-site.json | tail -1
    NEWV=$(sha "$S/$JS" | cut -c1-8)
    for f in index.html seo/shell.html; do [ -f "$S/$f" ] && sed -i -E "s#$JS\?v=[0-9a-f]+#$JS?v=$NEWV#g" "$S/$f"; done
    echo "site: $JS v=$NEWV"
    if [ -n "$STORE" ]; then for p in $(store_present); do "$PHP" "$U/apply_edits.php" "$STORE" apply "${p#*:}" | tail -1 | sed "s#^#storefront ${p%%:*}: #"; done; fi
    if command -v node >/dev/null; then
      node --check "$S/$JS" || { echo "SITE JS ERROR: restoring site.tgz"; (cd "$S" && tar xzf "$B/site.tgz"); exit 1; }
    fi
    echo APPLY-OK;;
  verify)
    ok=1
    for f in $REPLACED $ADDED; do [ "$(sha "$API/$f")" = "$(sha "$U/api/$f")" ] && echo "api $f: in place" || { echo "api $f: not this version"; ok=0; }; done
    n=$("$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -c "already done" || true)
    [ "$n" = "$N_EDITS" ] && echo "api edits: $n of $N_EDITS in place" || { echo "api edits: $n of $N_EDITS in place"; ok=0; }
    left=$(grep -rlE '^\s*(\\Illuminate\\Support\\Facades\\)?Mail::raw\(' "$API/app" || true)
    [ -z "$left" ] && echo "api: no plain-text Mail::raw senders left" || echo "api: still Mail::raw in: $left"
    r=$(artisan email:previews /tmp/email2-verify --tenant="$(master_id)" 2>&1 | tail -1); echo "api: $r"
    case "$r" in *"previews written"*) ;; *) ok=0;; esac
    V=/tmp/email2-verify/tenant-visa_checklist.html
    grep -q "Warm regards" "$V" && grep -q "contact-us?chat=1" "$V" && echo "api: visa checklist has the signature and the chat button" || { echo "api: signature check failed"; ok=0; }
    grep -q 'href="tel:' "$V" && { echo "api: a phone link is still in the email"; ok=0; } || echo "api: no phone number in the signature"
    grep -o 'email/social/[a-z]*\.png' "$V" | sort -u | tr '\n' ' ' | sed 's/^/social icons in this site'"'"'s emails: /'; echo
    rm -rf /tmp/email2-verify
    n=$("$PHP" "$U/apply_edits.php" "$S" check edits-site.json | grep -c "already done" || true); echo "site $JS edits: $n of 2 in place"; [ "$n" = 2 ] || ok=0
    NEWV=$(sha "$S/$JS" | cut -c1-8); grep -q "$JS?v=$NEWV" "$S/index.html" && echo "site: $JS new version loaded" || { echo "site: $JS version not updated"; ok=0; }
    if [ -n "$STORE" ]; then for p in $(store_present); do
      want=$(python3 -c "import json,sys;print(len(json.load(open(sys.argv[1]))))" "$U/${p#*:}")
      n=$("$PHP" "$U/apply_edits.php" "$STORE" check "${p#*:}" | grep -c "already done" || true)
      echo "storefront ${p%%:*}: $n of $want edits in place"; [ "$n" = "$want" ] || ok=0
    done; fi
    for i in $ICONS; do
      c=$(curl -s -o /dev/null -w '%{http_code} %{content_type}' "https://$HOST/email/social/$i.png"); echo "$c https://$HOST/email/social/$i.png"
      case "$c" in "200 image/png"*) ;; *) ok=0;; esac
    done
    for u in "https://$HOST/" "https://$HOST/logo.png" "https://$HOST/logo-light.png" "https://$HOST/contact-us" "https://$HOST/$JS?v=$NEWV"; do
      c=$(curl -s -o /dev/null -w '%{http_code}' "$u"); echo "$c $u"; [ "$c" = 200 ] || ok=0
    done
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
