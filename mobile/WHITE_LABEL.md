# White-label partner apps on Google Play and the App Store

One codebase, one build per partner. Each partner's app has its own name, app ID, icon, splash, colours and domain, and it is published from the partner's **own** store accounts.

## Why the partner's own accounts

- **Apple, guideline 4.2.6.** Apple rejects apps "created from a commercialized template or app generation service" unless the app is submitted by the business whose content it carries. So every partner needs its own Apple Developer account (organisation, US$99 a year, needs a D-U-N-S number), and the app is uploaded under that account.
- **Google Play.** Google allows one account to publish many apps, but its spam and impersonation rules reject near-copies and apps that look like someone else's brand. Publishing from the partner's own Play account (US$25 once, organisation verification) is the safe default. The portal also allows "publish under FyndMyTrip's Play account" for partners who want that.
- In both stores the app must be clearly the partner's: own name, own icon, own listing text, own privacy policy and support contact. The portal checks all of this before it lets a partner send the app for build.

## Who does what

| Step | Who | Where |
|---|---|---|
| 1. Create Apple Developer + Google Play accounts | Partner | developer.apple.com, play.google.com/console |
| 2. Invite FyndMyTrip as a user (Apple: App Manager; Play: Admin for the app) and tick "access granted" | Partner | Portal → Mobile app → Stores |
| 3. Branding: app name, app ID, icon (1024×1024 PNG, no transparency), splash, colours | Partner | Portal → Mobile app → Branding |
| 4. Store listing: descriptions, privacy policy, support, screenshots, reviewer login | Partner | Portal → Mobile app → Store listing |
| 5. Send for build (only allowed when the build checklist is green) | Partner | Portal → Mobile app |
| 6. Create the app records (bundle ID in Apple, app in Play Console) | Staff | App Store Connect, Play Console |
| 7. Add the partner's signing secrets to the GitHub environment `partner-<slug>` | Staff | GitHub → Settings → Environments |
| 8. Run "Mobile store release" with `partner = <slug>` | Staff | GitHub → Actions |
| 9. Test on TestFlight and Play internal testing, then mark "Partner tested" | Partner + staff | Phones, portal Progress tab |
| 10. Submit for review, set status, paste the store links when live | Staff | Store consoles, portal Progress tab |

The Progress tab shows each step (todo, in progress, done, blocked) to the partner, with a note from staff. When the app is live, `/whitelabel/current` returns the store links so the partner's website can show "Get the app" badges.

## Who can sign in to which app

Each app and website only accepts its own brand's accounts. A brand is FyndMyTrip or one white-label partner, including the agents and sub-agents under it.

- The Acme Travel app accepts Acme's customers, admins, staff and agents. It refuses FyndMyTrip's customers, agents and staff.
- The FyndMyTrip app refuses partners' customers and agents.
- The same email can have a separate account on each brand. Each app signs in to its own account.
- Sign-up, password reset and agent sign-up follow the same rule.
- If an app session belongs to another brand (for example from before this rule), it is ended and the app signs out.
- The portal on the main FyndMyTrip address still lets partners' admins, staff and agents in, because that is where they manage their account. Partners' customers cannot sign in there.

## One-time setup (staff)

1. Pick a long random token (at least 24 characters) and set it in two places:
   - the API's environment: `MOBILE_BUILD_TOKEN=<token>`
   - GitHub repository secret `MOBILE_BUILD_TOKEN` with the same value
   Without it, `GET /api/mobile-build/<slug>` answers 404 and partner builds cannot fetch their branding. Staff can also download the build config from the portal and use `--from-file` instead.
