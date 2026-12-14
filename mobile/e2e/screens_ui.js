// Phone-size screenshots of the screens the logo / service icon / filter
// work touches, for before-and-after sheets:
//   APP_URL=http://127.0.0.1:8040 OUT=/tmp/after node e2e/screens_ui.js
// Uses only testIDs that exist on both the old and the new screens.
const { chromium, devices } = require('playwright');
const fs = require('fs');
const path = require('path');

const APP = process.env.APP_URL || 'http://127.0.0.1:8040';
const OUT = process.env.OUT || path.join(__dirname, 'results', 'ui');
fs.mkdirSync(OUT, { recursive: true });
const tid = (id) => `[data-testid="${id}"]`;

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ ...devices['Pixel 7'], deviceScaleFactor: Number(process.env.SHOT_SCALE || 2), locale: 'en-IN', timezoneId: 'Asia/Kolkata' });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));
  const shot = async (n) => { await page.waitForTimeout(600); await page.screenshot({ path: path.join(OUT, n + '.png') }); console.log('shot', n); };

  await page.goto(APP + '/');
  await page.locator(tid('svc-flight')).waitFor({ timeout: 30000 });
  await shot('01-home');
  await page.goto(APP + '/login');
  await page.locator(tid('a-email')).waitFor();
  await shot('02-login');
  await page.locator(tid('auth-who')).getByText('Partner / Agent').click().catch(() => {});
  await shot('03-login-partner');

  for (const [svc, n] of [['flight', 10], ['hotel', 20], ['bus', 30], ['cab', 40], ['holiday', 50], ['insurance', 60]]) {
    await page.goto(APP + '/');
    await page.locator(tid('svc-' + svc)).waitFor({ timeout: 30000 });
    await page.locator(tid('svc-' + svc)).click();
    await page.locator(tid('search-btn')).waitFor({ timeout: 15000 });
    if (svc === 'flight') await shot(`${n}-${svc}-search`);
    await page.locator(tid('search-btn')).click();
    await page.locator(tid('result-card')).first().waitFor({ timeout: 30000 });
    await shot(`${n + 1}-${svc}-results`);
    await page.locator(tid('sort-btn')).click();
    await page.locator(tid('sort-sheet')).waitFor();
    await shot(`${n + 2}-${svc}-sort`);
    await page.locator(tid('sort-sheet-close')).click();
    await page.waitForTimeout(400);
    await page.locator(tid('filter-btn')).click();
    await page.locator(tid('filter-sheet')).waitFor();
    await shot(`${n + 3}-${svc}-filter`);
    // The rest of a long filter sheet.
    const scroller = page.locator(tid('filter-scroll'));
    if (await scroller.count()) {
      for (let i = 4; i <= 6; i++) {
        const more = await scroller.evaluate((el) => { const s = el.scrollTop; el.scrollTop += el.clientHeight * 0.85; return el.scrollTop > s; });
        if (!more) break;
        await shot(`${n + i}-${svc}-filter-more`);
      }
    }
  }
  console.log(errors.length ? 'PAGE ERRORS: ' + errors.join(' | ') : 'no page errors');
  await browser.close();
})();
