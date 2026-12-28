#!/bin/bash
# FyndMyTrip TripJack + partner API 1 (Dec 28 2026). API only; the website is not touched.
#  Safe to run again: the backup keeps the first copy, done edits are skipped.
#  TripJack (draft PRs 89 and 90): flights, hotels, insurance, buses and cabs through one
#    adapter (app/Domains/Suppliers/Adapters/TripJack*), fare check before a paid flight
#    booking, GST address fields. Nothing changes for any account until a TripJack
#    connection with keys is saved and switched on in Admin -> Suppliers.
#    Migration 000195 points the TRIPJACK catalog row at the new adapter.
#  Partner API (/api/partner/v1): test and live keys (PARTNER_API_ENVIRONMENT; demo = test),
#    an optional list of server addresses per key, and Idempotency-Key on hold, confirm and
#    cancel so a resent request never books or pays twice. The docs page (/docs) gets its
#    own Content-Security-Policy so Redoc loads. Migration 000196 adds two columns
#    and the table partner_idempotency_keys.
#  New files are copied whole (new-files.txt). Shared files get anchored edits
#  (edits-tjp1.json), so other releases' changes to them stay. docs/partner-api.openapi.json
#  is replaced only if the server still has the base version (BASE-SHA256-tjp1).
#   bash deploy-tjp1.sh demo|live check|backup|apply|verify
# Upload tjp1.tgz to ~/deploy-uploads/, then: mkdir -p tjp1 && tar xzf tjp1.tgz -C tjp1
# Rollback: cd <api folder> && php artisan migrate:rollback --step=2 --force (only if apply ran
#   both migrations and nothing newer), then tar xzf ~/deploy-backups/tjp1-<env>/api.tgz,
#   remove the files in ~/deploy-backups/tjp1-<env>/new-files.txt, php artisan optimize:clear.
set -euo pipefail
U=$HOME/deploy-uploads/tjp1
PHP=/opt/cpanel/ea-php85/root/usr/bin/php; [ -x "$PHP" ] || PHP=$(command -v php)
case "${1:-}" in
  demo) API=$HOME/api-demo.fyndmytrip.in; PENV=test;;
  live) API=$HOME/api.fyndmytrip.com;     PENV=live;;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
B=$HOME/deploy-backups/tjp1-$1
EDITS=edits-tjp1.json
DOC=docs/partner-api.openapi.json
NEW=$(cat "$U/new-files.txt")
EDIT_FILES=$(python3 -c "import json,sys;print(' '.join(sorted({e['file'] for e in json.load(open(sys.argv[1]))})))" "$U/$EDITS")
sha() { sha256sum "$1" | cut -d' ' -f1; }
base_sha() { awk -v f="$1" '$2==f{print $1}' "$U/BASE-SHA256-tjp1"; }
pending() { (cd "$API" && "$PHP" artisan migrate:status --pending 2>/dev/null || "$PHP" artisan migrate:status) | grep -E '^\s*[0-9]{4}_' | grep -iE 'pending' | awk '{print $1}' || true; }
doc_state() {
  if [ "$(sha "$API/$DOC")" = "$(sha "$U/api-changed/$DOC")" ]; then echo new
  elif [ "$(sha "$API/$DOC")" = "$(base_sha $DOC)" ]; then echo base
  else echo other; fi
}

