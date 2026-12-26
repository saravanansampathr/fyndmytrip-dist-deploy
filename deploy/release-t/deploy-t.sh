#!/bin/bash
# FyndMyTrip release t (Dec 23 2026): visa fee + FyndMyTrip charge + GST on every visa.
#  - New table visa_country_fees with the official embassy fee per country (48 of 201 confirmed
#    from embassy and government sites; the rest stay "plus the embassy visa fee").
#  - CRM → Visa fees by country (/admin/visa-fees) for the visa team to edit them.
#  - CRM visas with no embassy fee get their country's fee and are repriced by the visa rule
#    (embassy fee + service charge + GST on it), so the cards show the split.
#  - Website: visa cards, country tiles and popups show the three parts.
#   bash deploy-t.sh demo|live check|backup|api|fees-plan|fees|site
# Upload into ~/deploy-uploads/dec20/: this script, SHA256SUMS20, api-t.zip, site-<env>-t.zip
# Rollback: cd ~ && tar xzf deploy-backups/t-<env>/site.tgz && tar xzf deploy-backups/t-<env>/api.tgz
#   and restore deploy-backups/t-<env>/db.sql.gz for the prices.
set -euo pipefail
U=$HOME/deploy-uploads/dec20
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=api-demo.fyndmytrip.in; SZ=site-demo-t.zip; MAN=site-demo.sha256;;
  live) SITE=fyndmytrip.com;      API=api.fyndmytrip.com;     SZ=site-live-t.zip; MAN=site-live.sha256;;
  *) echo "usage: $0 demo|live check|backup|api|fees-plan|fees|site"; exit 1;;
esac
B=$HOME/deploy-backups/t-$1
CTRL=app/Http/Controllers/Api/VisaProductSearchController.php
CTRL_BASE=7d003cc4726e37492d419b7861596fb27b165f98c0a4eaa282526881d65555d8
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --ignore-missing SHA256SUMS20 && [ -f "$SZ" ] && [ -f api-t.zip ]
    [ "$(sha256sum "$HOME/$API/$CTRL" | cut -d' ' -f1)" = "$CTRL_BASE" ] && echo "$CTRL: OK" || { echo "$CTRL differs from the expected version: stop and check"; exit 1; }
    grep -q "Route::apiResource('visa-products'" "$HOME/$API/routes/api.php" && echo "routes: OK"
    [ ! -e "$HOME/$API/app/Domains/Visa/Models/VisaCountryFee.php" ] && echo "new files: not there yet (OK)"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"; cd "$HOME"
    tar czf "$B/site.tgz" --exclude="$SITE/img" "$SITE" && tar czf "$B/api.tgz" "$API/$CTRL" "$API/routes/api.php"
    CNF="$(mktemp)"; trap 'rm -f "$CNF"' EXIT
    DB="$(cd "$HOME/$API" && php "$HOME/deploy-uploads/testusers/write_mycnf.php" "$CNF")"
    mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"
    gzip -t "$B/site.tgz" "$B/api.tgz"; gunzip -c "$B/db.sql.gz" | tail -1 | grep -q 'Dump completed' || { echo "database backup incomplete"; exit 1; }
    ls -la "$B"; echo BACKUP-OK;;
  api)
    [ -f "$B/db.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }
    cd "$HOME/$API" && unzip -o -q "$U/api-t.zip"
    if ! grep -q "visa-country-fees" routes/api.php; then
      perl -0pi -e "s|(        Route::apiResource\('visa-products', VisaProductController::class\)->only\(\['index', 'store', 'update', 'destroy'\]\);\n)|\$1        // Embassy visa fee per country (CRM → Visa fees by country).\n        Route::get('/admin/visa-country-fees', [\\\\App\\\\Http\\\\Controllers\\\\Api\\\\VisaCountryFeeController::class, 'index']);\n        Route::put('/admin/visa-country-fees/{cc}', [\\\\App\\\\Http\\\\Controllers\\\\Api\\\\VisaCountryFeeController::class, 'update'])->where('cc', '[A-Za-z]{2}');\n|" routes/api.php
    fi
    grep -n "visa-country-fees" routes/api.php
    php -l routes/api.php && php artisan migrate --force && php artisan optimize:clear >/dev/null && echo API-OK;;
  fees-plan) cd "$HOME/$API" && php artisan visa:import-country-fees --products;;
  fees) cd "$HOME/$API" && php artisan visa:import-country-fees --apply --products && echo FEES-OK;;
  site)
    [ -f "$B/site.tgz" ] || { echo "RUN backup FIRST"; exit 1; }
    cd "$HOME/$SITE" && unzip -o -q "$U/$SZ"
    BAD=$(sha256sum -c --quiet "$MAN" 2>&1 | grep -v ': OK' || true); rm -f "$MAN"
    if [ -n "$BAD" ]; then echo "SITE FILES THAT DIFFER:"; echo "$BAD" | head -40; else echo SITE-OK; fi;;
  *) echo "usage: $0 demo|live check|backup|api|fees-plan|fees|site"; exit 1;;
esac
