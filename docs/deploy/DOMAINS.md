# Domains: going live on fyndmytrip.com

Decision (Saravanan, 2026-12-02): at go-live everything runs on **fyndmytrip.com**.
**fyndmytrip.in is left completely free**; nothing (website, portal, API,
app, emails, demo) may depend on it.

## What fyndmytrip.com has today (checked 2026-12-02)

- DNS is on **Cloudflare** (`opal` / `ignat.ns.cloudflare.com`), proxied (orange cloud).
- `fyndmytrip.com`, `www`, `api`, `partner`, `mail` are in use by the **old
  portal** (Multiicon). `partner.fyndmytrip.com` is its B2B sign-in page.
  Leave these alone until cut-over day.
- Mail is **Google Workspace** (MX `aspmx.l.google.com`). SPF already lists the
  cPanel server `103.86.176.168` and `relay.mailbaby.net`. A DKIM key exists at
  `default._domainkey`. There is **no DMARC** record and no wildcard.
- The demo runs on `demo.fyndmytrip.in` + `api-demo.fyndmytrip.in` (cPanel server `103.86.176.168`).

## Host names

| Host | What it is | When |
|---|---|---|
| `demo.fyndmytrip.com` | Demo website + portal (replaces demo.fyndmytrip.in) | create now |
| `api-demo.fyndmytrip.com` | Demo API (replaces api-demo.fyndmytrip.in) | create now |
| `fyndmytrip.com` | Live website + portal (B2C, agents, partners, staff all sign in here) | repoint at cut-over |
| `www.fyndmytrip.com` | Redirects to `https://fyndmytrip.com` | repoint at cut-over |
| `api.fyndmytrip.com` | Live API (website, portal, app, partner API, payment webhooks) | repoint at cut-over |
| `partner.fyndmytrip.com` | Redirects to `https://fyndmytrip.com/login` (old partners' bookmarks) | repoint at cut-over |
| `*.fyndmytrip.com` | White-label partners' sites on our domain, e.g. `acmetravel.fyndmytrip.com` | create now (wildcard) |
| `_dmarc.fyndmytrip.com` | TXT `v=DMARC1; p=none; rua=mailto:dmarc@fyndmytrip.com` | create now |

All web records are `A 103.86.176.168` (the cPanel server). Named records win
over the wildcard, so the wildcard never takes `mail`, `api` etc.
Partners with their own domain (e.g. `acmetravel.com`) point an A record at
the same server; they are not under fyndmytrip.com.

Our own labels can never be taken by a partner as its subdomain
(`Tenant::RESERVED_SUBDOMAINS`), and a request from one of them is the master
site (`ResolveTenant`).

### Cloudflare settings

- SSL/TLS mode **Full (strict)**. Give cPanel a certificate first: turn the
  record grey (DNS only), run AutoSSL in cPanel, then turn it orange again — or
  install a Cloudflare Origin certificate in cPanel.
- Proxied (orange) is fine for all web hosts. Then set in the API `.env`
  `TRUSTED_PROXIES=` Cloudflare's IP ranges, so rate limits and logs see the
  visitor's address and not Cloudflare's.
- Cloudflare's free certificate covers `fyndmytrip.com` and one level of
  subdomains (`*.fyndmytrip.com`), which is every host above.

### cPanel

Add `demo.fyndmytrip.com` with the same document root as `demo.fyndmytrip.in`,
and `api-demo.fyndmytrip.com` with the API's `public/` folder. At go-live add
`fyndmytrip.com` / `api.fyndmytrip.com` with the live folders, and
`*.fyndmytrip.com` as a wildcard subdomain on the live website folder.

## API `.env`

Live:

```
APP_URL=https://api.fyndmytrip.com
FRONTEND_URL=https://fyndmytrip.com
PLATFORM_SITE_URL=https://fyndmytrip.com
CORS_ALLOWED_ORIGINS=https://fyndmytrip.com,https://www.fyndmytrip.com
TENANCY_DEFAULT_HOSTING_SUFFIX=.fyndmytrip.com
MAIL_FROM_ADDRESS=no-reply@fyndmytrip.com
TRUSTED_PROXIES=<Cloudflare IP ranges>
# CAPTCHA_*: same Turnstile keys as the demo (the widget already allows fyndmytrip.com and its subdomains)
```

Demo: the same with `APP_URL=https://api-demo.fyndmytrip.com`,
`FRONTEND_URL=PLATFORM_SITE_URL=https://demo.fyndmytrip.com`,
`CORS_ALLOWED_ORIGINS=https://demo.fyndmytrip.com`.

## Website, portal and storefront builds

The compiled portal has the API and site address inside it. Point a release at
its domain with:

```
python3 tools/domains/retarget.py --profile live <portal folder> --storefront <store folder>
python3 tools/domains/retarget.py --profile demo <portal folder> --storefront <store folder>
```

It also moves every `@fyndmytrip.in` email to `@fyndmytrip.com`, and fails if
any `fyndmytrip.in` is left. `tools/build_portal.sh` takes `SITE_URL` and `API_BASE`.

## App

The store app gets its API and website from the "Mobile store release"
workflow inputs: `api_base=https://api.fyndmytrip.com/api`,
`storefront_host=fyndmytrip.com`, `website_url=https://fyndmytrip.com`.
The app has no universal links, so no `.well-known` files are needed.
Package/bundle IDs (`com.fyndmytrip`) are names, not domains, and stay.

## Payment gateways

Webhook URLs (Razorpay `payment.captured`, Stripe `checkout.session.completed`):

- Live: `https://api.fyndmytrip.com/api/payments/webhooks/razorpay` and `.../stripe`
- Demo: `https://api-demo.fyndmytrip.com/api/payments/webhooks/razorpay` and `.../stripe`

Payment return pages are built from the site the customer paid on, so nothing
else is needed. In Razorpay add `fyndmytrip.com` (and partners' domains) as
allowed website domains.

## Moving the demo off fyndmytrip.in

1. Create `demo.fyndmytrip.com` and `api-demo.fyndmytrip.com` (A 103.86.176.168).
2. Add both in cPanel and get certificates. `api-demo.fyndmytrip.com` uses the
   same `public/` folder as the .in API; `demo.fyndmytrip.com` gets its own
   folder `~/demo.fyndmytrip.com` (a copy of the .in website, retargeted), since
   the compiled site has its API address inside it. Done 2026-12-03.
   cPanel AutoSSL did not issue for these hosts, so both records are proxied
   (orange) in Cloudflare; the zone's SSL mode is Full, which accepts the
   server's own certificate.
3. Demo API `.env` as above (the .in origin was kept in `CORS_ALLOWED_ORIGINS` until the redirect).
4. Deploy the portal/storefront retargeted with `--profile demo`.
5. Check; then turn the .in hosts into redirects to the .com ones, and later remove them.
   Done 2026-12-03: in cPanel both `demo.fyndmytrip.in` and `api-demo.fyndmytrip.in`
   now use the folder `~/fyndmytrip-in-redirect`, whose `.htaccess` sends
   the website with a 301 to `https://demo.fyndmytrip.com` (same path and query) and
   the API with a 308 to `https://api-demo.fyndmytrip.com` (POST bodies kept).
   `CORS_ALLOWED_ORIGINS` is now only `https://demo.fyndmytrip.com`.
   Rollback: set the two docroots back to `~/demo.fyndmytrip.in` and
   `~/api-demo.fyndmytrip.in/public`. **Website deploys go to `~/demo.fyndmytrip.com`
   only**; `~/demo.fyndmytrip.in` is no longer served. The API code still lives in
   `~/api-demo.fyndmytrip.in` (the .com API host uses its `public/`).
6. Switch the repo's own defaults to the .com demo: `storefront/config.js`,
   `mobile/app.json` (`extra`), `mobile/partners/demo-acme/brand.json`,
   `.github/workflows/mobile-apps.yml`, `SITE_URL`/`API_BASE` defaults in
   `tools/build_portal.sh` and `tools/seo/build_seo.py`, `e2e/` and `docs/`.
   Done 2026-12-03, and the committed `frontend/` build is retargeted to the .com demo.

## Go-live on fyndmytrip.com (plan)

Nothing here starts without Saravanan's go. Until then `fyndmytrip.com`, `www`,
`api` and `partner` keep pointing at the old portal.

### Before the day (can be done any time, nothing visible changes)

1. **App**: release our app 2.0.0+ to the stores as an update of the old
   listings, built with the live inputs (see App). Old installs (1.0.x) talk to
   the old portal and stop working once `api` moves.
2. **Live server folders** in cPanel: `~/fyndmytrip.com` is today the addon
   domain's folder (unused, the domain points elsewhere). Put the live website
   there, retargeted with `--profile live`, and create `~/api.fyndmytrip.com`
   with the API (its own database, not the demo one).
3. **Live API `.env`** as in "API `.env`" (live), with the real payment keys,
   `PAYMENTS_ALLOW_SIMULATED=false`, the same `CAPTCHA_*` keys as the demo,
   `migrate --force` + `RolePermissionSeeder`, the `schedule:run` cron.
4. **Old portal data**: dry run of `legacy:import` on the live database
   (docs/migration/OLD_PORTAL_IMPORT.md); fix anything it reports.
5. **Payment gateways**: add the live webhook URLs and `fyndmytrip.com` as an
   allowed website in Razorpay / Stripe (they only fire after the switch).
6. **Test the live stack before DNS**: from a computer, point the hosts file at
   `103.86.176.168` for `fyndmytrip.com` and `api.fyndmytrip.com` and run the
   booking checks (B2C, agent, white-label, partner API) with a small real payment.

### The day (about 1 hour; pick a quiet hour, e.g. early morning IST)

1. Freeze the old portal (no new bookings) and run the final `legacy:import`.
2. Certificates can only be issued once DNS points at the server, so: in
   Cloudflare set the four records to `A 103.86.176.168` **DNS only (grey)**: `fyndmytrip.com`, `www`,
   `api`, `partner`. Keep MX, SPF, DKIM, DMARC and the Google/Facebook TXT records.
3. Run AutoSSL in cPanel (about 5 to 20 minutes for Let's Encrypt), then check
   `https://fyndmytrip.com` and `https://api.fyndmytrip.com` open with a valid lock.
4. Redirects: `www` to `https://fyndmytrip.com`, `partner` to
   `https://fyndmytrip.com/login` (.htaccess in their folders).
5. Smoke test: sign in as customer, agent, partner and staff; one search and
   booking per service; one real small payment and its webhook; emails arrive.
6. Optional afterwards: turn the records orange (proxied), SSL mode Full
   (strict), and set `TRUSTED_PROXIES` to Cloudflare's ranges.

### Rollback

Put the four Cloudflare records back to their old values (write them down
before step 2; with a 5-minute TTL the old portal is back within minutes).
Bookings made on the new site in between stay in the new database.

### After

- Move the white-label partners' subdomains to `*.fyndmytrip.com` (wildcard in
  cPanel on the live website folder) and tell partners with their own domain
  to point it at `103.86.176.168`.
- Remove the `demo.fyndmytrip.in` / `api-demo.fyndmytrip.in` redirects (in place
  since 2026-12-03); fyndmytrip.in is then free.
- Raise DMARC from `p=none` to `p=quarantine` after two weeks of clean reports.
