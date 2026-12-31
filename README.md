# FyndMyTrip — deployable product

| Folder | What it is |
|---|---|
| `backend/` | Laravel 12 API (PHP 8.2+): tenants (Master → White-label → Agent → Sub-agent, API partners), users and roles, flights, hotels, buses, cabs, holidays, cruises, activities, insurance, visa, wallet and credit, payments, coupons, cashback, commission, margin (markup) rules, refunds, reports, invoices. |
| `frontend/` | Compiled portal + storefront (Vite/React build 106) with logos, favicon, icons, payment badges and airport/country data. Calls `https://api-demo.fyndmytrip.com/api`. |
| `storefront/` | Customer booking storefront with **54 complete design templates** (source included, no build step): home and search, results, details, traveller details, payment and confirmation for flights, hotels, buses, cabs, holidays, cruises, activities, insurance and visas. |
| `tools/frontend-margin-patch/` | How the Margin rules page in `frontend/` was produced (the React source is not in this repo, only the build). |
| `e2e/` | End-to-end checks: backend tests, an API run and a browser run. |
| `docs/assistant/` | Travel assistant (chatbot on website and app, WhatsApp hook, voicebot): what it does, safety rules, API, deploy steps, voice provider costs. |

The older files at the repo root (`index_1..4.html`, `index-*.js/css`, `fyndmytrip-backend-deploy-full.tar.gz`) are earlier partial uploads, superseded by `backend/` and `frontend/`.

## Deploy

Backend (cPanel or any PHP host, document root = `backend/public`):

```bash
cd backend
composer install --no-dev --optimize-autoloader
cp .env.example .env        # fill in DB, APP_URL, payment/supplier keys
php artisan key:generate    # first install only
php artisan migrate --force
php artisan db:seed --class=RolePermissionSeeder --force   # every deploy: syncs role permissions
php artisan config:cache && php artisan route:cache
```

Frontend: upload the contents of `frontend/` to the web root with an SPA fallback to `index.html` (every unknown path serves `index.html`).

**Cron (required).** Add one cPanel cron job that runs every minute:

```
* * * * * cd /home/<user>/<app>/backend && php artisan schedule:run >> /dev/null 2>&1
```

It reconciles gateway payments every 10 minutes, cancels unpaid holds every 5 minutes (time set in Admin settings → Platform), alerts staff hourly about paid bookings not yet ticketed close to travel, retries partner webhooks every minute, checks fare alerts every 6 hours, reminds agents about expiring KYC documents daily at 09:00, adds loyalty points for completed trips daily at 02:45 (`loyalty:credit-trips`), expires old loyalty points daily at 03:00, and makes the daily backup at 01:30 (database + uploads, in `storage/app/backups`). **Admin settings → Security & health** shows whether the cron job and the backup are running; `GET /api/health` is the same check for an uptime monitor.

## Admin settings (no code changes needed)

**Admin settings** in the portal (super admin and platform staff; white-label admins see Messages and Website pages for their own site):

- **Tax & invoices:** home state, GST % and SAC code per service, invoice and credit-note prefixes (numbers run per financial year, e.g. `FMT2627-000001`), and TCS on overseas holiday packages (threshold and rates; no PAN means the higher rate). A credit note is issued automatically when a booking is refunded.
- **Messages:** the email, SMS and WhatsApp text for booking confirmed, cancelled, refunded, failed, and the staff alert, with `{{placeholders}}`, a DLT / WhatsApp template ID, *Send a sample*, and a log of what was sent. Providers are set in **Payment & notification gateways** (email: SMTP, SendGrid, Amazon SES; SMS: MSG91, Twilio; WhatsApp: Gupshup, Twilio, Interakt).
- **Emails:** every email (the messages above and the built-in ones: visa checklist, holiday details, sign-in, sign-up and password codes, wallet, group bookings, partner and staff notices, reports) uses one branded layout, `backend/resources/views/emails/layout.blade.php`, built from the plain text by `EmailRenderer` (sent by `NotificationService` or `BrandedMail`). Logo, colours, contacts, social icons (Platform settings → Social links) and the registered address (Pages → Company details) come from the site's tenant. `php artisan email:previews <folder>` writes every email as an HTML file with sample data (sends nothing); the *Email previews* workflow screenshots them on desktop, phone and dark mode.
- **Website pages:** privacy policy, terms, refund and cancellation policy, disclaimer, about us, and any extra page. The starter text is a draft for your lawyer; until a page is published the website keeps its built-in page.
- **Failed bookings:** paid bookings the supplier refused, paid bookings not ticketed after 30 minutes, and gateway payments where the customer never came back. Issue by hand (enter the PNR / ticket numbers) or refund in one click.
- **GST register:** every invoice and credit note for a financial year, with CSV download for your CA.
- **Security & health:** wrong-password lock-out, how long staff and customers stay signed in, which roles must turn on two-factor login, alert emails, backup retention, and system health.

