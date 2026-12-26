# Security release 6 (security pass 2, Dec 25 2026)

What it fixes: `docs/security/SECURITY_PASS_2026-12-25.md`.

## Contents

| File | What |
|---|---|
| `deploy-sec6.sh` | `bash deploy-sec6.sh demo\|live check\|backup\|apply\|verify` |
| `api-sec6.zip`, `api-files.txt`, `api-sec6.sha256` | API files (new versions) and their hashes |
| `api-base-sec6.sha256` | hashes the changed API files must have on the server before (release aa + security 1-5) |
| `api-new-sec6.txt` | API files that are new (delete these on rollback) |
| `site/` | new `seo.php`, `fmt-preview-boot.js`, `bot-check.js`, and the build steps run on the server (`patch_web_security.py`, `name_bundle.py`, `patch_store.py` for the storefront scripts) |
| `site-base-sec6.sha256` | hashes those site files must have before |
| `SHA256SUMS-sec6` | hashes of everything in this folder |

## Steps (each server: demo first, then live after Saravanan's OK)

1. Upload this folder to `~/deploy-uploads/sec6/` (cPanel File Manager, keep `site/` as a folder).
2. cPanel Terminal: `bash ~/deploy-uploads/sec6/deploy-sec6.sh demo check` → `CHECK-OK`.
3. `... demo backup` → `BACKUP-OK` (site and changed API files into `~/deploy-backups/sec6-demo/`).
4. `... demo apply` → `API-OK`, `SITE-OK`, `APPLY-OK`, then the `security:check` list.
5. `... demo verify` → `VERIFY-OK`. If it also prints a `NOTE` about CSP reports, the host firewall (ModSecurity) blocks the `application/csp-report` type that browsers use. The site still works; only the report-only CSP reports don't arrive. That's a host setting: ask MilesWeb to allow that type on `/api/security/csp-report`. Don't change it from cPanel.
6. Try in a browser: sign in, a search, a booking page, Admin → White-label settings, Template gallery preview.

No database migration. Nothing in `.env` must change. Optional `.env` settings: `UPLOADS_VIRUS_SCANNER`, `TENANCY_PLATFORM_DOMAINS`, `SUPPLIER_HOSTS_<CODE>`.

The site part does not replace the website build: it applies the same security layer as `tools/build_portal.sh` to the build already on the server and renames the bundle by its content, so demo and live keep their own API addresses.

## Rollback

```
cd ~ && tar xzf deploy-backups/sec6-<env>/site.tgz
tar xzf deploy-backups/sec6-<env>/api.tgz -C <api folder>
# delete the files in api-new-sec6.txt from the api folder, then:
php artisan config:clear && php artisan route:clear
```

## Live (Dec 25 2026)

Live already ran the travel assistant (PR 84) when this release went on, so live
gets `live/routes-api.php`: this release's routes merged with the assistant's
routes (a clean three-way merge; the combined code passes all tests). `check`
accepts the assistant's routes file on live (hash in `live/routes-base.sha256`).
The Permissions-Policy keeps `microphone=(self)` so the assistant's mic works.
Applied on live Dec 25, 6:24 PM IST, backup in `~/deploy-backups/sec6-live/`: VERIFY-OK.
