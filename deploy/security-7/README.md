# Security release 7: copy and clone deterrents (Dec 25 2026)

What it does and what it can't stop: `docs/security/ANTI_COPY.md`.
Builds on release 6 (`deploy/security-6`), which must already be on the server.

## Steps (cPanel Terminal)

1. Upload this folder to `~/deploy-uploads/sec7/` (keep `site/` as a folder).
2. `bash ~/deploy-uploads/sec7/deploy-sec7.sh demo check` → `CHECK-OK`.
3. `... demo backup` → `BACKUP-OK` (the changed site and API files into `~/deploy-backups/sec7-demo/`).
4. `... demo apply` → `API-OK`, `SITE-OK`, `APPLY-OK`.
5. `... demo verify` → `VERIFY-OK`.
6. Try in a browser: a flight search and its booking page, a hotel search, the store, the chat.

Live is the same with `live`, only after the owner's OK and with the backup step first.

No database migration. Optional `.env`: `SECURITY_AI_CRAWLERS` (comma list; empty turns the API check off).

## Files

- `api-sec7.zip`: `HideSupplierCodes.php`, `BlockAiCrawlers.php`, `SupplierAlias.php` (new) and
  `bootstrap/app.php`, `config/security.php` (both must be release 6's: `api-base-sec7.sha256`).
- `site/seo.php` (robots.txt), `site/fmt-guard.js`, `site/patch_anticopy.py` (patches `.htaccess`,
  `index.html`, `seo/shell.html` and `store/index.html` in place, so the chatbot's and every other
  line stay as they are).

## Rollback

```
cd ~ && tar xzf deploy-backups/sec7-<env>/site.tgz
tar xzf deploy-backups/sec7-<env>/api.tgz -C <api folder>
# delete the files in api-new-sec7.txt from the api folder, <site>/fmt-guard.js and
# <site>/.well-known/tdmrep.json, then: php artisan config:clear && php artisan route:clear
```

## Done

- Demo: Dec 25, 6:41 PM IST; re-applied 7:03 PM IST with AI search allowed. VERIFY-OK.
- Live: Dec 25, 7:05 PM IST, backup in `~/deploy-backups/sec7-live/`. VERIFY-OK; chatbot, store and search pages checked in a browser.
