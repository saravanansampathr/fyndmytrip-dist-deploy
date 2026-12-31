#!/bin/bash
# FyndMyTrip visa-fees-2 (Dec 31 2026): updated embassy fees and an applyable visa for every
# country with a confirmed fee.
#  - database/data/visa_country_fees.json: embassy fees re-checked 28 Dec 2026 (73 countries change;
#    low-confidence countries kept as they were). Fixed government parts paid with the visa are
#    included (Canada biometrics, New Zealand levies, Malaysia eVISA processing, UAE VAT, Morocco charge).
#  - visa:import-country-fees gains --create-products (one CRM visa per country with an official fee
#    and no visa yet: type, stay, validity, processing and documents from resources/visa/checklists.json,
#    price = embassy fee + service charge from config/visa.php + 18% GST on the service charge), and
#    --products now also moves visas still on the previously imported fee to the new one, keeping
#    their service charge. Visas and fees edited by hand in the CRM are never touched.
# No database structure change.
#   bash deploy-visafees2.sh demo|live check|backup|plan|apply|verify
# Upload visafees2.tgz to ~/deploy-uploads/, then: mkdir -p visafees2 && tar xzf visafees2.tgz -C visafees2
# Rollback: cd <top>/api && tar xzf ~/deploy-backups/visafees2-<env>/api.tgz && rm -f app/Domains/Visa/Services/VisaCatalogueProduct.php
#   then restore the visa_products and visa_country_fees tables from ~/deploy-backups/visafees2-<env>/db.sql.gz
set -euo pipefail
U=$HOME/deploy-uploads/visafees2
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) TOP=$HOME/demo.fyndmytrip.com; HOST=demo.fyndmytrip.com; APIHOST=api-demo.fyndmytrip.com;;
  live) TOP=$HOME/fyndmytrip.com; HOST=fyndmytrip.com; APIHOST=api.fyndmytrip.com;;
  *) echo "usage: $0 demo|live check|backup|plan|apply|verify"; exit 1;;
esac
API=$TOP/api
B=$HOME/deploy-backups/visafees2-$1
REPLACED="app/Console/Commands/ImportVisaCountryFees.php database/data/visa_country_fees.json"
NEW="app/Domains/Visa/Services/VisaCatalogueProduct.php"
sha() { sha256sum "$1" | cut -d' ' -f1; }
artisan() { (cd "$API" && "$PHP" artisan "$@"); }
counts() { artisan tinker --execute="echo 'visas '.App\\Domains\\Visa\\Models\\VisaProduct::withoutGlobalScopes()->count().', active platform visas '.App\\Domains\\Visa\\Models\\VisaProduct::withoutGlobalScopes()->whereNull('tenant_id')->where('status','active')->count().', countries with a visa '.App\\Domains\\Visa\\Models\\VisaProduct::withoutGlobalScopes()->distinct()->count('destination_country');" 2>&1 | tail -1; }

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-visafees2 && echo "upload: OK"
    [ -f "$API/artisan" ] || { echo "$API not found: stop and check"; exit 1; }
    [ -f "$API/resources/visa/checklists.json" ] && echo "api resources/visa/checklists.json: present" || { echo "visa catalogue missing on this server: stop"; exit 1; }
    for f in $REPLACED; do
      case "$(sha "$API/$f")" in
        "$(sha "$U/base/$f")") echo "api $f: the version this release replaces, OK";;
        "$(sha "$U/api/$f")") echo "api $f: already this version";;
        *) echo "api $f differs from both versions: stop and check"; exit 1;;
      esac
    done
    for f in $NEW; do
      if [ ! -f "$API/$f" ]; then echo "api $f: new file, OK"
      elif [ "$(sha "$API/$f")" = "$(sha "$U/api/$f")" ]; then echo "api $f: already this version"
      else echo "api $f exists with other content: stop and check"; exit 1; fi
    done
    echo "now: $(counts)"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"
    [ -f "$B/api.tgz" ] || { tar czf "$B/api.tgz" -C "$API" $REPLACED; gzip -t "$B/api.tgz"; }
    if [ ! -f "$B/db.sql.gz" ]; then
      CNF=$(mktemp); DB=$(cd "$API" && "$PHP" "$TOP/tools/write_mycnf.php" "$CNF")
      mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"; rm -f "${CNF:?}"
      echo "db.sql.gz last line: $(zcat "$B/db.sql.gz" | tail -1)"
    fi
    chmod 600 "$B"/*; ls -la "$B"; echo BACKUP-OK;;
  plan)
    # Shows every change with the new code from the upload folder, changing nothing on the server.
    [ -f "$B/api.tgz" ] && [ -f "$B/db.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }
    for f in $REPLACED $NEW; do mkdir -p "$(dirname "$API/$f")"; cp "$U/api/$f" "$API/$f"; done
    artisan optimize:clear >/dev/null
    artisan visa:import-country-fees --products --create-products
    echo PLAN-SHOWN;;
  apply)
    [ -f "$B/api.tgz" ] && [ -f "$B/db.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }
    for f in $REPLACED $NEW; do mkdir -p "$(dirname "$API/$f")"; cp "$U/api/$f" "$API/$f"; done
    for f in app/Console/Commands/ImportVisaCountryFees.php $NEW; do "$PHP" -l "$API/$f" >/dev/null || { echo "PHP ERROR in $f: restoring"; tar xzf "$B/api.tgz" -C "$API"; rm -f "$API/$NEW"; exit 1; }; done
    artisan optimize:clear >/dev/null && echo "api caches cleared"
    artisan visa:import-country-fees --apply --products --create-products
    echo "now: $(counts)"
    echo APPLY-OK;;
  verify)
    ok=1
    for f in $REPLACED $NEW; do [ "$(sha "$API/$f")" = "$(sha "$U/api/$f")" ] && echo "api $f: in place" || { echo "api $f: not this version"; ok=0; }; done
    echo "now: $(counts)"
    left=$(artisan visa:import-country-fees --products --create-products 2>&1 | grep -E "price .* -> |: .* = " | grep -vc "left as is" || true)
    [ "$left" = 0 ] && echo "nothing left to change" || { echo "$left changes still pending"; ok=0; }
    for cc in RU DE AU; do
      n=$(curl -s "https://$APIHOST/api/visa?destination_country=$cc" | python3 -c "import json,sys;d=json.load(sys.stdin);print(len(d.get('data',[])))" 2>/dev/null || echo 0)
      echo "$cc visas on the site: $n"; [ "$n" -ge 1 ] || ok=0
    done
    for u in "https://$HOST/" "https://$HOST/visa"; do
      c=$(curl -s -o /dev/null -w '%{http_code}' "$u"); echo "$c $u"; [ "$c" = 200 ] || ok=0
    done
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|plan|apply|verify"; exit 1;;
esac
