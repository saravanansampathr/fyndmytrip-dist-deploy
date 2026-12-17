# FyndMyTrip mobile apps (Android and iOS)

One app for customers (B2C) and partners (B2B), and one codebase for every white-label partner's own app. One codebase (Expo / React Native, TypeScript) builds both the Android and the iOS app. It talks to the same API as the website (test builds use the demo API `https://api-demo.fyndmytrip.com/api`; store releases use the live API `https://api.fyndmytrip.com/api` and refuse the demo one) and books the same way as the storefront in `storefront/`.

## What the app does

- **Home**: brand hero with greeting, currency and notifications bell, a grid of every service, your recent searches, an offers carousel, holiday packages and popular routes.
- **Search** every service on its own screen: flights (one way or round trip, airport sheet with swap, adults, children 2-11 and infants under 2), hotels, buses (seat map, boarding and dropping points), cabs, holiday packages, cruises, activities, travel insurance and visas. Dates come from a calendar sheet and travellers / rooms / class from a counter sheet. Recent searches are kept on the phone.
- **Results**: round-trip flights pick the onward flight, then the return (both shown in a leg bar, "Change" goes back); hotels show one card per hotel and the room is chosen on the hotel page. A date strip (cheaper day in one tap), Cheapest / Fastest tags, a flight timeline, and a floating Sort / Filter pill that opens sheets (price, departure, duration; non-stop, refundable, departure time, airline or operator).
- **Promo codes** for flights on the payment screen (applied while the booking is held, total updates).
- **Checkout**: traveller details (flights: Adult 1, Child 1, Infant 1 with their own titles, date of birth required for children and infants and checked against the same age rules as the API), contact, then payment by UPI, credit or debit card, net banking, international card or the customer's wallet.
  - Guests book flights, hotels, buses and holidays **without an account**. A guest session only opens its own booking and never signs the guest in (same rule as the website). Cabs, cruises, activities, insurance and visas need an account.
  - Real payments use the gateway set in Admin settings: Razorpay Checkout opens inside the app; Stripe opens its hosted page and the app checks with the API when the customer comes back. With no keys set, the API's simulated payment is used, like the website.
  - Prices follow the fare rule: one **Base Fare** (our markup and our GST folded in) plus the airline's own tax lines (K3 GST, fuel surcharge, other taxes). Our fee never shows as its own line.