2. For each partner, create the GitHub environment `partner-<slug>` and add that partner's secrets, with the same names as for our own app (see [STORE.md](STORE.md)):
   - Android: `ANDROID_UPLOAD_KEYSTORE_BASE64`, `ANDROID_UPLOAD_KEYSTORE_PASSWORD`, `ANDROID_UPLOAD_KEY_ALIAS`, `ANDROID_UPLOAD_KEY_PASSWORD`, `PLAY_SERVICE_ACCOUNT_JSON` (a service account in the partner's Play account)
   - iOS: `APPLE_TEAM_ID`, `ASC_KEY_ID`, `ASC_ISSUER_ID`, `ASC_KEY_P8` (an App Store Connect API key from the partner's team)
   Make a new upload keystore per partner and keep a copy; Play needs the same key for every update.

## What the build does

`mobile-release.yml` with a partner slug:

1. `scripts/partner-brand.js <slug>` fetches the partner's settings from the portal, checks them again (app ID not under `in.fyndmytrip`, no "FyndMyTrip" in the name, colours valid, domain set, icon 1024×1024 with no transparency) and writes `partners/<slug>/brand.json`, `icon.png`, `splash.png`, `STORE.md` and EAS profiles. The reviewer password is never written to disk.
2. `app.config.js` reads `APP_PARTNER=<slug>` and builds the app with the partner's name, bundle ID / package, icon, adaptive icon, splash, scheme, colours and storefront domain. The app then sends the partner's domain with every API call, so bookings, prices and inventory belong to that partner.
3. Android goes to the partner's Play internal testing track as a draft; iOS goes to the partner's TestFlight.

To try a partner build locally: `APP_PARTNER=demo-acme npx expo export --platform web` (a sample partner lives in `partners/demo-acme`).

## Store approval checklist

The portal's checklist covers these. Items marked **build** must be green before "Send for build"; **store** items must be green before review.

- **build** App name: at most 30 characters, unique among partners, no "FyndMyTrip".
- **build** App ID: reverse domain the partner owns (e.g. `com.acmetravel.app`), not `in.fyndmytrip.*`. It cannot change after the first build.
- **build** Icon: PNG, exactly 1024×1024, no transparency (Apple rejects alpha icons).
- **build** Colours, storefront domain, partner account active.
- **store** Apple team ID and access granted; Play account (and access, if the partner publishes).
- **store** Privacy policy URL on the partner's domain, support URL or email.
- **store** Short description (up to 80 characters) and full description (80 to 4,000), written for the partner. The portal warns when the text is more than 80% the same as another partner's or ours (Google flags copy-paste listings).
- **store** Screenshots: at least 3 iPhone (1290×2796 or another Apple size) and 2 Play (long side at most twice the short side, e.g. 1080×1920).
- **store** Reviewer login: a customer account on the partner's site with a working password, so the reviewer can search and book. Not an agent or admin account.
- Account deletion: the app already has "Delete account" under Account (both stores require it).
- Payments: travel bookings are real-world services, so they use the normal payment gateway, not in-app purchase (Apple 3.1.3(e), Play payments policy).

## Reviewer pack (what to paste in the review notes)

```
This is <App name>, the travel booking app of <Company>, who operates <domain>.
Sign in: Account > Sign in with <reviewer email> / <password> (a customer account).
To test a booking: Flights > Search > pick a flight > Continue > fill traveller > Pay with UPI (test mode).
Payments are for real-world travel services and go through our payment gateway.
Account deletion: Account > Delete account.
```

`partners/<slug>/STORE.md` (written by the build) fills in everything except the password, which staff copy from the portal.

## Screenshots

`e2e/store_screenshots.js` makes the full set from a partner web build:

```
APP_PARTNER=<slug> npx expo export --platform web --output-dir /tmp/dist-<slug>
# serve it, then:
NATIVE=1 APP_URL=http://127.0.0.1:8041 OUT_DIR=shots/iphone node e2e/store_screenshots.js
SHOT_SIZE=play NATIVE=1 APP_URL=http://127.0.0.1:8041 OUT_DIR=shots/android node e2e/store_screenshots.js
```

`NATIVE=1` sends API calls without the browser's Origin, as the phone does, so the screens show the partner's brand.

## Tests

- `node e2e/whitelabel_test.js`: app.config.js for our app and partner builds, and partner-brand.js against a fake API (rules, icons, token, no password on disk).
- `mobile-apps.yml` builds the `demo-acme` Android app in CI and checks the APK's package and label.
- `backend/tests/Feature/MobileAppTest.php` and `e2e/ui_mobile_apps_e2e.js` cover the portal page and API.