Every user can turn on two-factor login (any authenticator app) under **Login security**.

Phase 2 and 3 tabs in **Admin settings**:

- **Platform & currencies:** maintenance mode (visitors browse but cannot book or pay), unpaid-hold expiry, ticketing alert hours, supplier error pause, search cache; which currencies visitors may pay in, exchange margin, fixed rates, and country → currency.
- **Banners, offers & FAQ:** home banners (with image upload), offers with coupon codes, FAQ, popular routes, and the Google title/description per page. A partner's items replace the main site's on the partner's website. Shown on the storefront by `storefront/js/extras.js`.
- **Analytics & ads:** Google Analytics 4, Tag Manager, Google Ads (with purchase conversion label) and Meta Pixel IDs per website. Only IDs are stored; the storefront loads the standard tags and reports a purchase on the confirmation page.
- **Fraud checks:** every paid booking is scored (high value from a new account, throw-away email, many bookings or failed payments from one contact, the same traveller many times, last-minute expensive international trips). Flagged bookings are listed here and emailed to the alert list; nothing is blocked automatically.
- **Agent sign-ups:** agents apply at `/agent-signup` with PAN, GSTIN and KYC documents (stored privately). Approve to create the agent account (optionally with document expiry dates) or reject with a reason; the applicant is emailed either way.
- **Rewards & alerts:** loyalty points, refer-a-friend points, and fare drop alerts. Points are off by default. When on:
  - **By service:** each service (flights, hotels, buses, cabs, holidays, insurance, visas, cruises, activities) has its own on/off, earn % (the share of the amount paid that comes back as points) and max use % (how much of a booking points can pay for). Defaults: 0.25% back on everything, 0.5% on hotels and holidays, points can pay up to 20%.
  - **Programme:** value of 1 point (default ₹0.25), minimum to use (200), expiry (12 months), points added after the trip (default, 1 day after travel) or when the booking is confirmed, use at checkout, and optionally move points to the wallet.
  - **Bonus campaigns:** a multiplier (for example 2x) for chosen services between two dates.
  - **White-label partners:** each partner uses FyndMyTrip's programme, runs its own (if Admin settings allow it), or switches points off, from **Loyalty points** in its portal menu.
  - Only signed-in customers earn and use points; agents and B2B logins earn commission. Points used at checkout come off the total like a coupon (reports subtract them from profit) and come back if the booking is not paid, is cancelled or refunded; points earned are taken back on a refund.
  - The Rewards tab also shows points out there, their value (liability), use by service, recent activity, and lets staff find a customer and add or remove points.
- **Reports:** profit (margin, GST, commission, net) by booking, agent, partner, supplier, service or month; sales; cancellations and refunds; searches to bookings; GSTR-1 (B2B, B2CS, credit notes, HSN/SAC); TCS and TDS by quarter. Every report downloads as CSV.
- **Roles:** what each role may do (super admin only). A changed role is no longer reset by the deploy seeder; *Reset to built-in* undoes it. Extra rights for one person: `PUT /api/tenants/{tenant}/users/{user}/rights`.
- **Change history:** who changed which rule, setting, gateway, template, page, role, user or account, with old and new values (secrets hidden).
- **Tax & invoices** also has **TDS on agent commission** (section 194H): off until you switch it on; the agent's wallet gets the commission after TDS and the TDS report lists it per PAN. Confirm the rates with your CA.

