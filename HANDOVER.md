# FyndMyTrip: handover (Dec 21, 2026)

This file says where things stand so the next developer or Claude Code session can carry on.
No passwords, keys or cPanel session codes are in this repo. Never commit them.

## 1. Where the code lives

- **Repo:** `saravanansampathr/fyndmytrip-dist-deploy`. The working branch is `claude/project-thread-pvo22y`, and draft PR #75 targets `main`.
- **`backend/`:** the Laravel API, which runs on api.fyndmytrip.com (live) and api-demo.fyndmytrip.com (demo).
- **`frontend/`:** the compiled React web app. It is not edited by hand. Every change is a patch layer in `tools/<layer>/` (`*.src.js`, `*.css`, `patch_*.py`) that `tools/build_portal.sh` applies on top of the base bundle.
  - Rebuild into the repo: `bash tools/build_portal.sh`
  - Rebuild elsewhere for testing: `OUT_DIR=/tmp/fe-next bash tools/build_portal.sh`
- **Main UI layers:**
  - `tools/approved-ui/`: the approved design. It covers the home hero, header photos (`svc-photos/`, 10 services × 4 sizes), the services tab bar and the global scroll-to-top.
  - `tools/service-pages/`: the service pages, holiday cards and the visa page with 201 countries.
  - `tools/search-ux/`: the search boxes, calendar and sticky services bar.
  - `tools/holiday-desk/`: holiday admin and the insurance travellers control.
  - `tools/frontend-margin-patch/`: holiday and visa payment (`holiday_pay.src.js`).
  - `tools/premium-ui/`: the date overlays and tiles.
- **`mobile/`:** the Expo app. `npx tsc` passes and `mobile/app_e2e` passes 12/12. It is not published to the stores yet, because that needs the owner's OK.
- **`storefront/`:** the agents' white-label storefront.
- **`e2e/`:** Playwright and API tests, run with `e2e/run.sh`.
  - `e2e/journey_screens.js` takes screens of every service from search through payment and confirmation, on desktop and phone.
- **`tools/release/`:** `make_release.sh` builds the upload zips, and `deploy-h.sh` is the last deploy script. Copy it to `deploy-<next>.sh` and change the release letter, the zip names and the SHA file.

## 2. Local test setup (as used in the cloud sessions)

```
# API on :8011 with a fresh SQLite DB (see e2e/reset_db.sh), front end on :8021
BACKEND_DIR=$PWD/backend E2E_DB=/tmp/mf/e2e.sqlite bash e2e/reset_db.sh
(cd backend && RATE_LIMITS_ENABLED=false DB_CONNECTION=sqlite DB_DATABASE=/tmp/mf/e2e.sqlite \
  CORS_ALLOWED_ORIGINS=http://127.0.0.1:8021 php artisan serve --host=127.0.0.1 --port=8011 &)
python3 e2e/spa_server.py /tmp/fe-next 8021 &
FE_URL=http://127.0.0.1:8021 API_URL=http://127.0.0.1:8011 node e2e/journey_screens.js
```

The tests reroute `https://api-demo.fyndmytrip.com` to the local API. The test login is `customer@fyndmytrip.com`, with the seeded test password from the seeders. Payments in tests use the wallet and the simulated UPI gateway step, so no real money moves.

## 3. Servers and what is on them (MilesWeb cPanel)

Since the Dec 28 2026 tidy-up each environment sits in one folder (map and history:
`deploy/server-tidy/PLAN.md`; a `README.txt` in each folder says the same).

| | Demo | Live |
|---|---|---|
| Top folder | `~/demo.fyndmytrip.com` | `~/fyndmytrip.com` |
| Website (document root) | `~/demo.fyndmytrip.com/site` | `~/fyndmytrip.com/site` |
| API (document root `api/public`) | `~/demo.fyndmytrip.com/api` | `~/fyndmytrip.com/api` |
| Domains | demo.fyndmytrip.com, api-demo.fyndmytrip.com (ota.fyndglobal.in is a white-label test tenant on the demo site) | fyndmytrip.com, api.fyndmytrip.com; fyndmytrip.in only redirects here |
| Release backups | `~/demo.fyndmytrip.com/backups` | `~/fyndmytrip.com/backups` |
| Nightly copy (2 nights) | `api/storage/app/backups` | `api/storage/app/backups` |
| Database | from that API's `.env` | from that API's `.env` |

Scheduled job (cPanel > Cron Jobs), each API, every minute: `cd <top>/api && php artisan schedule:run`
with PHP `/opt/cpanel/ea-php85/root/usr/bin/php`.

Release packages are uploaded to `~/deploy-uploads`; releases still in progress keep their backups in
`~/deploy-backups`. The old API paths `~/api.fyndmytrip.com` and `~/api-demo.fyndmytrip.in` are
links to the new `api/` folders so older scripts keep working. **Older deploy scripts in `deploy/`
that write the website to `~/fyndmytrip.com` or `~/demo.fyndmytrip.com` must now use the `site/`
folder inside it.**

**Rollback** for any release: unpack its `site.tgz` into `<top>/site`, its `api.tgz` into
`<top>/api`, and only if a migration must be undone, load its `db.sql.gz`.

## 4. How a release goes out (the route that works)

