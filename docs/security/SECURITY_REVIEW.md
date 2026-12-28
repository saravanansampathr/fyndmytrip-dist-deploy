# FyndMyTrip security review and hardening

Date: 29 Nov 2026. Scope: `backend/` (Laravel API: auth, tenants/white-label, partner API, payments, wallet, bookings, webhooks, uploads, CMS), `storefront/`, CI, deploy configuration. The compiled portal in `frontend/` was not changed (UI is being redone in another thread).

Severity: **Critical** = money or accounts can be taken today. **High** = serious abuse with little effort. **Medium** = needs another weakness or insider. **Low** = defence in depth.

## 1. Fixed in this change

| # | Sev | Finding | Fix |
|---|---|---|---|
| C-1 | Critical | **Free wallet money.** `POST /api/wallet/topup` credited any amount to any signed-in user's wallet with no payment, which could then pay for real tickets. | Refused unless simulated payments are allowed (demo only). Live wallets are funded by Offline payments (staff-reviewed) until a gateway top-up is built. Max 1 crore per call. |
| C-2 | Critical | **Free bookings when a gateway key is missing.** With no Razorpay/Stripe key for a payment method, `/pay` "simulated" success and ticketed the booking. On a live server one missing method = free tickets. | New `security.allow_simulated_payments` (`PAYMENTS_ALLOW_SIMULATED`), **off by default when `APP_ENV=production`**. Refused attempts are logged. |
| C-3 | Critical | **Double payment / double ticketing race.** Two `/pay` or `/confirm` requests at the same moment both saw the booking as "held": wallet debited twice, coupon redeemed twice, supplier ticketed twice. Same for cancel/refund. | `booking.lock` middleware on all 26 confirm/pay/cancel/refund/issue routes (incl. partner API): one request per booking at a time, booking re-read after the lock. `settle()` refuses a transaction that is no longer "initiated". |
| H-2 | High | **Password reset codes never expired.** `now()->diffInMinutes($created_at) <= 60` is always true on Carbon 3 (negative difference), and codes had no wrong-guess limit. | Codes expire after 30 min (`SECURITY_RESET_MINUTES`) and are destroyed after 5 wrong tries. |
| H-3 | High | **Password guessing from many IPs.** Lock-out was per email + IP only; a botnet could keep guessing. Unknown emails answered faster (account discovery). | Extra per-account lock across all IPs (3x the admin setting), per-IP limit across emails (20/min), constant-time check for unknown emails. |
| H-4 | High | **Stored XSS in website pages/banners.** The pattern filter missed `<svg/onload=…>`, entity-encoded `javascript:`, `<meta refresh>`, `<base>`, `<form>` and more. White-label admins edit these pages. | Allow-list HTML sanitizer (`App\Support\Security\HtmlSanitizer`); also applied when pages saved earlier are shown. |
| H-5 | High | **No API-wide or search limits.** Public searches (each one a paid supplier call), guest holds (seat blocking), enquiries and newsletter had no limits. | Named limits in `config/security.php`: API 300/min per user/IP, search 60/min, guest holds/enquiry/newsletter 15/min, payments 20/min. A test fails if a new public write route has no limit. |
| H-6 | High | **White-label sites blocked by CORS / risk of `*`.** CORS only allowed one fixed env list, so each new white-label domain needed a server edit (tempting `*`). | Active accounts' custom domains and `*.fyndmytrip.com` subdomains are allowed automatically; everything else still refused. |
| M-1 | Medium | **SSRF.** Partner webhook URLs were checked only when saved (DNS could later point at 127.0.0.1 / 169.254.169.254); logo and package-image URLs in PDFs were fetched with no check; redirects followed. | `UrlGuard` checks every address (private, loopback, link-local, CGNAT, IPv4-mapped IPv6, odd ports, credentials) at save **and** send time; redirects off. |
| M-2 | Medium | **Storefront host spoofing.** Any page could send `X-Storefront-Host` to act as another white-label site. | Header must match the browser's `Origin`; apps/servers without Origin unchanged. |
| M-3 | Medium | **Two-factor code replay.** A 6-digit code could be reused within its 90-second window. | Each code works once. |
| M-4 | Medium | **No browser security headers on the API.** | `SecurityHeaders`: nosniff, frame DENY, Referrer-Policy, Permissions-Policy, COOP, HSTS on https, strict CSP on JSON, `no-store` for signed-in answers. |
| M-5 | Medium | **No security audit trail.** Sign-ins, lock-outs, bad 2FA, refused partner keys, forged payment webhooks and 403s were not recorded. | `SecurityEvents` writes to `audit_logs` (subject "Security", visible in Change history) and `storage/logs/security-*.log` (90 days, for alerts). |
| M-6 | Medium | **Payment currency not checked.** Gateway verification compared the amount but not the currency. | Razorpay and Stripe verification also require the expected currency. |
| M-7 | Medium | **Vulnerable packages.** 21 advisories (Laravel, Symfony HTTP/routing/mailer, CommonMark). | Updated within Laravel 11: 16 fixed. 5 Laravel advisories remain (see H-1). |
| L-1 | Low | Offline-payment receipts kept the uploader's file extension. | Extension from file content. |
| L-2 | Low | Real visitor IP behind Cloudflare/proxy. | `TRUSTED_PROXIES` env. |
| L-3 | Low | No bot check on public forms. | `captcha` middleware (Turnstile / reCAPTCHA / hCaptcha) on sign-up, forgot password, guest checkout, enquiries, newsletter, agent sign-up. **Off until configured.** |

