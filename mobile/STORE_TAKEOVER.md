# Replacing the old FyndMyTrip store apps with ours

FyndMyTrip already has apps in Google Play and the App Store, built long ago by a white-label vendor. We do **not** delete those listings. Our app goes out as an **update of the same listings** (same Android package name, same iOS bundle ID). Then:

- every phone that has the old app gets ours through a normal store update,
- the listing keeps its reviews, rating, ranking, download count and URL,
- nobody has to search for or install a "new" app.

Deleting the old app and publishing a new one would lose all of that, and on Google Play a package name can never be used again once its app is deleted.

## 1. Who owns the listings?

Open each console and look for the FyndMyTrip app.

| You see it in… | Meaning | What to do |
|---|---|---|
| **Your own** Play Console account (your name / AFYND PRIVATE LIMITED as the developer) | You own it; the vendor only has user access | Section 2: remove the vendor's users |
| Only in the **vendor's** Play Console account | The vendor owns it | Section 3: transfer the app to your account |
| **Your own** App Store Connect account | You own it | Remove the vendor's users (section 2) |
| Only in the **vendor's** Apple account | The vendor owns it | Section 4: Apple app transfer |

The developer name shown on the public store page tells you quickly: if it says the vendor's company, the app is in the vendor's account.

## 2. Remove the old development team's access (app in your account)

**Google Play Console** (you must be the account owner or an admin):

1. Play Console → **Users and permissions**.
2. For each vendor person (and each vendor **service account**, the `...iam.gserviceaccount.com` emails: those are their build robots): open it → **Remove user** (bottom of the page) → confirm.
3. Tab **Invitations**: cancel any pending invitations from the vendor.
4. **Setup → API access**: if a Google Cloud project of the vendor's is linked, unlink it.
5. **Account details**: check the developer email, phone and website are yours, not the vendor's.
6. **Payments profile** (if the app ever sold anything): Play Console → Settings → Payments profile, make sure it is yours.

**App Store Connect**:

1. **Users and Access** → select each vendor person → **Remove User**.
2. **Users and Access → Integrations → App Store Connect API**: revoke the vendor's keys.
3. developer.apple.com → **Certificates**: revoke certificates the vendor made (Apple Distribution, push). Revoking does not take the live app off the store; it only stops them signing new builds.

Do this **after** you have what you need from the vendor (section 5), so they can still export it for you, but before you publish our app.

## 3. App is in the vendor's Play account: transfer it

Google moves an app between two developer accounts with all its users, reviews and stats. Only the vendor (the current owner) can start it.

1. You: Play Console → **Account details**, copy your **Developer account ID** and your account's **transaction ID** (from the US$25 registration receipt in Google Payments).
2. Vendor: Play Console → Settings → **App transfer** (or Google's "Transfer apps" support form), enters your account ID and transaction ID, picks the FyndMyTrip app and submits.
3. You accept the transfer in your Play Console. It usually completes in a few days.
4. The app arrives with its Play App Signing setup intact. Then do section 2 for any vendor users that came along.

If the vendor refuses or has gone, Google support can sometimes help with proof of trademark/brand ownership, but it is slow; keep this conversation polite and get the transfer.

## 4. App is in the vendor's Apple account: App Store transfer

1. Vendor: App Store Connect → the app → **App Information → Transfer App**. They need your **Apple Team ID** (developer.apple.com → Membership details) and the Apple ID of your Account Holder.
2. Apple blocks a transfer while the app has: a version waiting for review, TestFlight builds in beta, a pending agreement, or an iCloud container / Sign in with Apple / App Groups the vendor can't release. The vendor's screen lists what is blocking.
3. Your Account Holder accepts it under App Store Connect → Apps (a banner appears).
4. The **bundle ID moves with the app** to your team; it is then usable in our build.

Push notification and Sign in with Apple users of the old app may need re-linking after a transfer; our app uses neither today.

## 5. What to get from the vendor before cutting them off

| Item | Why |
|---|---|
| Android **package name** and iOS **bundle ID** | Our build must use exactly these (`store/existing-listing.json`) |
| Android **signing**: is the app in **Play App Signing**? | See section 6 |
| If not in Play App Signing: the original **.jks/.keystore**, alias and passwords | Without it, Google will not accept an update |
| Highest **versionCode** ever uploaded (Play → App bundle explorer) and the iOS **build number / version** live now | Ours must be higher |
| A **customer export**: email, name, phone, and the password hash if they stored **bcrypt** | So customers can sign in to the new app (section 8) |
| The **deep link scheme / domain** the old app used, if any | Old links keep opening the app |
| Whether the old app checks a **minimum version** from some server | Lets us push old installs to update (section 9) |

## 6. Android signing (Play App Signing and the upload key)

- **App is in Play App Signing** (Play Console → Test and release → Setup → **App signing** shows "Releases signed by Google Play"): Google holds the real signing key, the vendor only had an *upload key*. You can **request an upload key reset** on that same page ("Request upload key reset"), reason "I want to use a new upload key", and upload our certificate `upload_certificate.pem` (in project files, `fyndmytrip-mobile/store-takeover/`). Google switches it in about 2 days. After that our GitHub workflow can upload. The vendor's upload key then stops working, which also locks them out.
  - Our upload certificate: `CN=FyndMyTrip, O=FyndMyTrip, L=Chennai`, SHA-256 `60:64:CA:C6:82:84:66:3E:FC:EA:76:66:D8:03:C7:45:B2:34:39:41:CD:A8:D5:27:D2:E4:10:99:61:79:1E:F3`.
- **Not in Play App Signing** (very old apps): every update must be signed with the vendor's original key. Get the keystore + passwords from the vendor, then enrol the app in Play App Signing (same page, "Use the key from my old keystore", Google's PEPK tool), and then reset the upload key to ours as above.
- **Key lost and not in Play App Signing**: the listing cannot be updated by anyone. The only route is a new listing with a new package name, plus a final update of the old app (by the vendor) telling users to move. Find this out first.

