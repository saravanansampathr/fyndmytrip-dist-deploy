// Opening addresses that came from the server or a supplier (check-in links,
// store links, payment pages). Only https pages open; anything else
// (javascript:, intent:, another app's scheme) is ignored, so a wrong or
// tampered value can never start another app or run code.
import { Linking } from 'react-native';
import * as WebBrowser from 'expo-web-browser';

export const isHttps = (u: unknown): u is string => typeof u === 'string' && /^https:\/\/[^\s/]+/i.test(u);

/** A web page in the in-app browser, https only. */
export function openWeb(url: unknown) {
  if (!isHttps(url)) return Promise.resolve(null);
  return WebBrowser.openBrowserAsync(url, { dismissButtonStyle: 'done' });
}

/** A payment page: our own API's hosted page or Stripe Checkout only. */
export const isPaymentPage = (u: unknown): u is string =>
  typeof u === 'string' && /^https:\/\/(checkout\.stripe\.com|([a-z0-9-]+\.)*fyndmytrip\.com)\//i.test(u);

/** Play Store / App Store pages only. */
export function openStore(url: unknown) {
  const ok = typeof url === 'string' && (/^https:\/\/(play\.google\.com|apps\.apple\.com|itunes\.apple\.com)\//i.test(url) || /^(market|itms-apps):\/\//i.test(url));
  return ok ? Linking.openURL(url as string).catch(() => null) : Promise.resolve(null);
}
