// Passport upload in the app (web build): an international flight offers the
// upload, the specimen passport is read and confirmed, the traveller fields fill
// in and the hold carries passport_scan_id. Serve dist-web, start the API, then:
//   APP_URL=http://127.0.0.1:8040 node e2e/passport_e2e.js
const { chromium, devices } = require('playwright');
const path = require('path');
const fs = require('fs');

const APP = process.env.APP_URL || 'http://127.0.0.1:8040';
const OUT = process.env.RESULTS_DIR || path.join(__dirname, 'results');
const SPEC = path.join(__dirname, '..', '..', 'e2e', 'passport', 'specimens');
const EXP = JSON.parse(fs.readFileSync(path.join(SPEC, 'expected.json'), 'utf8'))['india-clean.png'];
const tid = (id) => `[data-testid="${id}"]`;
fs.mkdirSync(OUT, { recursive: true });

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ ...devices['Pixel 7'], locale: 'en-IN', timezoneId: 'Asia/Kolkata' });
  // The test API runs without the real server's CORS headers for /ocr/ (see public/ocr/.htaccess).
  await ctx.route(/\/(api|ocr)\//, async (r) => {
    const headers = { ...r.request().headers() }; delete headers.origin; delete headers.referer;
    const resp = await r.fetch({ headers });
    await r.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } });
  });
  const page = await ctx.newPage();
  const errors = []; page.on('pageerror', (e) => errors.push(e.message));
  const holds = [];
  page.on('request', (r) => { if (r.method() === 'POST' && /\/flights\/guest-bookings$|\/flights\/bookings$/.test(r.url())) holds.push(JSON.parse(r.postData() || '{}')); });
  const fails = [];
  const check = (n, ok, d = '') => { console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : '  -> ' + d)); if (!ok) fails.push(n); };

  await page.goto(APP + '/');
  await page.locator(tid('svc-flight')).first().click();
  await page.locator(tid('search-btn')).waitFor();
  await page.locator(tid('f-destination')).first().click();
  await page.locator(tid('f-destination-search')).fill('DXB');
  await page.locator(tid('f-destination-opt-DXB')).first().click();
  await page.locator(tid('search-btn')).first().click();
  await page.locator(tid('result-card')).first().waitFor({ timeout: 30000 });
  await page.locator(tid('result-card')).first().click();
  await page.locator(tid('continue-btn')).first().click();
  await page.locator(tid('p0-passport')).waitFor({ timeout: 15000 });
  check('app: international flight offers the passport upload', true);
  await page.locator(`${tid('p0-passport')} [data-fpp-file]`).setInputFiles(path.join(SPEC, 'india-clean.png'));
  await page.locator('[data-fpp-confirm]').waitFor({ timeout: 90000 });
  await page.screenshot({ path: path.join(OUT, 'passport-review.png'), fullPage: true });
  await page.locator('[data-fpp-confirm]').click();
  await page.locator('[data-fpp-done]').waitFor();
  const v = async (id) => page.locator(tid(id)).first().inputValue().catch(async () => (await page.locator(tid(id)).first().innerText()).trim());
  const got = { first: await v('p0-first_name'), last: await v('p0-last_name'), doc: await v('p0-document_number') };
  check('app: passport fills the traveller', got.first === EXP.first_name && got.last === EXP.last_name && got.doc === EXP.passport_number, JSON.stringify(got));
  await page.locator(tid('c-email')).fill('pp.guest@example.com');
  await page.locator(tid('c-phone')).fill('+919800000009');
  await page.screenshot({ path: path.join(OUT, 'passport-filled.png'), fullPage: true });
  await page.locator(tid('to-payment')).click();
  await page.waitForTimeout(3000);
  const p0 = holds.at(-1)?.passengers?.[0] || {};
  check('app: hold carries passport_scan_id and passport details', /^[0-9a-f-]{36}$/.test(p0.passport_scan_id || '') && p0.nationality === 'IN' && p0.dob === EXP.dob && p0.passport_expiry_date === EXP.passport_expiry_date, JSON.stringify(p0));
  check('app: no sideways scroll', await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1));
  check('app: no JavaScript errors', errors.length === 0, errors.join(' | '));
  await browser.close();
  process.exit(fails.length ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