- **Confirmation** with booking ID, PNR / ticket numbers, ticket or voucher PDF and invoice PDF (opens the phone's share / save sheet).
- **My Trips**: upcoming and past bookings (route and airline for flights, lead traveller, days to go). **Trip details** shows the flight itinerary with web check-in (when the window is open) and flight status, travellers, the refund tracker, the booking timeline and **Need a change?** (date change, name correction, baggage, seat/meal, assistance: sent to the support desk with the booking). Also pay for a held booking, download documents, cancel with the refund quote shown first (refund goes to the wallet).
- **Offers** tab with every live coupon, **Wallet** tab with balance and statement, and **Notifications** (payment due, trips coming up, confirmations, refunds, new offers; built from your bookings and offers).
- **Account**: sign in with a password (show/hide eye) or a **one-time code** sent to email or mobile (with two-factor code if turned on; if the API has no code sign-in yet the app says so and goes back to password), create account, forgot password, wallet balance, currency, help and legal pages, sign out, and **delete my account** (Apple and Google require this in-app).
- **Currency**: prices show in the currency suggested for the phone's country (INR in India, USD/AED/GBP… elsewhere) and can be changed under Account. English only.

## Customers and partners in one app

The sign-in screen asks **Customer** or **Partner / Agent**. Partners use their partner-portal login. Anyone with a partner role (agent, sub-agent, white-label partner admin, partner staff, API partner staff, FyndMyTrip staff) gets:

- a **Dashboard** tab (no Offers tab): wallet balance, credit available and due date, bookings / sales / commission / markup for today, this week, this month or the quarter, bookings on hold waiting for payment, **Add money** (sends a bank transfer / UPI payment reference for checking, then lists each request as Being checked / Added to wallet / Rejected), "book for a customer" buttons for all 9 services, recent bookings, and a link to the partner portal for everything else (markups, sub-agents and staff, top-up, reports, website, shared services);
- **Bookings** (instead of My Trips) for their whole account, searchable by booking ID, customer email or phone;
- booking **for a customer**: the contact fields start empty so the ticket goes to the customer, payment from wallet **and credit**, and **Ticket without fare** on the confirmation;
- B2B fare lines (airline fare, airline taxes, convenience fee) where their login can see the supplier cost; otherwise the same Base Fare lines as customers.

What a partner can search and book (which suppliers and services are shared with their account) is decided by the API from their login, so the app follows whatever is switched on for them in the admin.

## White-label apps

A white-label partner's own app is this same code built with their settings (`app.config.js`):

| Setting | Example |
|---|---|
| `EXPO_PUBLIC_STOREFRONT_HOST` | `acmetravel.com` (their website domain; brand, logo, prices and inventory come from their account) |
| `EXPO_PUBLIC_WEBSITE_URL` | `https://acmetravel.com` |
| `APP_NAME` | `Acme Travel` |
| `APP_ID` | `com.acmetravel.app` (Android package and iOS bundle ID) |
| `APP_PRIMARY_COLOR` | `#0055aa` |
| `APP_ICON` | `./branding/acme/icon.png` (1024×1024) |

The app then shows the partner's logo (or name) and never FyndMyTrip's. The logo sits straight on the coloured header with no white box: upload it as a transparent PNG (or WebP/SVG) and the app paints it white on the brand-colour and dark headers; a JPEG can't be transparent, so on those headers the partner's name is shown in white instead (src/components/BrandLogo.tsx). FyndMyTrip's own app ships three transparent versions of its logo in assets/ (logo-color, logo-white, logo-ondark). On GitHub, **Actions → Mobile apps → Run workflow** takes the same fields and produces that partner's APK. For their store listing, build with EAS under their own (or your) Google Play / Apple accounts.

API partners integrate through the API; their staff can still sign in to the app as partners to see bookings and wallet.

## Settings

`app.json` → `expo.extra`:

| Key | What it is |
|---|---|
| `apiBase` | The API, e.g. `https://api.fyndmytrip.com/api` for live |
| `storefrontHost` | The website domain this app belongs to. The API uses it for brand, prices and partner (a white-label partner's own app sets its domain here) |
| `websiteUrl` | Where Terms, Privacy, Contact and Partner pages open |

They can also be set at build time with `EXPO_PUBLIC_API_BASE`, `EXPO_PUBLIC_STOREFRONT_HOST` and `EXPO_PUBLIC_WEBSITE_URL`.

App identity: name **FyndMyTrip**, Android package and iOS bundle ID **`in.fyndmytrip.app`** (change in `app.json` before the first store upload if you want another).

## Publishing to Google Play and the App Store

See [STORE.md](STORE.md): what to create once in Play Console and App Store Connect, which GitHub secrets to add, and the **Mobile store release** workflow that signs and uploads both apps. Listing text, data safety answers and screenshots are in [store/](store/).

## Builds

**Automatic (GitHub Actions, `.github/workflows/mobile-apps.yml`).** Every change under `mobile/` type-checks the app, builds an Android APK and an iOS Simulator build. Open the run under the repo's **Actions** tab and download **fyndmytrip-android-apk** to install on any Android phone (allow "install unknown apps"). The workflow can also be run by hand with a different API address.

**Store builds (needs your developer accounts).** With an Expo account (free) and the store accounts:

```bash
cd mobile
npm ci
npx eas-cli login
npx eas-cli build --platform android --profile production   # .aab for Google Play
npx eas-cli build --platform ios --profile production       # signed .ipa for the App Store
npx eas-cli submit --platform android                        # or upload the .aab in Play Console
npx eas-cli submit --platform ios                            # to App Store Connect / TestFlight
```

- Google Play: a Play Console developer account (one-time US$25). EAS creates and keeps the upload key.
- Apple App Store: an Apple Developer Program membership (US$99 per year). EAS creates the certificates and provisioning profile when you sign in with the Apple ID.
- `eas-cli build --profile preview --platform android` gives an APK to share with testers.

## Develop and test

```bash
cd mobile
npm ci
npx expo start            # scan the QR code with the Expo Go app, or press a / i for an emulator
npm run typecheck
```

Dependency pin: `package.json` `overrides` forces `minimatch` 11 under `@expo/fingerprint` (Expo's build-cache fingerprint tool, used only at build time). Expo SDK 58 still asks for minimatch 10, which has a moderate denial-of-service advisory (GHSA-g3hv-75wg-m249, fixed in 11.0.1). The tool only calls `new Minimatch()`, `.match()`, `.negate` and `.pattern`, which work the same in 11, and the project fingerprint hash is identical with either version. Remove the override once an Expo release depends on minimatch 11 (`npm ls minimatch` shows it), then check `npm audit` is still clean.

End-to-end check against a local API (same database setup as `e2e/run.sh`):

```bash
# from the repo root, after composer install in backend/
export BACKEND_DIR=$PWD/backend E2E_DB=$PWD/mobile/e2e/results/e2e.sqlite FX_FIXED_RATES="USD=0.012,EUR=0.011,GBP=0.0094,AED=0.044"   # currency journey needs rates
mkdir -p mobile/e2e/results && e2e/reset_db.sh
(cd backend && CACHE_STORE=file SESSION_DRIVER=file QUEUE_CONNECTION=sync RATE_LIMITS_ENABLED=false CORS_ALLOWED_ORIGINS=http://127.0.0.1:8040 DB_CONNECTION=sqlite DB_DATABASE=$E2E_DB php artisan serve --port=8010) &
(cd mobile && EXPO_PUBLIC_API_BASE=http://127.0.0.1:8010/api npx expo export --platform web --output-dir dist-web)
python3 e2e/spa_server.py mobile/dist-web 8040 &
(cd mobile && node e2e/app_e2e.js)    # 12 journeys, screenshots in e2e/results (SHOT_SCALE=2 for sharper ones, ONLY=<name> runs one)
(cd mobile && node e2e/store_screenshots.js)   # store screenshots into store/screenshots/
(cd mobile && node e2e/rework_e2e.js)      # sign-in options, round trip with a child and an infant, hotel rooms, Manage trip change request, agent Add money + wallet labels
(cd mobile && OUT=/tmp/tour FULL=1 node e2e/screen_tour.js)   # screenshots of every screen as guest, customer and agent
(cd mobile && node e2e/filters_e2e.js)      # every Sort option and Filter really orders / narrows the results, all services
(cd mobile && SHOTS=/tmp/sticky node e2e/sticky_header_e2e.js)   # Home and partner Dashboard keep their top bar while scrolling; service row follows (Android, small Android, iPhone)
(cd mobile && OUT=/tmp/ui node e2e/screens_ui.js)   # phone screenshots of Home, sign-in, results, Sort and Filter sheets
```

The 11 journeys: guest flight (airport sheet, calendar, travellers sheet, sort and filter sheets, date strip, promo code, UPI, recent search), guest bus with seats, cab needs an account, customer hotel by wallet then cancel (wallet statement and notifications), holiday pay later, offers tab, currency to USD, sign in / account / sign out, partner books for a customer from wallet, customer has no Dashboard tab, services follow the account.

## Layout

- `app/`: screens (expo-router). `(tabs)/` = Home, Dashboard (partners only), My Trips / Bookings, Offers (customers only), Wallet, Account; then `search`, `results`, `details`, `travellers`, `payment`, `done`, `trip`, `notifications`, `login`.
- `src/services.ts`: every service's search fields, offer reading and hold request (a port of `storefront/js/services.js`; change both together).
- `src/api.ts`, `src/store.tsx`, `src/money.ts`, `src/fare.ts`: API client, sign-in/currency state, money formatting, fare lines.
- `src/theme.ts`: colours (the brand colour comes from the white-label build), type scale and shadows.
- `src/components/`: `ui.tsx` (buttons, inputs, cards, tags, skeletons, sticky bar), `Sheet.tsx` (bottom sheet), `pickers.tsx` (calendar, travellers, place sheets), `SearchForm.tsx`, `Header.tsx`, Razorpay sheet.
- `src/recent.ts`, `src/inbox.ts`, `src/nav.ts`: recent searches, notifications inbox, search navigation.

Not in this version: push notifications (the in-app inbox is there), changing the brand colour at runtime from the API, Google/Apple sign-in, managing sub-agents and markups inside the app (done in the partner portal). Each can be added on top.
