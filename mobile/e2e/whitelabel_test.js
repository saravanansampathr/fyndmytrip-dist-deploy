// White-label build checks (no phone or network needed):
//   node e2e/whitelabel_test.js
// 1. app.config.js: the FyndMyTrip app, a partner build from brand.json, env overrides, bad input.
// 2. scripts/partner-brand.js against a local fake API: files written, rules enforced,
//    and the reviewer password never lands on disk.
const assert = require('assert');
const fs = require('fs');
const http = require('http');
const os = require('os');
const path = require('path');
const zlib = require('zlib');

const ROOT = path.join(__dirname, '..');
const base = JSON.parse(fs.readFileSync(path.join(ROOT, 'app.json'), 'utf8')).expo;
let passed = 0;
const ok = (name) => { passed++; console.log('  ok  ' + name); };

function config(env) {
  const saved = { ...process.env };
  for (const k of Object.keys(process.env)) if (/^(APP_|EXPO_PUBLIC_)/.test(k)) delete process.env[k];
  Object.assign(process.env, env);
  delete require.cache[require.resolve('../app.config.js')];
  try { return require('../app.config.js')({ config: JSON.parse(JSON.stringify(base)) }); } finally { process.env = saved; }
}

function png(w, h, alpha) {
  const crcTable = Array.from({ length: 256 }, (_, n) => { let c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; return c >>> 0; });
  const crc = (b) => { let c = 0xffffffff; for (const x of b) c = crcTable[(c ^ x) & 255] ^ (c >>> 8); return (c ^ 0xffffffff) >>> 0; };
  const chunk = (type, data) => { const t = Buffer.from(type, 'latin1'); const len = Buffer.alloc(4); len.writeUInt32BE(data.length); const c = Buffer.alloc(4); c.writeUInt32BE(crc(Buffer.concat([t, data]))); return Buffer.concat([len, t, data, c]); };
  const ihdr = Buffer.alloc(13); ihdr.writeUInt32BE(w, 0); ihdr.writeUInt32BE(h, 4); ihdr[8] = 8; ihdr[9] = alpha ? 6 : 2;
  const row = Buffer.concat([Buffer.from([0]), Buffer.alloc(w * (alpha ? 4 : 3), 0x40)]);
  return Buffer.concat([Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a]), chunk('IHDR', ihdr), chunk('IDAT', zlib.deflateSync(Buffer.concat(Array(h).fill(row)))), chunk('IEND', Buffer.alloc(0))]);
}

