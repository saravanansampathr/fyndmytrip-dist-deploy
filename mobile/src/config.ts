// Where the app talks to. Change these in app.json ("extra") or with the
// EXPO_PUBLIC_API_BASE / EXPO_PUBLIC_STOREFRONT_HOST environment variables
// at build time, e.g. for the live domain.
import Constants from 'expo-constants';

const extra = (Constants.expoConfig?.extra || {}) as Record<string, string>;

export const API_BASE = (process.env.EXPO_PUBLIC_API_BASE || extra.apiBase || 'https://api-demo.fyndmytrip.in/api').replace(/\/$/, '');
// Tells the API which website's brand, prices and partner this app belongs
// to (backend ResolveTenant reads X-Storefront-Host). A white-label partner's
// own app sets its domain here.
export const STOREFRONT_HOST = process.env.EXPO_PUBLIC_STOREFRONT_HOST || extra.storefrontHost || 'demo.fyndmytrip.in';
export const WEBSITE_URL = (process.env.EXPO_PUBLIC_WEBSITE_URL || extra.websiteUrl || 'https://demo.fyndmytrip.in').replace(/\/$/, '');

// A partner's own branded app: show their logo/name, never FyndMyTrip's.
export const WHITE_LABEL = !!(extra as any).whiteLabel;
// The app's own name from the build (the partner's brand in their app), shown
// until /whitelabel/current answers, and when the phone is offline.
export const APP_NAME = String(Constants.expoConfig?.name || (WHITE_LABEL ? '' : 'FyndMyTrip')) || 'FyndMyTrip';

// FyndMyTrip's own store app published over the older vendor-built app in
// the same store listing (mobile/store/existing-listing.json). The sign-in
// page then tells people from the old app how to get in.
export const REPLACES_OLD_APP = !WHITE_LABEL && !!(extra as any).replacesOldApp;