1. Rebuild and test locally. Then run `bash tools/release/make_release.sh <letter> <prev-demo-site-dir> [<prev-live-site-dir>]`. It makes `site-demo-<x>.zip` and `site-live-<x>.zip` (only the changed files, plus a sha256 manifest of every file) and `api-<x>.zip`.
2. Write `SHA256SUMS<n>` for the files. Commit them with `deploy-<x>.sh` to `deploy/release-<x>/` on the branch. The repo is public, so the zips must hold nothing secret. `.env` is never included.
3. In cPanel → Terminal (owner signed in, in their own Chrome):
   ```
   mkdir -p ~/deploy-uploads/dec20 && cd ~/deploy-uploads/dec20
   for f in <zips> deploy-<x>.sh SHA256SUMS<n>; do curl -fsSLO "https://raw.githubusercontent.com/saravanansampathr/fyndmytrip-dist-deploy/<commit>/deploy/release-<x>/$f"; done
   bash deploy-<x>.sh demo check && bash deploy-<x>.sh demo backup && bash deploy-<x>.sh demo apply
   ```
   Expect `BACKUP-OK`, `SITE-OK` and `API-OK`. Do the same with `live` only after the owner says OK.
4. Delete `deploy/release-<x>/` from the repo after the upload.

Owner's rules: put a change on demo first, with screenshots and a pass/fail report. Live and app publishing happen only on the owner's OK, and always with a backup first. cPanel is used in the owner's own Chrome. Never type or store their passwords.

## 5. Done in source but NOT yet on demo or live

These are committed on the branch, built into `frontend/`, and checked locally on desktop (1440) and phone (390). None of them is uploaded yet:

- **Insurance travellers control:** the owner reported that the − / + box was unclear, broken, and stretched the search row. It is now a compact tile ("2 travellers · Ages 36, 34") that opens a small panel with − count + (36px buttons) and one date of birth per traveller, plus a Done button. The search row keeps its height. Searching with a date of birth missing opens the panel. This lives in `FmtInsTravellers` and `.fhd-ins*` in `tools/holiday-desk/`. No other service has a − / + stepper in its search box: hotels, cruise and activities use number fields, and I checked all of them.
- **Holiday cards:** the ticked inclusions list is gone from the listing cards. It shows only on the package page (View details). The small Stay and Sightseeing pills stay. See `FmtPkgCard` in `tools/service-pages/service_pages.src.js`.
- **Scroll to top:** every new page opens at the top, except on back/forward and #anchors. Booking-step buttons (Continue, Proceed, Next, Back) bring the new step's top into view when the step changes. See `FmtApRoot` and the IIFE below it in `tools/approved-ui/approved_ui.src.js`.
- **Sticky services bar:** after scrolling, it is now the same compact rounded pill as the tab bar above the search box, with the active service in navy, instead of the full-width strip. See `.fsx-svcbar*` in `tools/search-ux/search_ux.css`.
- **Holiday payment step:** after "Request booking", the payment box now scrolls into view inside the booking card. Before this fix it was hidden below the card's fold. See `holiday_pay.src.js`.
- The tests were updated for the new insurance panel: `search_ux`, `ui_booking` and `ui_passport` open it first.

## 6. Open items (not started)

1. **One button colour from the logo:** the owner wants every button in one colour, taken from the logo pink `#ff234f`. Today "Search flights" and similar buttons use a darker red, while Done and the − / + use the bright pink. Make every primary button `#ff234f` with white text, using a darker shade on hover only. This applies to the web (all layers: `approved_ui.css`, `search_ux.css`, `service_pages.css`, `holiday_desk.css`, premium-ui) and the app (`mobile/` theme). Keep the logo exactly `#ff234f`.
2. **Run the full test suite** after items 1 and 5, then build release **i**: demo first (backup, apply, screenshots, pass/fail report), then live on the owner's OK.
3. **Journey screens:** all 9 services pass from search to confirmation on desktop and phone (131 screens). They were made in the cloud session and saved in the project's files under `fyndmytrip/journey-screens/`. Re-run `e2e/journey_screens.js` after the colour change and send the owner the set.
4. **Visa country photos:** the owner will send them in bulk at the end. The spec is 1600×1000 JPG, under 400 KB, named `<iso2>.jpg` (for example `th.jpg`), with no flag and no text. The country list is `visa-countries.csv` (201 rows) in the project files. Add the photos through the visa photo pipeline in `tools/service-pages/` with **no credit lines**. The owner does not want photo credits anywhere, and no Wikimedia photos.
5. **Visa prices:** only 6 countries have prices in the CRM (AE, SG, TH, VN, ID, GB). The owner's team enters the rest. Never make up visa fees.
6. **Earlier asks still open:** mobile app parity checks and store publishing (needs the owner's OK), an insurance flow like the Akbar Travels screens, SEO pass, and connecting the Akbar Travels and Tripjack APIs for real fares. Live shows no fares until then, and that is expected.

## 7. Things to keep

- The logo pink stays exactly `#ff234f`.
- No photo credits anywhere, and no Wikimedia or credit-needing images.
- Competitor sites (Akbar, Tripjack and others) are for looking only.
- Code must stay organised for outside developers: clear folders, file names and deploy steps.