async function main() {
  console.log('app.config.js');
  let c = config({});
  // FyndMyTrip's own app goes out under the existing store listings' IDs (store/existing-listing.json).
  const listing = JSON.parse(fs.readFileSync(path.join(ROOT, 'store', 'existing-listing.json'), 'utf8'));
  assert.strictEqual(c.name, 'FyndMyTrip'); assert.strictEqual(c.ios.bundleIdentifier, listing.ios.bundleId || 'in.fyndmytrip.app');
  assert.strictEqual(c.android.package, listing.android.package || 'in.fyndmytrip.app'); assert.strictEqual(c.extra.whiteLabel, false);
  ok('FyndMyTrip app by default, under the existing store listing IDs');
  // A store build lands above the old app's last build numbers and needs a higher iOS version.
  c = config({ APP_BUILD_NUMBER: '3', APP_VERSION: '9.0.0' });
  assert.strictEqual(c.android.versionCode, 3 + (listing.android.lastVersionCode || 0));
  assert.strictEqual(c.ios.buildNumber, String(3 + (listing.ios.lastBuildNumber || 0)));
  if (listing.ios.lastVersion) assert.throws(() => config({ APP_BUILD_NUMBER: '3', APP_VERSION: listing.ios.lastVersion }), /must be higher/);
  c = config({ APP_PARTNER: 'demo-acme', APP_BUILD_NUMBER: '3' });
  assert.strictEqual(c.android.versionCode, 3, 'partner builds are not offset');
  assert.strictEqual(c.extra.iosAppStoreId, null, "a partner app never links to FyndMyTrip's App Store page");
  assert.strictEqual(config({}).extra.iosAppStoreId, listing.ios.appleId || null, 'update page falls back to the old listing on iOS');
  c = config({ APP_ID: listing.android.package || 'in.fyndmytrip.app' });
  assert.strictEqual(c.extra.whiteLabel, false, "our own app ID is never a white-label build");
  ok('store builds go above the old app; partner builds unaffected');
  c = config({ EXPO_PUBLIC_STOREFRONT_HOST: 'fyndmytrip.com', EXPO_PUBLIC_WEBSITE_URL: 'https://fyndmytrip.com' });
  assert.strictEqual(c.extra.whiteLabel, false, 'our own app on the live domain is not a white-label app');
  assert.strictEqual(c.extra.storefrontHost, 'fyndmytrip.com');
  ok('FyndMyTrip app on the live domain keeps its logo');
  assert.throws(() => config({ EXPO_PUBLIC_API_BASE: 'http://api.fyndmytrip.com/api' }), /not allowed/, 'plain http API refused');
  assert.throws(() => config({ EXPO_PUBLIC_API_BASE: 'https://api.evil.example/api' }), /not allowed/, 'another server refused');
  ok('the app is only built against our own https API');
  c = config({ APP_PARTNER: 'demo-acme', APP_NAME: 'Wrong Name', APP_BUILD_NUMBER: '42', EXPO_PUBLIC_API_BASE: 'https://api.example.com/api', APP_EXTRA_API_HOSTS: 'api.example.com' });
  assert.strictEqual(c.name, 'Acme Travel', 'brand.json wins over APP_NAME');
  assert.strictEqual(c.ios.bundleIdentifier, 'com.acmetravel.demo'); assert.strictEqual(c.android.package, 'com.acmetravel.demo');
  assert.strictEqual(c.icon, './partners/demo-acme/icon.png'); assert.strictEqual(c.android.adaptiveIcon.foregroundImage, './partners/demo-acme/icon.png');
  assert.strictEqual(c.android.adaptiveIcon.backgroundColor, '#0055aa'); assert.strictEqual(c.splash.backgroundColor, '#0055aa');
  assert.strictEqual(c.extra.primaryColor, '#0055aa'); assert.strictEqual(c.extra.secondaryColor, '#102a43');
  assert.strictEqual(c.extra.storefrontHost, 'acmetravel.fyndmytrip.com'); assert.strictEqual(c.extra.whiteLabel, true);
  assert.strictEqual(c.extra.apiBase, 'https://api.example.com/api', 'API address still comes from the build');
  assert.strictEqual(c.ios.buildNumber, '42'); assert.strictEqual(c.android.versionCode, 42);
  assert.strictEqual(c.scheme, 'acmetravel');
  assert.ok(fs.existsSync(path.join(ROOT, c.icon)), 'icon file exists');
  ok('partner build takes name, ID, icon, colours and domain from brand.json');
  c = config({ APP_NAME: 'Zed Tours', APP_ID: 'com.zedtours.app', APP_PRIMARY_COLOR: '#123456', EXPO_PUBLIC_STOREFRONT_HOST: 'zedtours.in' });
  assert.strictEqual(c.name, 'Zed Tours'); assert.strictEqual(c.android.package, 'com.zedtours.app'); assert.strictEqual(c.extra.whiteLabel, true);
  ok('environment-only partner build still works');
  assert.throws(() => config({ APP_PARTNER: '../../etc' }), /not a valid partner slug/);
  assert.throws(() => config({ APP_PARTNER: 'no-such-partner' }), /No branding for partner/);
  ok('bad or unknown partner slug stops the build');

  console.log('scripts/partner-brand.js');
  const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'wl-'));
  fs.mkdirSync(path.join(tmp, 'scripts'));
  fs.copyFileSync(path.join(ROOT, 'scripts', 'partner-brand.js'), path.join(tmp, 'scripts', 'partner-brand.js'));
  fs.copyFileSync(path.join(ROOT, 'eas.json'), path.join(tmp, 'eas.json'));
  const TOKEN = 'k'.repeat(40);
  let cfg;
  const icons = { good: png(1024, 1024, false), alpha: png(1024, 1024, true), small: png(512, 512, false) };
  let iconKind = 'good';
  const server = http.createServer((req, res) => {
    if (req.url.startsWith('/api/media/')) { res.writeHead(200, { 'Content-Type': 'image/png' }); return res.end(icons[iconKind]); }
    if (req.url === '/api/mobile-build/zed-tours') {
      if (req.headers['x-build-token'] !== TOKEN) { res.writeHead(401); return res.end('{}'); }
      res.writeHead(200, { 'Content-Type': 'application/json' }); return res.end(JSON.stringify({ data: cfg }));
    }
    res.writeHead(404); res.end('{}');
  });
  await new Promise((r) => server.listen(0, '127.0.0.1', r));
  const api = `http://127.0.0.1:${server.address().port}/api`;
  const good = () => ({
    slug: 'zed-tours', app_name: 'Zed Tours', short_name: 'Zed', app_id: 'com.zedtours.app', scheme: 'zedtours', version: '1.2.0', build_number: 0,
    primary_color: '#0F766E', secondary_color: '#134E4A', splash_color: '#ffffff', icon_url: api + '/media/1/icon.png', splash_url: null,
    storefront_host: 'zedtours.in', website_url: 'https://zedtours.in', api_base: 'https://api.example.com/api',
    apple: { team_id: 'AB12CD34EF', asc_app_id: '1234567890' }, play: { publisher: 'partner', developer_id: '1234567890123' },
    listing: { short_description: 'Treks and tours', full_description: 'Zed Tours runs small-group treks.', privacy_policy_url: 'https://zedtours.in/privacy-policy' },
    review: { email: 'review@zedtours.in', password: 'S3cret-Review!', notes: null },
  });
  const run = (args, env = {}) => new Promise((resolve) => {
    const p = require('child_process').spawn(process.execPath, [path.join(tmp, 'scripts', 'partner-brand.js'), ...args], { env: { PATH: process.env.PATH, MOBILE_BUILD_API: api, MOBILE_BUILD_TOKEN: TOKEN, ...env } });
    let out = ''; p.stdout.on('data', (d) => (out += d)); p.stderr.on('data', (d) => (out += d));
    p.on('close', (code) => resolve({ code, out }));
  });

  cfg = good();
  const ghEnv = path.join(tmp, 'gh.env'); fs.writeFileSync(ghEnv, '');
  let r = await run(['zed-tours'], { GITHUB_ENV: ghEnv });
  assert.strictEqual(r.code, 0, r.out);
  const dir = path.join(tmp, 'partners', 'zed-tours');
  const brand = JSON.parse(fs.readFileSync(path.join(dir, 'brand.json'), 'utf8'));
  assert.strictEqual(brand.app_id, 'com.zedtours.app'); assert.strictEqual(brand.primary_color, '#0f766e'); assert.strictEqual(brand.version, '1.2.0');
  assert.strictEqual(brand.splash, './partners/zed-tours/icon.png', 'no splash uploaded: the icon is used');
  assert.ok(fs.readFileSync(path.join(dir, 'icon.png')).equals(icons.good));
  const eas = JSON.parse(fs.readFileSync(path.join(tmp, 'eas.json'), 'utf8'));
  assert.deepStrictEqual(eas.build['partner-zed-tours'].env, { APP_PARTNER: 'zed-tours' });
  assert.strictEqual(eas.submit['partner-zed-tours'].ios.appleTeamId, 'AB12CD34EF');
  assert.ok(eas.build.production, 'existing profiles kept');
  assert.match(fs.readFileSync(ghEnv, 'utf8'), /APP_PARTNER=zed-tours\nAPP_PARTNER_ID=com.zedtours.app/);
  const store = fs.readFileSync(path.join(dir, 'STORE.md'), 'utf8');
  assert.match(store, /review@zedtours.in/); assert.match(store, /4\.2\.6/);
  for (const f of fs.readdirSync(dir).concat('../../eas.json')) {
    if (!f.endsWith('.png')) assert.ok(!fs.readFileSync(path.join(dir, f), 'utf8').includes('S3cret-Review!'), 'password leaked into ' + f);
  }
  ok('writes brand.json, icon, STORE.md, EAS profiles and GitHub env; no password on disk');

  r = await run(['zed-tours'], { MOBILE_BUILD_TOKEN: 'wrong' });
  assert.notStrictEqual(r.code, 0); assert.match(r.out, /answered 401/);
  ok('wrong build token is refused');
  iconKind = 'alpha'; r = await run(['zed-tours']); assert.notStrictEqual(r.code, 0); assert.match(r.out, /transparency/);
  iconKind = 'small'; r = await run(['zed-tours']); assert.notStrictEqual(r.code, 0); assert.match(r.out, /512x512/);
  iconKind = 'good';
  ok('icons with transparency or the wrong size are refused');
  for (const [k, v, msg] of [['app_id', 'in.fyndmytrip.zed', /app ID/], ['app_id', 'Com.Zed', /app ID/], ['app_name', 'Zed by FyndMyTrip', /own brand/], ['primary_color', 'teal', /primary_color/], ['storefront_host', null, /domain/], ['icon_url', null, /icon/]]) {
    cfg = { ...good(), [k]: v };
    r = await run(['zed-tours']);
    assert.notStrictEqual(r.code, 0, k + '=' + v); assert.match(r.out, msg);
  }
  cfg = good();
  ok('store rule breakers are refused (reserved ID, brand name, colours, no domain, no icon)');
  r = await run(['../evil']); assert.notStrictEqual(r.code, 0); assert.match(r.out, /usage/);
  const file = path.join(tmp, 'cfg.json'); fs.writeFileSync(file, JSON.stringify({ data: good() }));
  r = await run(['zed-tours', '--from-file', file], { MOBILE_BUILD_TOKEN: '' }); assert.strictEqual(r.code, 0, r.out);
  ok('--from-file works (portal download) and slugs are checked');

  server.close();
  fs.rmSync(tmp, { recursive: true, force: true });
  console.log(`\n${passed} white-label checks passed`);
}

main().catch((e) => { console.error(e); process.exit(1); });
