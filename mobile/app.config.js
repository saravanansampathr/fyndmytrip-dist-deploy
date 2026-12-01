// One codebase, many branded apps. app.json is the FyndMyTrip app. A
// white-label partner's own app is the same code built with the partner's
// branding, in one of two ways:
//
// 1. From the partner's "Mobile app" settings in the portal (normal way):
//      node scripts/partner-brand.js acme      # writes partners/acme/brand.json + icon/splash
//    (brand.json then wins over the APP_* variables below; the API address
//    and the build number still come from the environment)
//      APP_PARTNER=acme npx expo prebuild ...  # or the GitHub "Mobile store release" workflow
//
// 2. By hand with environment variables (each one overrides brand.json):
//      APP_NAME="Acme Travel" APP_ID=com.acmetravel.app \
//      EXPO_PUBLIC_STOREFRONT_HOST=acmetravel.com EXPO_PUBLIC_WEBSITE_URL=https://acmetravel.com \
//      APP_PRIMARY_COLOR="#0055aa" APP_ICON=./branding/acme/icon.png  npx expo prebuild ...
//
// The partner's name, logo, prices and services then come from their account
// through EXPO_PUBLIC_STOREFRONT_HOST (GET /whitelabel/current), the same
// way their website works.
const fs = require('fs');
const path = require('path');

const SLUG_RE = /^[a-z0-9][a-z0-9-]{1,63}$/;

/** partners/<slug>/brand.json written by scripts/partner-brand.js, or {}. */
function loadPartner(slug) {
  if (!slug) return {};
  if (!SLUG_RE.test(slug)) throw new Error(`APP_PARTNER "${slug}" is not a valid partner slug`);
  const file = path.join(__dirname, 'partners', slug, 'brand.json');
  if (!fs.existsSync(file)) throw new Error(`No branding for partner "${slug}". Run: node scripts/partner-brand.js ${slug}`);
  return JSON.parse(fs.readFileSync(file, 'utf8'));
}

module.exports = ({ config }) => {
  const e = process.env;
  const p = loadPartner(e.APP_PARTNER);
  // A partner build takes its identity from brand.json (the portal); the
  // environment variables only fill gaps. Without a partner they apply as before.
  const pick = (envKey, brandKey, fallback) => (e.APP_PARTNER ? p[brandKey] || e[envKey] : e[envKey] || p[brandKey]) || fallback;

  const host = pick('EXPO_PUBLIC_STOREFRONT_HOST', 'storefront_host', config.extra.storefrontHost);
  const id = pick('APP_ID', 'app_id', config.ios && config.ios.bundleIdentifier);
  // A partner's app: built for a partner, or with its own app ID. (FyndMyTrip's
  // own store app on the live domain keeps in.fyndmytrip.app and is not one.)
  const wl = !!e.APP_PARTNER || id !== config.ios.bundleIdentifier;
  if (e.APP_PARTNER && id && id.startsWith('in.fyndmytrip')) throw new Error('A partner app needs its own app ID (not in.fyndmytrip.*)');
  const icon = pick('APP_ICON', 'icon', config.icon);
  const primary = pick('APP_PRIMARY_COLOR', 'primary_color', config.extra.primaryColor);
  const splashBg = pick('APP_SPLASH_COLOR', 'splash_color', config.splash.backgroundColor);
  // Store builds: APP_VERSION is the version people see (1.0.0), APP_BUILD_NUMBER
  // must go up on every upload (the release workflow uses its run number).
  const build = e.APP_BUILD_NUMBER ? parseInt(e.APP_BUILD_NUMBER, 10) : null;
  const name = pick('APP_NAME', 'app_name', config.name);
  return {
    ...config,
    version: pick('APP_VERSION', 'version', config.version),
    name,
    slug: pick('APP_SLUG', 'slug', config.slug),
    scheme: pick('APP_SCHEME', 'scheme', config.scheme),
    icon,
    splash: { ...config.splash, image: pick('APP_SPLASH', 'splash', wl ? icon : config.splash.image), backgroundColor: splashBg },
    ios: { ...config.ios, bundleIdentifier: id, ...(build ? { buildNumber: String(build) } : {}) },
    android: {
      ...config.android,
      package: id,
      ...(build ? { versionCode: build } : {}),
      adaptiveIcon: {
        ...config.android.adaptiveIcon,
        foregroundImage: e.APP_ADAPTIVE_ICON || (wl ? icon : config.android.adaptiveIcon.foregroundImage),
        backgroundColor: wl ? splashBg : config.android.adaptiveIcon.backgroundColor,
      },
    },
    web: { ...config.web, ...(wl ? { favicon: icon, name } : {}) },
    extra: {
      ...config.extra,
      apiBase: e.EXPO_PUBLIC_API_BASE || p.api_base || config.extra.apiBase,
      storefrontHost: host,
      websiteUrl: pick('EXPO_PUBLIC_WEBSITE_URL', 'website_url', config.extra.websiteUrl),
      primaryColor: primary,
      secondaryColor: pick('APP_SECONDARY_COLOR', 'secondary_color', config.extra.secondaryColor),
      appName: name,
      partner: e.APP_PARTNER || null,
      whiteLabel: wl || config.extra.whiteLabel || false,
    },
  };
};