Already sound (checked, no change): bookings scoped to tenant hierarchy in reports/refunds/group bookings; customers limited to own bookings; guest tokens limited to their booking; partner API secrets hashed, tokens 1 h, per-key scopes, rate limit, domain lock; supplier/payment/notification credentials and passports stored encrypted; 2FA secrets encrypted, recovery codes hashed; payment webhook HMAC verified (Stripe with timestamp window); confirmation only after the gateway API confirms amount and order; uploads private with type/size checks; no SQL built from user input; no secrets committed in git.

## 2. Needs Saravanan (keys, accounts, infrastructure)

| # | Sev | What | Why |
|---|---|---|---|
| N-1 | **Critical** | **Change the `password` password on staff@fyndmytrip.com (live demo) and every admin**; turn on *Require two-factor* for Super admin and Staff in Admin settings → Security & health. | The demo's staff@ login is known to work with "password" and sees admin settings. Run `php artisan security:check`; it lists such accounts. |
| N-2 | **Critical** | Before going live set on the **live** server: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://…`, `SESSION_SECURE_COOKIE=true`, real Razorpay/Stripe keys **with webhook secrets** for every method you offer. On the **demo** server only, add `PAYMENTS_ALLOW_SIMULATED=true` to keep test payments working. | Otherwise C-1/C-2 protections are switched off, or the demo stops taking test payments. |
| H-1 | High | ~~**Upgrade Laravel 11 → 12**~~ **Done 2026-12-01** (Laravel 12.71, full e2e passed). | Laravel 11 security support had ended; 5 advisories (CRLF in email rule, signed URL path confusion, debug-page XSS…) were fixed only in 12.x. `composer audit` now reports none and is blocking in CI. The private `local` disk is no longer served (`serve => false`), because Laravel 12 adds a public upload route for served disks. |
| N-3 | High | Put the API and websites behind **Cloudflare** (free plan is fine): WAF managed rules, bot fight mode, DDoS, "Always use HTTPS". Then set `TRUSTED_PROXIES`. | A travel portal is a constant scraping/carding/DDoS target; shared cPanel has no WAF. |
| N-4 | High | Choose a **bot check** (Cloudflare Turnstile recommended, free) and give the site key to the UI thread; set `CAPTCHA_PROVIDER` / `CAPTCHA_SECRET`. | Stops fake sign-ups, seat-blocking guest holds and enquiry spam. |
| N-5 | High | **Off-site backups**: copy `storage/app/backups` daily to another provider (S3/Backblaze/Google Drive), encrypted; test a restore monthly. Back up `APP_KEY` separately (without it, encrypted supplier/payment keys and passports cannot be read). | Backups on the same cPanel account are lost with it (ransomware, account suspension). |
| N-6 | Medium | **Uptime + alert monitoring**: point UptimeRobot/Better Stack at `GET /api/health`; ship `storage/logs/security-*.log` to an alert tool or at least email on spikes of `login_locked`, `webhook_bad_sig`, `forbidden`. Add staff emails in Admin settings → Monitoring. | Attacks are noticed in minutes, not days. |
| N-7 | Medium | Private Android upload key is in the project files (`fyndmytrip-mobile/private-android-upload-key/`). Move it to a password manager and GitHub secrets only, then delete the project copy. | Anyone with project-file access could sign app updates. |
| N-8 | Medium | Payment gateway dashboards: enable 2FA, restrict API keys to the server IP where offered, turn on Razorpay/Stripe risk rules (3-D Secure always, velocity limits). PCI: we never store card data (gateway-hosted checkout), keep it that way. | |
| N-9 | Low | Supplier API docs (Akbar, OYO, Fab, Riya, TBO, TripJack) when ready: each new adapter must use HTTPS, encrypted credentials and the UrlGuard if a URL is configurable. | |

