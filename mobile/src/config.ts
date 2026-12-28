// Where the app talks to. Change these in app.json ("extra") or with the
// EXPO_PUBLIC_API_BASE / EXPO_PUBLIC_STOREFRONT_HOST environment variables
// at build time, e.g. for the live domain.
import Constants from 'expo-constants';

const extra = (Constants.expoConfig?.extra || {}) as Record<string, string>;

const LIVE_API_BASE = (process.env.EXPO_PUBLIC_API_BASE || extra.apiBase || 'https://api.fyndmytrip.com/api').replace(/\/$/, '');
export let API_BASE = LIVE_API_BASE;
// Tells the API which website's brand, prices and partner this app belongs
// to (backend ResolveTenant reads X-Storefront-Host). A white-label partner's
// own app sets its domain here.
const LIVE_HOST = process.env.EXPO_PUBLIC_STOREFRONT_HOST || extra.storefrontHost || 'fyndmytrip.com';
export let STOREFRONT_HOST = LIVE_HOST;
const LIVE_WEBSITE = (process.env.EXPO_PUBLIC_WEBSITE_URL || extra.websiteUrl || 'https://fyndmytrip.com').replace(/\/$/, '');
export let WEBSITE_URL = LIVE_WEBSITE;

// A partner's own branded app: show their logo/name, never FyndMyTrip's.
export const WHITE_LABEL = !!(extra as any).whiteLabel;
// The app's own name from the build (the partner's brand in their app), shown
// until /whitelabel/current answers, and when the phone is offline.
export const APP_NAME = String(Constants.expoConfig?.name || (WHITE_LABEL ? '' : 'FyndMyTrip')) || 'FyndMyTrip';

// FyndMyTrip's own store app published over the older vendor-built app in
// the same store listing (mobile/store/existing-listing.json). The sign-in
// page then tells people from the old app how to get in.
export const REPLACES_OLD_APP = !WHITE_LABEL && !!(extra as any).replacesOldApp;

// Test mode (Dec 25 2026): the same app talks to the demo site, with its
// test flights, hotels and other fares, so the team can check every screen
// without touching live bookings. Turned on from Account (tap the version
// line 7 times); a banner shows on every screen while it is on. A partner's
// own app has it only when its build names a test server (extra.testApiBase).
const TEST = {
  api: String((extra as any).testApiBase || (WHITE_LABEL ? '' : 'https://api-demo.fyndmytrip.com/api')).replace(/\/$/, ''),
  host: String((extra as any).testStorefrontHost || 'demo.fyndmytrip.com'),
  web: String((extra as any).testWebsiteUrl || 'https://demo.fyndmytrip.com').replace(/\/$/, ''),
};
export const TEST_AVAILABLE = !!TEST.api && TEST.api !== LIVE_API_BASE;
export let TEST_MODE = false;
export function applyTestMode(on: boolean) {
  TEST_MODE = on && TEST_AVAILABLE;
  API_BASE = TEST_MODE ? TEST.api : LIVE_API_BASE;
  STOREFRONT_HOST = TEST_MODE ? TEST.host : LIVE_HOST;
  WEBSITE_URL = TEST_MODE ? TEST.web : LIVE_WEBSITE;
}