case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS-tjp1 && echo "upload: OK"
    for f in $NEW; do
      if [ ! -f "$API/$f" ]; then echo "new: $f"
      elif [ "$(sha "$API/$f")" = "$(sha "$U/api/$f")" ]; then echo "already this version: $f"
      else echo "$f exists with other content: stop and check"; exit 1; fi
    done
    for n in 000195 000196; do
      c=$(find "$API/database/migrations" -name "*_${n}_*.php" ! -name '*tripjack_all_products*' ! -name '*partner_api_test_keys*' | wc -l)
      [ "$c" = 0 ] || { echo "another migration already uses number $n: stop and check"; exit 1; }
    done
    "$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | tail -12 || { echo "api edits: stop and check"; exit 1; }
    echo "partner API docs: server has the $(doc_state) version"
    P=$(pending | tr '\n' ' ')
    echo "migrations waiting on the server now: ${P:-none}"
    [ -z "$P" ] || { echo "other migrations are waiting: stop and check (apply would run them too)"; exit 1; }
    grep -E '^(PARTNER_API_ENVIRONMENT|TRIPJACK_ENV|TRIPJACK_API_BASE_URL)=' "$API/.env" | sed 's/=.*/=(set)/' || true
    grep -qE '^TRIPJACK_API_KEY=.+' "$API/.env" && echo "TRIPJACK_API_KEY in .env: set" || echo "TRIPJACK_API_KEY in .env: empty"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B" && chmod 700 "$B"
    [ -f "$B/api.tgz" ] || { tar czf "$B/api.tgz" -C "$API" $EDIT_FILES $DOC .env; gzip -t "$B/api.tgz"; }
    [ -f "$B/new-files.txt" ] || (cd "$API" && for f in $NEW; do [ -f "$f" ] || echo "$f"; done) > "$B/new-files.txt"
    if [ ! -f "$B/db.sql.gz" ]; then
      CNF="$(mktemp)"; trap 'rm -f "$CNF"' EXIT
      DB="$(cd "$API" && "$PHP" "$U/write_mycnf.php" "$CNF")"
      mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --no-tablespaces "$DB" | gzip > "$B/db.sql.gz"
      gunzip -c "$B/db.sql.gz" | tail -1 | grep -q 'Dump completed' || { rm -f "$B/db.sql.gz"; echo "database backup incomplete"; exit 1; }
    fi
    ls -la "$B"; echo BACKUP-OK;;
  apply)
    [ -f "$B/api.tgz" ] && [ -f "$B/db.sql.gz" ] && [ -f "$B/new-files.txt" ] || { echo "RUN backup FIRST"; exit 1; }
    restore() { echo "$1: restoring api.tgz"; tar xzf "$B/api.tgz" -C "$API"; (cd "$API" && xargs -r rm -f < "$B/new-files.txt"); exit 1; }
    for f in $NEW; do mkdir -p "$API/$(dirname "$f")"; cp "$U/api/$f" "$API/$f"; done
    "$PHP" "$U/apply_edits.php" "$API" apply "$EDITS" | tail -2
    [ "$(doc_state)" = base ] && cp "$U/api-changed/$DOC" "$API/$DOC" && echo "partner API docs: updated"
    for f in $EDIT_FILES $NEW; do case "$f" in *.php) "$PHP" -l "$API/$f" >/dev/null || restore "PHP ERROR in $f";; esac; done
    if ! grep -q '^PARTNER_API_ENVIRONMENT=' "$API/.env"; then
      printf '\n# Partner API keys: test on the demo server, live on the live server\nPARTNER_API_ENVIRONMENT=%s\n' "$PENV" >> "$API/.env"
      echo ".env: PARTNER_API_ENVIRONMENT=$PENV added"
    fi
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null && "$PHP" artisan route:list --path=partner >/dev/null) || restore "THE API DOES NOT START"
    (cd "$API" && "$PHP" artisan migrate --force) || { echo "MIGRATION FAILED: code stays, check the message above"; exit 1; }
    (cd "$API" && "$PHP" artisan optimize:clear >/dev/null) && echo "api caches cleared"
    echo APPLY-OK;;
  verify)
    ok=1
    for f in $NEW; do [ "$(sha "$API/$f")" = "$(sha "$U/api/$f")" ] || { echo "missing or different: $f"; ok=0; }; done
    echo "new files checked: $(echo $NEW | wc -w)"
    n=$("$PHP" "$U/apply_edits.php" "$API" check "$EDITS" | grep -c "already done" || true)
    t=$(python3 -c "import json,sys;print(len(json.load(open(sys.argv[1]))))" "$U/$EDITS")
    [ "$n" = "$t" ] && echo "api edits: $n of $t in place" || { echo "api edits: $n of $t in place"; ok=0; }
    echo "partner API docs: $(doc_state) version"
    P=$(pending | tr '\n' ' '); [ -z "$P" ] && echo "migrations: none waiting" || { echo "migrations waiting: $P"; ok=0; }
    cd "$API"
    "$PHP" artisan tinker --execute='echo "env=".config("partner_api.environment")." tripjack=".(DB::table("suppliers")->where("code","TRIPJACK")->value("adapter_class"))." cols=".(Schema::hasColumns("api_partner_credentials",["environment","allowed_ips"])?"yes":"no")." idem=".(Schema::hasTable("partner_idempotency_keys")?"yes":"no").PHP_EOL;' 2>/dev/null | tail -1
    [ "$("$PHP" artisan tinker --execute='echo config("partner_api.environment");' 2>/dev/null | tail -1)" = "$PENV" ] && echo "partner key environment: $PENV" || { echo "partner key environment is not $PENV"; ok=0; }
    "$PHP" artisan route:list --path=partner/v1 2>/dev/null | grep -c 'partner/v1' | sed 's/^/partner routes: /' || true
    "$PHP" artisan route:list --path=partner/v1/flights/hold -v 2>/dev/null | grep -q -i idempot && echo "hold: retry guard on" || echo "hold: retry guard not listed by route:list (checked by edits above)"
    [ $ok = 1 ] && echo VERIFY-OK || { echo VERIFY-FAILED; exit 1; };;
  *) echo "usage: $0 demo|live check|backup|apply|verify"; exit 1;;
esac
