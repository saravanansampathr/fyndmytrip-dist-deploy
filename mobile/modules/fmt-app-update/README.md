# fmt-app-update (local Expo module)

Google Play **in-app updates** for the app, so people get Play's own
"Update available" prompt inside the app instead of having to open
Play Store → Manage apps.

- `src/UpdateGate.tsx` asks Play on start and whenever the app comes back to
  the front (at most every 6 hours).
- Normal release: Play's **flexible** update dialog. The download runs in the
  background; when it is done a bar says "Update downloaded" with **Restart**.
  "Not now" waits until a newer build than the one declined.
- Forced release: when the admin sets a **minimum build** above the installed
  one (portal → Platform settings → Mobile app), Play's **immediate**
  (full-screen) update opens; if Play cannot show it, the app's own
  "Update the app" page with the store link is shown.
- Only works for apps installed from Google Play (internal testing included),
  and only when Play has a newer `versionCode` on that person's track.

Native code: `android/src/main/java/expo/modules/fmtappupdate/FmtAppUpdateModule.kt`
(library `com.google.android.play:app-update`). Picked up by Expo autolinking
from `mobile/modules/` on `expo prebuild`.