## 3. How it is tested

- `backend/tests/Feature/SecurityHardeningTest.php` (27 tests): every fix above, plus two route-wide guards: every signed-in route needs a login, and every public write route needs its own request limit.
- `.github/workflows/security.yml` on every PR, push to main and weekly: all backend tests, `composer audit`, `npm audit` (mobile, high+), **gitleaks** secret scan over the whole history, **Semgrep** (PHP/JS/OWASP/secrets). PHP and npm advisories block; Semgrep reports without blocking until existing findings are triaged.
- `php artisan security:check` after every deploy (exit code 1 on failure); its warnings also show in Admin settings → Security & health.

## 4. Deploy notes

No database migration. Deploy API files, then `php artisan config:clear && php artisan route:clear` (or `config:cache && route:cache`), then `php artisan security:check`. The demo server needs `PAYMENTS_ALLOW_SIMULATED=true` in `.env` if it runs with `APP_ENV=production`. Frontend/storefront unchanged; when the UI thread adds the bot-check widget it must send `captcha_token`.

## 5. Next hardening steps (not in this change)

1. ~~Laravel 12 upgrade (H-1)~~ done. 2. Gateway-funded wallet top-up (replaces C-1's interim block). 3. Per-tenant API usage dashboards and anomaly alerts. 4. Content-Security-Policy on the portal/storefront once the new UI lists its script sources (GA, GTM, Meta, Razorpay, Stripe). 5. Annual external penetration test before scaling white-label/API sales; consider a public `security.txt` and responsible-disclosure email.

## 6. December 2026 go-live audit

A second pass over money flows and page access (travellers reaching the back office, stale payment orders, self-approved offline deposits, refunds of unpaid bookings, self-set cashback/commission) is in [GO_LIVE_AUDIT_2026-12.md](GO_LIVE_AUDIT_2026-12.md).

## 7. December 2026 access review

Staff logins and super admins, enforced two-factor, FyndMyTrip's own payment keys, live-host guards and the optional office allow-list: [ACCESS_REVIEW_2026-12-22.md](ACCESS_REVIEW_2026-12-22.md).

Money approval: per-person limits for accountants and managers, above that a super admin approves: [TWO_STEP_MONEY_APPROVAL.md](TWO_STEP_MONEY_APPROVAL.md).

Compulsory two-factor for admin logins and nightly backups: [TWO_FACTOR_AND_BACKUPS.md](TWO_FACTOR_AND_BACKUPS.md).

## 8. December 2026 security pass 2

Injection, uploads, outside links, tenant isolation on record ids, partner API tokens, CCAvenue confirmation, phone app WebViews: [SECURITY_PASS_2026-12-25.md](SECURITY_PASS_2026-12-25.md).