Other new pages in the portal: **Offline bookings** (enter one booking made by phone or elsewhere, or import a CSV; invoices and reports include them), **Corporate travel** (switch it on for a company account; travel policy, approvers, employees' trip requests, monthly statement with cost centres), **Webhooks** (partners and API customers get signed POSTs on booking confirmed, ticketed, cancelled, refunded and failed; HMAC-SHA256 of `timestamp.body`, header `X-FyndMyTrip-Signature: sha256=…`, retried for a day), and **Rewards & privacy** (points, referral link, fare alerts, offers consent, download my data, delete my account).

Margin and commission rules can have **valid from / until** dates for seasonal pricing.

The portal bundle is rebuilt from the original build plus every patch script with `bash tools/build_portal.sh`.

## Supplier routing (several suppliers, lowest price)

**Admin → Supplier routing** (super admin, platform staff, white-label admins) decides, per service (flights, hotels, buses, cabs, insurance, cruises, activities):

- **Which suppliers are used** (a switch per supplier) and their **priority**. For flights, each supplier can also be limited to some airlines (*Only these airlines*, e.g. `6E, AI`) or kept away from some (*Never these airlines*).
- **How offers are combined:** *Lowest price* (default: ask every supplier; when two sell the same flight/hotel/bus it is listed once, at the lowest customer price after margin, and booked with that supplier), *Priority* (same, but the higher-priority supplier wins a duplicate even if dearer), or *First supplier only* (the next one is asked only if the first fails or has nothing).
- **Duplicates:** the same flight = same flight numbers and departure times, cabin, refundability and baggage, however each supplier spells the flight number. The same hotel = the supplier's shared property id when sent (`raw.match_key`), otherwise city + hotel name + stars, room type, meal plan and nights.
- **Fallback:** if the chosen supplier can no longer sell it at price check, the booking moves to the next supplier for the same product, as long as it costs at most *N %* more (default 5 %, 0 = never more; the customer sees the new amount before paying). If the hold itself fails, it moves only to a supplier that is not dearer. Every booking keeps which supplier it went to, the other suppliers' prices and any fallback (`metadata.supplier_routing`).
- **Statistics and recommendations** (how often each supplier was cheapest, per airline for flights, average reply time, errors) and a **live price comparison** for any search. Customers never see supplier names or prices.

A white-label partner follows FyndMyTrip's routing until it saves its own. Akbar Travels, Riya, OYO and FabHotels are in the supplier list (credentials can be saved), shown as *Waiting for API docs* until their adapters are built; `config/suppliers.php` → `integrated_modules` says which services each adapter really serves. `DemoSecondSupplierSeeder` adds a second demo flight and hotel supplier (demo site only) so the comparison can be seen. Deploy: `php artisan migrate` (migration 000080 adds the tables and the supplier list).

## Card, UPI and net-banking payments

Add the Razorpay and/or Stripe keys in **Payment & notification gateways** and route methods to them in **Payment gateway routing**. Test keys (`rzp_test_…`, `sk_test_…`) take test payments only. With keys in place, every *Pay* button opens the real Razorpay checkout or a Stripe Checkout window, and the booking is confirmed only after the server has checked the payment with the gateway; without keys the old simulated payment is used. Refunds of gateway payments go back to the card automatically.

**Partners' own payment gateway (Partner gateways page):** a partner can take payments on its own tested Razorpay/Stripe keys. With wallet settlement, each booking paid on the partner's gateway takes our price out of the partner's wallet. When the wallet can't cover a booking, the customer is not blocked: that payment goes through FyndMyTrip's gateway instead, the booking money stays with us, and the partner only gets its commission in its wallet (and pays our collection fee, if staff set one). With invoice settlement there is no wallet check; the amount is recorded as due.

Set these webhook URLs in the gateway dashboards, with the webhook secret saved in the same settings:

- Razorpay: `https://api-demo.fyndmytrip.com/api/payments/webhooks/razorpay` (event `payment.captured`)
- Stripe: `https://api-demo.fyndmytrip.com/api/payments/webhooks/stripe` (event `checkout.session.completed`)

## Storefront and its 54 templates

`storefront/` is a plain HTML/CSS/JS app (ES modules, no build step) for customers. It covers the whole journey for every service: search, results (sort and filters), details (seat map for buses), traveller details with guest checkout or sign-in, payment (UPI, cards, net banking, international card, or the customer's wallet) and the confirmation with ticket/voucher and invoice download.

Each template is a full design: its own colours, fonts, corner and shadow style, and its own layout for every page: header (7 layouts), home/search (10), results (8), details (5), traveller form (5), payment (6) and footer (4). Any two templates differ on at least 4 of those 7 page layouts. See them all at `/#/templates` on the storefront.

- **Theme studio** (`storefront/studio.html`, and in the portal at **Theme studio** and inside **White-label settings › Homepage template**): pick any template and step through Home, Results, Fare details, Travellers, Payment and Confirmation in a desktop frame and a phone frame side by side, with the partner's own name and logo. It runs the storefront in preview mode (`index.html?preview=1&template=N`) with sample Delhi–Mumbai flights: nothing is booked or charged, no analytics tags load, and the sample data stays apart from a real session. "Use this template" fills the setting; Save publishes it. The portal finds the storefront at `/store/` (set `window.FMT_STOREFRONT_URL` if it lives elsewhere).
- **OTA kit** (`storefront/js/kit.js`, `css/kit.css`), shared by all 54 templates and coloured from each template's theme: hero illustration per service, a promise strip, coupon tickets with copyable codes, a popular-routes board, destination cards, From/To swap, results filters (stops, departure time, airline/operator with lowest price), Cheapest/Fastest/Earliest tabs, best-value badges, airline monograms and payment marks.
- **Admin dashboard command center** (`tools/admin-studio/`): period switch, bookings, gross sales, net profit and margin, wallet, sales by service, items needing attention, top partners and shortcuts (margins, commissions, partners, Theme studio).

- **Which template shows:** the white-label partner's choice in the portal (Storefront settings → template, `template_id`), returned by `GET /api/whitelabel/current`. `?template=N` in the URL previews another one for that browser session.
- **Deploy:** upload `storefront/` to the partner's web root (or any static host) and set `apiBase` in `storefront/config.js`. Add the storefront's origin to the API's `CORS_ALLOWED_ORIGINS`.
- **Adding or changing templates:** edit `storefront/js/templates.js`, then run `node tools/storefront/sync-templates.mjs` to regenerate `backend/config/whitelabel_templates.php` so the portal's template picker lists the same set.

## Paying for packages and visas

Holiday packages (`POST /packages/{slug}/bookings`) and visa applications (`POST /visa/{id}/applications`) create a held booking that the traveller pays for with `POST /holiday-bookings/{id}/confirm` or `/visa-bookings/{id}/confirm` (wallet amount) and, for any remainder, `/pay` (gateway method). Paid bookings become *confirmed* and get an invoice; the ops team then issues vouchers / processes the visa. `VisaSampleProductSeeder` adds six sample visa products.

## Partner API (B2B / Connect)

API partners book through `/api/partner/v1` with the credentials issued under **Tenants → API credentials** (client ID and secret, an allowed domain, the services it may use, and a per-minute rate limit).

1. `POST /api/partner/v1/token` with `client_id` and `client_secret` returns a bearer token, valid for one hour.
2. Search with `POST /{service}/search`, hold with `POST /{service}/bookings`, then pay from the partner's prepaid wallet with `POST /{service}/bookings/{id}/confirm`. Services are `flights`, `hotels`, `bus`, `cabs`, `insurance`, `cruises` and `activities`.
3. Read bookings with `GET /bookings` and `GET /bookings/{id}`, and cancel with `GET /bookings/{id}/cancellation-quote` and `POST /bookings/{id}/cancel`.

The calls act as the partner account's API user, so its margin rules, wallet and reports apply. Developer docs are at `/api/partner/v1/docs`, with OpenAPI at `/api/partner/v1/openapi.json`.

## GST invoices

Invoices read GSTINs from each account's **Business registration / GSTIN** field. For the seller, that's the booking's account, falling back to the platform (Master) account.

Each invoice shows the GSTINs, the place of supply and the SAC code:

| SAC | Bookings |
|---|---|
| 998551 | Transport |
| 998552 | Hotels |
| 998555 | Holiday packages |
| 998559 | Everything else |

The GST on the service fee (18% unless changed in Admin settings) is split into CGST + SGST when the seller and buyer are in the same state, and charged as IGST when they're in different states. International flights require each traveller's passport number, date of birth, and a passport expiry after the travel date.

## Margin (markup) rules

Managed at **Margin rules** in the portal, or `/api/markup-rules`.

- **Who it applies to:** Everyone, Admins (super admin + platform staff), Staff users, White-label partners, API partners, Agents, Sub-agents, Direct customers.
- **Which service:** all services, or one of flights, hotels, buses, cabs, holidays, insurance, visa, cruises, activities.
- **Optionally only for** one chosen account and/or one chosen user (within your own hierarchy).
- **Type:** % of net fare, flat per booking (PNR), flat per passenger, flat per destination/route; optional domestic/international and supplier scope.
- **Which rule wins:** the nearest account up the chain that has a matching rule; inside it the most specific rule (user → account → service → user type → supplier → scope). Rules from levels above are a ceiling that can't be exceeded.
- **Who can edit:** super admin, platform staff, white-label admins, agents, API users (`markup.manage`). Sub-agents can only view (`markup.view`). Direct customers have no access.
- **Check a margin** (`POST /api/markup-rules/preview`) shows the margin and sell price a chosen user or account would get.

## AI & automation (no subscription needed)

Admin menu **AI & automation** (super admin and staff). Everything below runs on your own server with
rules and statistics, so it costs nothing:

| Feature | Free, built in | Needs your own AI key (optional) |
|---|---|---|
| Auto-ticketing: retries paid bookings the supplier failed or left unticketed (2, 5, 15, 30 min back-off), checks the supplier first so nothing is booked twice, then alerts staff or refunds | Yes | No |
| Workflows: "when X happens and Y is true, do Z" rules, 8 ready-made recipes, test on past bookings before switching on | Yes | No |
| Forecast of bookings and sales for 14 days (Holt-Winters, weekly pattern) | Yes | No |
| Anomaly alerts (failed bookings, sales drops, supplier failure spikes) | Yes | No |
| Demand ideas (searched but not booked routes), customer segments, win-back and hotel cross-sell lists | Yes | No |
| Smart flight ranking (Cheapest, Fastest, Best value tags) | Yes | No |
| Ask your data in plain English ("sales by service last 30 days") with a chart | Yes, for common questions | Understands unusual wording |
| Daily briefing by email | Yes | Friendlier wording |
| Website chat assistant | Off | Yes |

**Your AI** tab: choose No AI (default), Gemini, any OpenAI-style service (OpenAI, Groq, OpenRouter, or a
free self-hosted Ollama / LM Studio on your own machine), or Anthropic. The key is stored encrypted and is
never shown again.

Deploy: run migrations (adds `workflow_rules` and `workflow_runs`) and keep the Laravel scheduler cron
(`* * * * * php artisan schedule:run`); it runs `workflows:run` every minute and `automation:briefing` hourly.

## Testing

```bash
cd backend && composer install && cd ..
e2e/run.sh
```

Runs the backend test suite, then on a throwaway SQLite database seeded with the demo hierarchy (all passwords `password`):

- **API run:** each of 9 user types (super admin, staff, direct customer, white-label admin, agent, sub-agent, direct agent, API partner, and a staff user created by the white-label admin) searches, holds and pays for a flight, hotel, bus, cab, cruise, activity and insurance booking. The margin charged is checked against the rules. It also covers holiday packages, the white-label storefront, visa, reports, invoices, refunds and permission boundaries.
- **Browser run:** Playwright drives `frontend/` against the local API. It covers creating, editing, previewing and filtering margin rules, read-only and hidden views per role, and 20 pages × 5 roles with no JS errors.
- **Website bookings:** in the real website, every service (flights, hotels with 2 rooms, buses with 2 seats, cabs, cruises, activities, insurance, holiday packages, visa) from the search page through results, traveller details, review & pay and the confirmation, as customer, guest and every partner/admin role. It checks the amount paid equals the price the results page quoted, and covers coupons, add-ons, wallet / wallet + gateway / gateway payment, invoices in My Trips and an admin cancel + wallet refund.

- **Storefront run:** for each of the 54 templates, a browser books for real through that template's pages (home search → results → details → travellers → payment → confirmation) and checks the booking is ticketed and shows in the customer's My bookings. Services, payment methods and guest vs signed-in rotate across templates, so every service and every page layout is booked through. It also checks every template at phone width for sideways scrolling.

Results and screenshots go to `e2e/results/`.