iOS has no such problem: once the app is in your Apple team, Xcode/our workflow signs it with your own certificates.

## 7. Build numbers and version

The stores only accept an update whose number is **higher** than the old app's:

- Android: `versionCode` above the highest the old app ever uploaded (any track, including closed tests).
- iOS: the version (e.g. 3.0.0) above the version live now, and a build number above the last one.

Put the old app's details in `store/existing-listing.json`:

```json
{
  "android": { "package": "com.vendor.fyndmytrip", "lastVersionCode": 57, "lastVersionName": "2.3.1" },
  "ios": { "bundleId": "com.vendor.FyndMyTrip", "appleId": "1234567890", "lastBuildNumber": 12, "lastVersion": "2.3.1" }
}
```

`app.config.js` then:
- builds FyndMyTrip's app under those IDs (Android and iOS may differ),
- adds `lastVersionCode` / `lastBuildNumber` to the workflow's run number, so every upload is above the old app and still goes up each time,
- refuses to build an iOS version that isn't higher than `lastVersion` (enter e.g. `3.0.0` in the workflow),
- shows a note on the sign-in page for people coming from the old app.

White-label partner builds are not affected.

## 8. Customers and logins

**2026-12-07: the vendor did not provide an export, so we start fresh.** People from the old app create a new account (the sign-in page's note links straight to Create account). The import below stays available if an export ever arrives.

The old app's accounts live in the vendor's system, not ours. After the update, people open our app signed out (a new app can't read the old app's login).

1. Get a CSV export from the vendor: `email,name,phone` and, if possible, `password_hash`.
2. Import it on the server (try `--dry-run` first):

   ```bash
   php artisan customers:import /path/old_customers.csv --dry-run
   php artisan customers:import /path/old_customers.csv
   ```

   - An email that already has an account is skipped and never changed.
   - A **bcrypt** hash (`$2y$`, `$2a$`, `$2b$`) is kept, so the customer's old password keeps working.
   - Anything else (or no hash) gets an unusable password: the customer taps **Forgot password?** in the app, gets a code by email, sets a new password and is signed in, all in the app.
   - No email is sent by the import. If you want to tell customers, send one announcement yourself.
3. Old **bookings** are not imported (different booking system). Point customers to the vendor's records or keep a support note.

## 9. Moving everyone onto the new app

- **Store auto-update** reaches most phones within days (on by default on Android and iOS).
- **Old app forcing an update**: only possible if the vendor built a "minimum version" check into it. Ask (section 5); if it reads a value from their server, they can switch it on once ours is live.
- **Our app, from now on**: set `MOBILE_MIN_BUILD_ANDROID` / `MOBILE_MIN_BUILD_IOS` in the API `.env`. A phone with a lower build sees only an "Update the app" page with a button to the store (`app_links` in Admin settings → Platform give the store URLs; Android falls back to the Play page of the package). Leave both at 0 until you need them, and raise them only after the new build is live in that store.

## 10. Release steps

1. Sections 1–6 done; `store/existing-listing.json` filled in (one small PR).
2. GitHub secrets set (STORE.md). For iOS, the App Store Connect API key from **your** team.
3. Actions → Mobile store release → Run workflow, version above the old one (e.g. `3.0.0`), live API and domain.
4. Android lands as a draft on Internal testing; iOS lands in TestFlight. Test on a phone that has the **old app installed**: install the update over it and sign in.
5. Promote to Production with a **staged rollout** (Play: start at 10–20%, watch crashes and reviews, then 100%). On iOS use "Phased release".
6. Update the listing text and screenshots (`store/listing.md`, `store/screenshots/`).
