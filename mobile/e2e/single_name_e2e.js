// Passports with only one name in the app (web build), Dec 31 2026:
//  - a domestic flight: "Passport has only one name", type the one name; the first and
//    last name fill with that airline's rule (Admin → Airline name rules) and lock;
//    the hold carries name_case and passport_name.
//  - a flight to Dubai: the UAE single-name warning shows.
// Serve dist-web, start the API (fresh DB), then:
//   APP_URL=http://127.0.0.1:8040 API_URL=http://127.0.0.1:8010/api node e2e/single_name_e2e.js
const { chromium, devices } = require('playwright');
const path = require('path');
const fs = require('fs');

const APP = process.env.APP_URL || 'http://127.0.0.1:8040';
// API_URL may be the server (CI) or the server + /api.
const API = (process.env.API_URL || 'http://127.0.0.1:8010').replace(/\/api\/?$/, '') + '/api';
const OUT = process.env.RESULTS_DIR || path.join(__dirname, 'results');
const tid = (id) => `[data-testid="${id}"]`;
fs.mkdirSync(OUT, { recursive: true });
const airlineOf = (segs) => { const s = (segs || [])[0] || {}; const m = /^\s*([A-Z0-9]{2})\s*-?\s*\d/i.exec(String(s.flight_number || '')); return String(s.airline_code || '').toUpperCase() || (m ? m[1].toUpperCase() : null); };
const expected = (rule, kase, name) => { const how = rule[kase]; return how === 'repeat' ? [name, name] : how === 'lnu_last' ? [name, rule.last_filler] : how === 'title_first' ? ['MR', name] : [rule.first_filler, name]; };

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ ...devices['Pixel 7'], locale: 'en-IN', timezoneId: 'Asia/Kolkata' });
  await ctx.route(/\/api\//, async (r) => {
    const headers = { ...r.request().headers() }; delete headers.origin; delete headers.referer;
    const resp = await r.fetch({ headers });
    await r.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } });
  });
  const page = await ctx.newPage();
  const errors = []; page.on('pageerror', (e) => errors.push(e.message));
  const holds = [], searches = [];
  page.on('request', (r) => { if (r.method() === 'POST' && /\/flights\/guest-bookings$|\/flights\/bookings$/.test(r.url())) holds.push(JSON.parse(r.postData() || '{}')); });
  page.on('response', async (r) => { if (/\/flights\/search$/.test(r.url())) { try { searches.push(await r.json()); } catch { /* not json */ } } });
  const fails = [];
  const check = (n, ok, d = '') => { console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : '  -> ' + d)); if (!ok) fails.push(n); };
  const rules = await (await fetch(API + '/flights/name-rules')).json();
  const ruleFor = (code) => rules.data.find((x) => x.code === code) || rules.default;

  const search = async (dest) => {
    await page.goto(APP + '/');
    await page.locator(tid('svc-flight')).first().click();
    await page.locator(tid('search-btn')).waitFor();
    if (dest) {
      await page.locator(tid('f-destination')).first().click();
      await page.locator(tid('f-destination-search')).fill(dest);
      await page.locator(tid(`f-destination-opt-${dest}`)).first().click();
    }
    await page.locator(tid('search-btn')).first().click();
    await page.locator(tid('result-card')).first().waitFor({ timeout: 30000 });
    await page.locator(tid('result-card')).first().click();
    await page.locator(tid('p0-single')).waitFor({ timeout: 15000 });
  };

  // Domestic flight (default destination).
  await search(null);
  const firstOffer = searches.at(-1)?.data?.legs?.[0]?.offers?.[0];
  await page.locator(`${tid('p0-single-toggle')} input`).first().click({ force: true }).catch(() => page.locator(tid('p0-single-toggle')).first().click());
  await page.locator(tid('p0-single-name')).fill('Ranveer');
  await page.waitForTimeout(500);
  const first = await page.locator(tid('p0-first_name')).inputValue(), last = await page.locator(tid('p0-last_name')).inputValue();
  const code = airlineOf(firstOffer?.segments);
  const [ef, el] = expected(ruleFor(code), 'no_surname', 'Ranveer');
  check(`app: boxes filled with the airline's rule (${code}: ${ruleFor(code).no_surname})`, first === ef && last === el, `${first} ${last} vs ${ef} ${el}`);
  check('app: filled boxes are locked', await page.locator(tid('p0-first_name')).evaluate((e) => e.readOnly || e.disabled) && await page.locator(tid('p0-last_name')).evaluate((e) => e.readOnly || e.disabled));
  check('app: note says how the airline wants it', /wants/.test(await page.locator(tid('p0-single-note')).innerText()));
  await page.screenshot({ path: path.join(OUT, 'single-name-app.png'), fullPage: true });
  await page.locator(tid('c-email')).fill('single.guest@example.com');
  await page.locator(tid('c-phone')).fill('9800000009');
  await page.locator(tid('to-payment')).click();
  await page.waitForTimeout(3000);
  const p0 = holds.at(-1)?.passengers?.[0] || {};
  check('app: hold carries the case and the passport name', p0.name_case === 'no_surname' && p0.passport_name === 'Ranveer' && p0.first_name === ef, JSON.stringify(p0));

  // Flight to Dubai: the UAE warning.
  await search('DXB');
  await page.locator(`${tid('p0-single-toggle')} input`).first().click({ force: true }).catch(() => page.locator(tid('p0-single-toggle')).first().click());
  await page.waitForTimeout(400);
  const offer = searches.at(-1)?.data?.legs?.[0]?.offers?.[0];
  const segs = offer?.segments || []; const end = segs[segs.length - 1]?.destination;
  check('app: UAE warning on a trip ending in Dubai', end !== 'DXB' || await page.locator(tid('p0-single-uae')).isVisible(), end);
  await page.screenshot({ path: path.join(OUT, 'single-name-app-uae.png'), fullPage: true });

  check('app: no sideways scroll', await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1));
  check('app: no JavaScript errors', errors.length === 0, errors.join(' | '));
  await browser.close();
  process.exit(fails.length ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
