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
2. Add both in cPanel (same folders as the .in hosts) and get certificates.
3. Demo API `.env` as above (keep `https://demo.fyndmytrip.in` in `CORS_ALLOWED_ORIGINS` for the overlap).
4. Deploy the portal/storefront retargeted with `--profile demo`.
5. Check; then turn the .in hosts into redirects to the .com ones, and later remove them.
6. Switch the repo's own defaults to the .com demo: `storefront/config.js`,
   `mobile/app.json` (`extra`), `mobile/partners/demo-acme/brand.json`,
   `.github/workflows/mobile-apps.yml`, `SITE_URL`/`API_BASE` defaults in
   `tools/build_portal.sh` and `tools/seo/build_seo.py`, `e2e/` and `docs/`.

## Cut-over day (go-live)

1. Old portal data imported (`legacy:import`, docs/migration/OLD_PORTAL_IMPORT.md).
2. Live folders + database + `.env` ready; `fyndmytrip.com` / `api.fyndmytrip.com` added in cPanel.
3. In Cloudflare repoint `fyndmytrip.com`, `www`, `api`, `partner` to 103.86.176.168
   (keep MX, SPF, DKIM, Google and Facebook verification TXT records as they are).
4. Redirects: `www` → apex, `partner` → `https://fyndmytrip.com/login`.
5. Payment webhooks to the live API; release the store app with the live inputs.
   The old app (1.0.x) most likely talks to the old portal's API, so release our app
   (2.0.0+) to the stores before this day; old installs stop working once `api` moves.
