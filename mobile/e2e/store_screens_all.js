// Play Store screenshots, one set per service (Dec 31): the web build of the
// app against the local test API, signed in as the test customer. For each
// service: the search card on Home, the results and the first result's page.
// Raw screens are 1080 x 2280 (a 360 x 760 phone at 3x); e2e/store_frames.py
// puts each in a phone frame with a caption at Play's 1080 x 1920.
//   APP_URL=http://127.0.0.1:8040 OUT_DIR=... node e2e/store_screens_all.js
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');
const { completeSearch } = require('./search_helpers');

const APP = process.env.APP_URL || 'http://127.0.0.1:8040';
const OUT = process.env.OUT_DIR || path.join(__dirname, '..', 'store', 'screens-all');
fs.mkdirSync(OUT, { recursive: true });
const tid = (id) => `[data-testid="${id}"]`;
// A pick on the search card before searching, so the screen shows something
// a traveller would look for (a priced visa, a month that still has sailings).
const SETUP = {
  visa: async (page) => {
    await page.locator(tid('f-q')).click();
    await page.locator(tid('f-q-search')).fill('United Arab');
    await page.locator('[data-testid^="f-q-opt-"]').first().click();
  },
  cruise: async (page) => {
    const d = new Date(); d.setMonth(d.getMonth() + 1, 1);
    const label = d.toLocaleString('en-GB', { month: 'short' }) + ' ' + d.getFullYear();
    await page.locator(tid('f-sail_month')).click();
    await page.getByText(label, { exact: true }).last().click();
  },
};
const SERVICES = ['flight', 'hotel', 'bus', 'cab', 'holiday', 'cruise', 'activity', 'insurance', 'visa'];

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({
    viewport: { width: 360, height: 760 }, deviceScaleFactor: 3, isMobile: true, hasTouch: true,
    locale: 'en-IN', timezoneId: 'Asia/Kolkata',
  });
  const page = await ctx.newPage();
  // The local test suppliers use names like "MockAir": neutral names for the store.
  const tidy = () => page.evaluate(() => {
    const w = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    for (let n; (n = w.nextNode());) n.nodeValue = n.nodeValue.replace(/MockAir Domestic/g, 'Metro Domestic').replace(/MockAir/g, 'Meridian').replace(/MOCK-/g, '').replace(/Mock(Bus|Cab|Tours|Hotel|Cruise)/g, 'Swift $1').replace(/\bMock /g, '').replace(/\bTest /g, '')
      .replace(/Demo Customer/g, 'Priya Raman').replace(/, Demo\b/g, ', Priya');
  });
  const shot = async (n) => { await page.waitForTimeout(1200); await tidy(); await page.screenshot({ path: path.join(OUT, n + '.png') }); console.log('saved', n); };
  const home = async () => { await page.goto(APP + '/'); await page.locator(tid('svc-flight')).waitFor({ timeout: 30000 }); };

  // Signed in as the local test customer (cabs need an account).
  await page.goto(APP + '/login');
  await page.locator(tid('a-email')).fill('customer@fyndmytrip.com');
  await page.locator(tid('a-password')).fill('password');
  await page.locator(tid('a-submit')).click();
  await page.waitForTimeout(3000);

  await home();
  await page.waitForTimeout(3000); // let a welcome toast go
  await shot('00-home');
  let ok = 0;
  for (const [i, s] of SERVICES.entries()) {
    const n = String(i + 1).padStart(2, '0') + '-' + s;
    try {
      await home();
      await page.locator(tid('svc-' + s)).click();
      await page.locator(tid('search-btn')).first().waitFor({ timeout: 15000 });
      if (SETUP[s]) { await SETUP[s](page); await page.waitForTimeout(600); }
      await shot(n + '-a-search');
      await completeSearch(page);
      await page.waitForTimeout(1500);
      await shot(n + '-b-results');
      await page.locator(tid('result-card')).first().click();
      await page.waitForTimeout(3500);
      await shot(n + '-c-details');
      ok++;
    } catch (e) {
      console.log('FAIL', s, String(e.message || e).split('\n')[0]);
      await page.screenshot({ path: path.join(OUT, n + '-failed.png') }).catch(() => {});
    }
  }
  console.log(`${ok} of ${SERVICES.length} services captured`);
  await browser.close();
  process.exit(ok === SERVICES.length ? 0 : 1);
})().catch((e) => { console.error(e); process.exit(1); });
