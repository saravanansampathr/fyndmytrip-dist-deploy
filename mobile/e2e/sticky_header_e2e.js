// The brand top bar stays in view while Home and the partner Dashboard
// scroll, and once the service tiles scroll away a compact row of the same
// services slides in under the bar and still opens each search. Runs on an
// Android phone, a small Android phone and an iPhone, against a local API
// (see README), and saves screenshots for each when SHOTS=<dir> is set.
//   APP_URL=http://127.0.0.1:8040 SHOTS=/tmp/sticky node e2e/sticky_header_e2e.js
const { chromium, devices } = require('playwright');
const fs = require('fs');

const APP = process.env.APP_URL || 'http://127.0.0.1:8040';
const SHOTS = process.env.SHOTS;
const CHECK = process.env.CHECK !== '0'; // CHECK=0 only takes screenshots (for the old build)
const AGENT = process.env.AGENT_EMAIL || 'agent@fyndmytrip.com';
const tid = (id) => `[data-testid="${id}"]`;
const PHONES = {
  pixel7: { ...devices['Pixel 7'] },
  small: { ...devices['Galaxy S9+'], viewport: { width: 360, height: 640 } },
  iphone: { ...devices['iPhone 14'] },
};
const results = [];
if (SHOTS) fs.mkdirSync(SHOTS, { recursive: true });

async function shot(page, name) { if (SHOTS) await page.screenshot({ path: `${SHOTS}/${name}.png` }); }
async function scrollTo(page, y) {
  // The screen's own scroll view (react-native-web renders it as an overflowing div).
  await page.evaluate((y) => {
    const els = [...document.querySelectorAll('div')].filter((d) => d.scrollHeight > d.clientHeight + 40 && /(auto|scroll)/.test(getComputedStyle(d).overflowY) && d.offsetParent);
    const el = els.sort((a, b) => b.clientHeight - a.clientHeight)[0];
    el.scrollTop = y === 'end' ? el.scrollHeight : y;
    el.dispatchEvent(new Event('scroll'));
  }, y);
  await page.waitForTimeout(700); // the row's fade-in
}
async function visibleAtTop(page, id) {
  const b = await page.locator(tid(id)).first().boundingBox();
  return b && b.y >= -1 && b.y < 140;
}
const opacity = (page, id) => page.locator(tid(id)).first().evaluate((e) => Number(getComputedStyle(e).opacity));

async function check(name, phone, fn) {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ ...PHONES[phone], locale: 'en-IN', timezoneId: 'Asia/Kolkata' });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));
  try {
    const info = await fn(page, phone);
    if (errors.length) throw new Error('page errors: ' + errors.join(' | '));
    results.push({ ok: true }); console.log('PASS', name, phone, info ? JSON.stringify(info) : '');
  } catch (e) {
    await page.screenshot({ path: `/tmp/sticky-fail-${phone}-${name.replace(/\W+/g, '-')}.png` }).catch(() => {});
    results.push({ ok: false }); console.log('FAIL', name, phone, e.message);
  }
  await browser.close();
}

(async () => {
  for (const phone of Object.keys(PHONES)) {
    await check('home: bar stays, services follow', phone, async (page) => {
      await page.goto(APP + '/');
      await page.locator(tid('svc-flight')).waitFor({ timeout: 30000 });
      await page.waitForTimeout(800);
      await shot(page, `${phone}-home-1-top`);
      if (!CHECK) { await scrollTo(page, 420); await shot(page, `${phone}-home-2-scrolled`); await scrollTo(page, 'end'); await shot(page, `${phone}-home-3-bottom`); return; }
      if (await opacity(page, 'home-sticky-services') > 0.05) throw new Error('service row should be hidden at the top');
      // Since Dec 23 the card holds the services and the search form; the
      // row comes in once that whole card has scrolled away.
      await scrollTo(page, 1400);
      await shot(page, `${phone}-home-2-scrolled`);
      if (!await visibleAtTop(page, 'home-topbar') || !await visibleAtTop(page, 'brand-logo')) throw new Error('top bar or logo scrolled away');
      if (await opacity(page, 'home-sticky-services') < 0.95) throw new Error('service row did not appear');
      await scrollTo(page, 'end');
      await shot(page, `${phone}-home-3-bottom`);
      if (!await visibleAtTop(page, 'brand-logo')) throw new Error('logo gone at the bottom');
      if (!await page.locator(tid('home-bell')).isVisible()) throw new Error('bell gone');
      // Back to the top: the row goes away again, the full grid is there.
      await scrollTo(page, 0);
      if (await opacity(page, 'home-sticky-services') > 0.05) throw new Error('service row stayed at the top');
      // The sticky row still opens a search.
      await scrollTo(page, 'end');
      await page.locator(tid('sticky-svc-hotel')).click();
      await page.locator(tid('search-btn')).waitFor({ timeout: 15000 });
      return { services: await page.evaluate(() => document.querySelectorAll('[data-testid^="sticky-svc-"]').length) };
    });

    await check('partner dashboard: bar stays, wallet and services follow', phone, async (page) => {
      await page.goto(APP + '/login?who=partner');
      await page.locator(tid('a-email')).fill(AGENT);
      await page.locator(tid('a-password')).fill('password');
      await page.locator(tid('a-submit')).click();
      await page.locator(tid('partner-wallet')).waitFor({ timeout: 20000 });
      await page.locator(tid('partner-count')).waitFor({ timeout: 20000 });
      await page.waitForTimeout(3500); // the welcome toast
      await shot(page, `${phone}-partner-1-top`);
      await scrollTo(page, 'end');
      await shot(page, `${phone}-partner-2-scrolled`);
      if (!CHECK) return;
      if (!await visibleAtTop(page, 'partner-name')) throw new Error('name bar scrolled away');
      if (await opacity(page, 'partner-bar-wallet') < 0.95) throw new Error('wallet did not move into the bar');
      if (await opacity(page, 'partner-sticky-services') < 0.95) {
        // A tall phone with few bookings may not scroll far enough for the
        // row: then the quick-book tiles themselves must still be on screen.
        const tile = await page.locator(tid('quick-flight')).first().boundingBox();
        const vh = page.viewportSize().height;
        if (!tile || tile.y + tile.height < 40 || tile.y > vh) throw new Error(`quick-book row did not appear and the tiles are off screen (tile at ${tile && Math.round(tile.y)}..${tile && Math.round(tile.y + tile.height)}, screen ${vh})`);
        return { note: 'page too short to scroll the tiles away; tiles still on screen' };
      }
      await page.locator(tid('sticky-quick-bus')).click();
      await page.locator(tid('search-btn')).waitFor({ timeout: 15000 });
      return {};
    });
  }
  const bad = results.filter((r) => !r.ok);
  console.log(`${results.length - bad.length}/${results.length} passed`);
  process.exit(bad.length ? 1 : 0);
})();
