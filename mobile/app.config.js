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

/** store/existing-listing.json: the old app's IDs and last build numbers (see STORE_TAKEOVER.md). */
function loadListing() {
  const file = path.join(__dirname, 'store', 'existing-listing.json');
  const l = fs.existsSync(file) ? JSON.parse(fs.readFileSync(file, 'utf8')) : {};
  return { android: l.android || {}, ios: l.ios || {} };
}

/** "4.10.2" > "4.9" ? Compares dot-separated numbers. */
function versionGreater(a, b) {
  const x = String(a).split('.').map((n) => parseInt(n, 10) || 0);
  const y = String(b).split('.').map((n) => parseInt(n, 10) || 0);
  for (let i = 0; i < Math.max(x.length, y.length); i++) {
    if ((x[i] || 0) !== (y[i] || 0)) return (x[i] || 0) > (y[i] || 0);
  }
  return false;
}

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
  // FyndMyTrip's own app goes out under the IDs of the old store listings
  // when they are known (store/existing-listing.json), else app.json's.
  // Android and iOS IDs may differ there; a partner always has one ID.
  const L = loadListing();
  const ownAndroid = L.android.package || config.android.package;
  const ownIos = L.ios.bundleId || config.ios.bundleIdentifier;
  const own = [config.ios.bundleIdentifier, config.android.package, L.android.package, L.ios.bundleId].filter(Boolean);
  const id = pick('APP_ID', 'app_id', null);
  // A partner's app: built for a partner, or with an app ID that isn't ours.
  const wl = !!e.APP_PARTNER || (!!id && !own.includes(id));
  if (e.APP_PARTNER && !id) throw new Error('A partner app needs its own app ID (Mobile app page in the portal)');
  if (e.APP_PARTNER && id && (id.startsWith('in.fyndmytrip') || own.includes(id))) throw new Error("A partner app needs its own app ID (not FyndMyTrip's)");
  const androidId = wl ? id : ownAndroid;
  const iosId = wl ? id : ownIos;
  const icon = pick('APP_ICON', 'icon', config.icon);
  const primary = pick('APP_PRIMARY_COLOR', 'primary_color', config.extra.primaryColor);
  const splashBg = pick('APP_SPLASH_COLOR', 'splash_color', config.splash.backgroundColor);
  // Store builds: APP_VERSION is the version people see (1.0.0), APP_BUILD_NUMBER
  // must go up on every upload (the release workflow uses its run number).
  const build = e.APP_BUILD_NUMBER ? parseInt(e.APP_BUILD_NUMBER, 10) : null;
  // Our app replaces the old one in the same listings, so the stores only
  // take it with a higher build number than the old app's last upload (and,
  // on iOS, a higher version). The workflow's run number starts at 1, so it
  // is added on top of the old app's last build number.
  const takeover = !wl;
  const androidBuild = build && takeover ? build + (parseInt(L.android.lastVersionCode, 10) || 0) : build;
  const iosBuild = build && takeover ? build + (parseInt(L.ios.lastBuildNumber, 10) || 0) : build;
  const version = pick('APP_VERSION', 'version', config.version);
  // A store build over the old listing without knowing its last build
  // number would be refused by the store (or, worse, look like a downgrade).
  if (build && takeover && e.APP_PLATFORM !== 'ios' && L.android.package && !(parseInt(L.android.lastVersionCode, 10) > 0)) {
    throw new Error(`Set android.lastVersionCode in store/existing-listing.json (highest versionCode of ${L.android.package} in Play Console → App bundle explorer) before a store build.`);
  }
  if (build && takeover && e.APP_PLATFORM === 'ios' && L.ios.appleId && !L.ios.bundleId) {
    throw new Error(`Set ios.bundleId in store/existing-listing.json (App Store Connect → app ${L.ios.appleId} → App Information) before an iOS store build, or it would not update the old App Store app.`);
  }
  if (build && takeover && L.ios.bundleId && !L.ios.lastVersion) {
    throw new Error(`Set ios.lastVersion and ios.lastBuildNumber in store/existing-listing.json (App Store Connect) before a store build.`);
  }
  if (build && takeover && L.ios.lastVersion && !versionGreater(version, L.ios.lastVersion)) {
    throw new Error(`Version ${version} must be higher than the old app's ${L.ios.lastVersion} in the App Store (store/existing-listing.json). Enter e.g. a higher major version in the workflow.`);
  }
  const name = pick('APP_NAME', 'app_name', config.name);
  return {
    ...config,
    version,
    name,
    slug: pick('APP_SLUG', 'slug', config.slug),
    scheme: pick('APP_SCHEME', 'scheme', config.scheme),
    icon,
    splash: { ...config.splash, image: pick('APP_SPLASH', 'splash', wl ? icon : config.splash.image), backgroundColor: splashBg },
    ios: { ...config.ios, bundleIdentifier: iosId, ...(iosBuild ? { buildNumber: String(iosBuild) } : {}) },
    android: {
      ...config.android,
      package: androidId,
      ...(androidBuild ? { versionCode: androidBuild } : {}),
      adaptiveIcon: {
        ...config.android.adaptiveIcon,
        foregroundImage: e.APP_ADAPTIVE_ICON || (wl ? icon : config.android.adaptiveIcon.foregroundImage),
        backgroundColor: wl ? splashBg : config.android.adaptiveIcon.backgroundColor,
      },
    },
    web: { ...config.web, ...(wl ? { favicon: icon, name } : {}) },
    // A web preview served from a folder (e.g. demo.fyndmytrip.com/app-preview) for checking on a phone browser.
    ...(e.APP_WEB_BASE ? { experiments: { ...(config.experiments || {}), baseUrl: e.APP_WEB_BASE } } : {}),
    extra: {
      ...config.extra,
      apiBase: checkedApiBase(e.EXPO_PUBLIC_API_BASE || p.api_base || config.extra.apiBase),
      storefrontHost: host,
      websiteUrl: pick('EXPO_PUBLIC_WEBSITE_URL', 'website_url', config.extra.websiteUrl),
      primaryColor: primary,
      secondaryColor: pick('APP_SECONDARY_COLOR', 'secondary_color', config.extra.secondaryColor),
      appName: name,
      partner: e.APP_PARTNER || null,
      whiteLabel: wl || config.extra.whiteLabel || false,
      // The sign-in page's note for people coming from the old app.
      replacesOldApp: !wl && !!(L.android.package || L.ios.bundleId),
      // The App Store page the "Update now" button opens when the admin has
      // not set an App Store link (Admin settings → Platform → app links).
      iosAppStoreId: wl ? null : L.ios.appleId || null,
    },
  };
};

// The app talks only to FyndMyTrip's own API over https. A partner's saved
// branding (or a typo in the build settings) can never build an app that sends
// logins to another server or over plain http. Extra hosts for a test server:
// APP_EXTRA_API_HOSTS=host1,host2.
function checkedApiBase(url) {
  // The app tests (.github/workflows/app-tests.yml) run the browser build
  // against a throwaway API on this machine. Never for a store build.
  if (process.env.APP_LOCAL_TEST_API === '1' && !process.env.APP_BUILD_NUMBER && /^http:\/\/(127\.0\.0\.1|localhost)(:\d+)?\//.test(String(url || ''))) {
    return url;
  }
  const allowed = ['api.fyndmytrip.com', 'api-demo.fyndmytrip.com', ...String(process.env.APP_EXTRA_API_HOSTS || '').split(',').map((h) => h.trim()).filter(Boolean)];
  const m = /^https:\/\/([^/:]+)(\/|$)/i.exec(String(url || ''));
  if (!m || !allowed.includes(m[1].toLowerCase())) {
    throw new Error(`App API address not allowed: ${url}. Use https://api.fyndmytrip.com/api (or add the host to APP_EXTRA_API_HOSTS for a test server).`);
  }
  return url;
}
