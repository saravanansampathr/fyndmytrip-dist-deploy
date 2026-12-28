#!/bin/bash
# FyndMyTrip release q (Dec 23 2026): FyndMyTrip's own photos.
#  - 14 Indian city photos on the route and destination tiles (site files, img/places/)
#  - 109 holiday place photos: each becomes the cover of the packages in that place that have no
#    photo we can show (artisan holiday:own-photos, release p). No schema change.
#   bash deploy-q.sh demo|live check|backup|site|photos-dry|photos
# Upload into ~/deploy-uploads/dec20/: this script, SHA256SUMS17, site-<env>-q.zip, hp01.zip ... hp18.zip,
# ImportOwnHolidayPhotos.php
# Rollback:
#   site:   cd ~ && tar xzf deploy-backups/q-<env>/site.tgz
#   photos: gunzip -c deploy-backups/q-<env>/db.sql.gz | mysql <database>   (restores package covers);
#           the photo files in storage/app/public/holiday-media/own/ can stay or be removed
set -euo pipefail
U=$HOME/deploy-uploads/dec20
case "${1:-}" in
  demo) SITE=demo.fyndmytrip.com; API=api-demo.fyndmytrip.in; SZ=site-demo-q.zip; MAN=site-demo.sha256;;
  live) SITE=fyndmytrip.com;      API=api.fyndmytrip.com;     SZ=site-live-q.zip; MAN=site-live.sha256;;
  *) echo "usage: $0 demo|live check|backup|site|photos-dry|photos"; exit 1;;
esac
B=$HOME/deploy-backups/q-$1
P=$U/holiday-photos-q
case "${2:-}" in
  check)
    cd "$U" && sha256sum -c --quiet SHA256SUMS17 && echo FILES-OK
    ls -d "$HOME/$SITE" "$HOME/$API/artisan"
    # importer fix: compares cover and gallery by storage path (release p version missed one package)
    cp "$U/ImportOwnHolidayPhotos.php" "$HOME/$API/app/Console/Commands/ImportOwnHolidayPhotos.php"
    (cd "$HOME/$API" && php artisan list holiday 2>/dev/null | grep -q own-photos) && echo "importer: OK" || { echo "IMPORTER MISSING (release p not applied)"; exit 1; }
    rm -rf "$P" && mkdir -p "$P" && for z in "$U"/hp*.zip; do unzip -q -o "$z" -d "$P"; done
    # Fiji package 1552 has no city, so the place photo the sheet gave it (Nadi) goes on by its own name
    cp "$P/place-nadi.jpg" "$P/fun-in-fiji-with-novotel-nadi.jpg"
    echo "holiday photos: $(ls "$P" | wc -l)"
    echo CHECK-OK;;
  backup)
    mkdir -p "$B"; cd "$HOME"
    tar czf "$B/site.tgz" --exclude="$SITE/img/visa" "$SITE"
    ( cd "$HOME/$API"
      val() { grep -E "^$1=" .env | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//"; }
      MYSQL_PWD="$(val DB_PASSWORD)" mysqldump --single-transaction --no-tablespaces --routines \
        -h "$(val DB_HOST)" -P "$(val DB_PORT)" -u "$(val DB_USERNAME)" "$(val DB_DATABASE)" | gzip > "$B/db.sql.gz" )
    ls -la "$B"; gzip -t "$B"/*gz; [ "$(stat -c %s "$B/db.sql.gz")" -gt 100000 ] || { echo "DATABASE DUMP TOO SMALL"; exit 1; }
    echo BACKUP-OK;;
  site)
    cd "$HOME/$SITE" && unzip -o -q "$U/$SZ"
    BAD=$(sha256sum -c --quiet "$MAN" 2>&1 | grep -v ': OK' || true); rm -f "$MAN"
    if [ -n "$BAD" ]; then echo "SITE FILES THAT DIFFER:"; echo "$BAD" | head -40; else echo SITE-OK; fi;;
  photos-dry)
    cd "$HOME/$API" && php artisan holiday:own-photos "$P" | tail -30;;
  photos)
    [ -f "$B/db.sql.gz" ] || { echo "RUN backup FIRST"; exit 1; }
    cd "$HOME/$API" && php artisan holiday:own-photos "$P" --commit | tail -12 && php artisan optimize:clear >/dev/null && echo PHOTOS-OK;;
  *) echo "usage: $0 demo|live check|backup|site|photos-dry|photos"; exit 1;;
esac
