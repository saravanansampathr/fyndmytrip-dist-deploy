# Security pass 2: injection, uploads, links and tenant isolation

Date: 25 Dec 2026. Scope: the whole product (Laravel API, website/portal, white-label storefront, phone app, CI). Built on the earlier reviews ([SECURITY_REVIEW.md](SECURITY_REVIEW.md), [GO_LIVE_AUDIT_2026-12.md](GO_LIVE_AUDIT_2026-12.md), [ACCESS_REVIEW_2026-12-22.md](ACCESS_REVIEW_2026-12-22.md), [TWO_FACTOR_AND_BACKUPS.md](TWO_FACTOR_AND_BACKUPS.md)).

Severity: **Critical** = another account's data or money today. **High** = serious abuse with little effort. **Medium** = needs another weakness or an insider. **Low** = defence in depth.

Deploy package: `deploy/security-6/` (see its README). Tests: `backend/tests/Feature/SecurityPassTwoTest.php` plus updated upload tests.

## 1. Fixed

| # | Sev | Finding | Fix (where) |
|---|---|---|---|
| C-1 | Critical | **Any back-office login could open another account's booking by its number.** Route-model binding (`{booking}`) ran before the tenant was set, so the tenant filter was empty. An agent of agency B could read agency A's passengers, passports and tickets, and add extras or pay on A's held bookings. The test suite missed it because the tenant from the previous test request stayed in memory. | `ResolveTenant` now runs before `SubstituteBindings` (`bootstrap/app.php`). `ResetTenantContext` clears the tenant at the start of every request, so tests behave like production. |
| C-2 | Critical | **A partner admin could claim `fyndmytrip.com` (or another partner's `*.fyndmytrip.com`) as their custom domain**, moving that site's visitors, sign-ups, leads and guest payments into their account. | `App\Support\Security\PartnerDomain`: custom domains are normalised and FyndMyTrip's own domains (`TENANCY_PLATFORM_DOMAINS`, API/website hosts, the hosting suffix) are refused, in white-label settings and partner onboarding. `ResolveTenant` ignores any old row that still claims one; `security:check` lists such rows. |
| C-3 | Critical | **Partner API tokens worked on the whole main API, even after the key was switched off** (wallet, markup rules, every booking module), bypassing the key's services, domain lock and rate limit. | `RestrictPartnerApiTokens` middleware: partner tokens only work under `/api/partner/v1`. Switching a key off, deleting it, replacing its secret or changing its limits deletes its tokens (`ApiPartnerCredential::revokeTokens`). |
| H-1 | High | **CCAvenue "Success" was trusted from the encrypted reply.** The reply is AES-CBC without a signature, so its bytes can be altered without the key. | Every CCAvenue payment is confirmed with CCAvenue's own order status API (status, order number, amount, rupees, tracking id), on the return and on every later check (`Hosted/CcAvenue.php`). |
| H-2 | High | **Public agent sign-up accepted any file type under any name** (HTML, SVG, PHP), later shown inline to staff. | `UploadGuard` on every upload (KYC, payment receipts, banners, staff photos, app icons, passports): type from the file's bytes, picture size limit, PDFs with JavaScript, launch actions or attached files refused, optional ClamAV. Pictures are redrawn (drops hidden code and GPS data). Unknown document names refused. Files are served by `SafeFile`: type from the bytes, only pictures and PDFs inline, a sandbox policy on everything else. |
| H-3 | High | **Stored XSS on every partner site's first page:** `seo.php` printed the account name unescaped (the name can come from public agent sign-up). | `seo.php` escapes the name in HTML (`fmt_brand(..., true)`); account and company names may not contain `< > " \``; person names may not contain links, `@`, `:` or line breaks (`SafeText`). |
| H-4 | High | **SSRF through supplier API addresses:** a partner admin could point TBO/TripJack calls at the server's own network and read answers in error notes. | `SupplierEndpoint`: a supplier's base URL must be on that supplier's own domains (`config/suppliers.php` `allowed_hosts`) and public; checked on save and before each call; no redirects; answer text shortened in errors. |
| H-5 | High | A partner admin could switch back on services the platform had switched off for them (`enabled_modules`). | Only FyndMyTrip staff change `enabled_modules` through the website profile. |
| H-6 | High | Anyone allowed to manage logins could reset a fellow admin's or a traveller's password, read the new one and sign in as them. | Inside one account only a higher role can change a login; travellers' passwords, two-factor and email are theirs (FyndMyTrip staff can still help); nobody promotes someone to their own level; the user is emailed when an admin resets their password or two-factor. |
| M-1 | Medium | Partner mail gateways: Amazon SES region and SMTP host/port were used as typed (SSRF). | `MailEndpoint` checks on save and before each send. |
| M-2 | Medium | Outside addresses were checked, then fetched again (DNS rebinding), and partner webhook error bodies were stored. | `UrlGuard::pinnedOptions()` connects only to the checked address (webhooks, PDF logos and pictures, AI provider); IPv6 NAT64/6to4/Teredo refused; webhook errors keep the status code only. PDF pictures must be JPEG/PNG/WEBP/GIF by their bytes (never SVG). |
| M-3 | Medium | Public forms could put links and extra lines into branded emails (name "Bob https://evil" became the email's button). | Typed names and messages lose links and line breaks before any template (`NotificationService::defang`), and names are validated. |
| M-4 | Medium | One solved bot check (pass) could be shared with a bot farm. | The pass only works from the network it was issued to. |
| M-5 | Medium | CSV exports ran formulas typed into public forms (`=HYPERLINK(...)`). | `CsvSafe::put` on every export. |
| M-6 | Medium | `?redirect=//evil.com` after sign-in sent the user to another site. | Only paths on this site are followed (`tools/security-hardening/patch_web_security.py`). |
| M-7 | Medium | `?fmtpv=` re-branded the real site for anyone who opened such a link. | Preview only works inside the Template gallery's own frame, with checked values. |
| M-8 | Medium | No Content-Security-Policy on the website. | Enforced: `frame-ancestors 'self'; object-src 'none'; base-uri 'self'`. A full policy runs in report-only mode and reports to `/api/security/csp-report` (security log), so it can be enforced once the reports are clean. |
| M-9 | Medium | `seo.php` cached every made-up page address, filling the disk. | Only real pages are cached; old cache files are swept. |
| M-10 | Medium | Phone app: passport reader WebView accepted any page (with camera access) and messages from any page; Razorpay page could be broken by a name with `</script>`. | WebViews locked to our API (passport) and Razorpay's own pages for results; inline data escaped; UPI links go to UPI apps only. |
| M-11 | Medium | CI: app signing keys were visible to every step, including `npm ci` install scripts. | Secrets only on the steps that sign or upload. |
| L | Low | `//other-site` links in banners, offers and journey emails; payment window and bot-check script addresses not checked; server links opened in the app with any scheme; Android backups on; app could be built against any API address; seeded demo logins could be created on a live server; folder listings and stray PHP files on the website; fuller Permissions-Policy. | All fixed (see the commit). |

## 2. Needs Saravanan or the host (not code)

| What | Why |
|---|---|
| **Turn on the bot check**: a free Cloudflare Turnstile site key and secret in the API `.env` (`CAPTCHA_PROVIDER=turnstile`, `CAPTCHA_SITE_KEY`, `CAPTCHA_SECRET`). | Without it, public forms rely on rate limits only. |
| **Virus scanning**: ask MilesWeb whether ClamAV can be used from the account; then set `UPLOADS_VIRUS_SCANNER` (for example `/usr/local/cpanel/3rdparty/bin/clamscan`). | Uploads are already checked and redrawn; a virus scanner adds a second layer for PDFs. |
| **Cloudflare (or host WAF) in front of the site and API**, with rate limits on `/api/*` and the website. | Stops floods before they reach shared hosting. |
| Run `php artisan security:check` after the deploy and clear anything it lists (partner domains, supplier addresses). | Old data saved before these checks. |
| **Ask MilesWeb to allow `Content-Type: application/csp-report` on `/api/security/csp-report`.** On demo (Dec 25) the host firewall returns 403 for that type, while the same report sent as JSON gets 204. | Browsers send CSP reports with that type, so none arrive until the host allows it. |
| Demo only: change the password of `admin@fyndmytrip.com` (security:check found a well-known password). Simulated payments are on in demo, which is expected there and must stay off on live. | Found by the post-deploy check on demo. |
| After two weeks of clean CSP reports, switch the website policy from report-only to enforced. | Blocks injected scripts even if an XSS bug appears later. |

ModSecurity and other server settings were not changed (host-controlled).
