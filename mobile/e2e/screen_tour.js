// Phone screenshots of every app screen, signed out, as a customer and as an
// agent, for screen-by-screen reviews and before/after sheets:
//   APP_URL=http://127.0.0.1:8040 OUT=/tmp/tour node e2e/screen_tour.js
// FULL=1 also takes a full-length shot of long screens.
const { chromium, devices } = require('playwright');
const fs = require('fs');
const path = require('path');

const APP = process.env.APP_URL || 'http://127.0.0.1:8040';
const OUT = process.env.OUT || path.join(__dirname, 'results', 'tour');
const DEVICE = process.env.DEVICE || 'Pixel 7';
fs.mkdirSync(OUT, { recursive: true });
const tid = (id) => `[data-testid="${id}"]`;
const errors = [];

async function session(name, fn) {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ ...devices[DEVICE], deviceScaleFactor: Number(process.env.SHOT_SCALE || 1), locale: 'en-IN', timezoneId: 'Asia/Kolkata' });
  const page = await ctx.newPage();
  page.on('pageerror', (e) => errors.push(`${name}: ${e.message}`));
  try { await fn(page); } catch (e) { errors.push(`${name}: ${e.message}`); await page.screenshot({ path: path.join(OUT, `zz-fail-${name}.png`) }).catch(() => {}); }
  await browser.close();
}
const shot = async (page, n, full) => {
  await page.waitForTimeout(700);
  await page.screenshot({ path: path.join(OUT, n + '.png') });
  if (full && process.env.FULL) {
    // React Native Web scrolls inside a div: grow the viewport to its height.
    const h = await page.evaluate(() => Math.max(...[...document.querySelectorAll('div')].filter((d) => d.scrollHeight > d.clientHeight + 20 && getComputedStyle(d).overflowY !== 'visible').map((d) => d.scrollHeight), innerHeight));
    const vp = page.viewportSize();
    await page.setViewportSize({ width: vp.width, height: Math.min(h + 120, 6000) });
    await page.waitForTimeout(500);
    await page.screenshot({ path: path.join(OUT, n + '-full.png') });
    await page.setViewportSize(vp);
  }
  console.log('shot', n);
};
const go = async (page, url, id) => { await page.goto(APP + url); await page.locator(tid(id)).first().waitFor({ timeout: 30000 }); };
async function signIn(page, email, who) {
  await go(page, '/login', 'a-email');
  if (who === 'partner') await page.locator(tid('auth-who')).getByText('Partner / Agent').click();
  await page.locator(tid('a-email')).fill(email);
  await page.locator(tid('a-password')).fill('password');
  await page.locator(tid('a-submit')).click();
  await page.waitForURL((u) => !u.pathname.includes('login'), { timeout: 15000 });
  await page.waitForTimeout(1500);
}
const SERVICES = ['flight', 'hotel', 'bus', 'cab', 'holiday', 'cruise', 'activity', 'insurance', 'visa'];

(async () => {
  await session('guest', async (page) => {
    await go(page, '/', 'svc-flight');
    await shot(page, 'g01-home', true);
    await go(page, '/login', 'a-email');
    await shot(page, 'g02-login-customer');
    await page.locator(tid('auth-mode')).getByText('Create account').click();
    await shot(page, 'g03-register');
    await page.locator(tid('auth-mode')).getByText('Sign in').click();
    await page.locator(tid('a-forgot')).click();
    await shot(page, 'g04-forgot');
    await go(page, '/login', 'a-email');
    await page.locator(tid('auth-who')).getByText('Partner / Agent').click();
    await shot(page, 'g05-login-partner', true);
    for (const [i, s] of SERVICES.entries()) {
      await go(page, '/', 'svc-' + s);
      await page.locator(tid('svc-' + s)).click();
      await page.locator(tid('search-btn')).waitFor({ timeout: 15000 });
      await shot(page, `g1${i}-search-${s}`);
      await page.locator(tid('search-btn')).click();
      const ok = await page.locator(tid('result-card')).first().waitFor({ timeout: 30000 }).then(() => true).catch(() => false);
      await shot(page, `g2${i}-results-${s}`);
      if (ok && ['flight', 'hotel', 'holiday'].includes(s)) {
        await page.locator(tid('result-card')).first().click();
        await page.locator(tid('continue-btn')).waitFor({ timeout: 15000 }).catch(() => {});
        await shot(page, `g3${i}-details-${s}`, true);
        if (s === 'flight') {
          await page.locator(tid('continue-btn')).click();
          await page.locator(tid('to-payment')).waitFor({ timeout: 15000 });
          await shot(page, 'g40-travellers-flight', true);
        }
      }
    }
    await go(page, '/trips', 'trips-login');
    await shot(page, 'g50-trips');
    await go(page, '/wallet', 'wallet-login');
    await shot(page, 'g51-wallet');
    await go(page, '/account', 'acct-login');
    await shot(page, 'g52-account', true);
    await go(page, '/offers', 'offer-card');
    await shot(page, 'g53-offers');
    await page.goto(APP + '/notifications'); await page.waitForTimeout(2000);
    await shot(page, 'g54-notifications');
  });

  await session('customer', async (page) => {
    await signIn(page, process.env.CUSTOMER_EMAIL || 'customer@fyndmytrip.com');
    await go(page, '/', 'svc-flight');
    await shot(page, 'c01-home', true);
    await go(page, '/trips', 'trips');
    await page.waitForTimeout(1500);
    await shot(page, 'c02-trips', true);
    if (await page.locator(tid('trip-row')).count()) {
      await page.locator(tid('trip-row')).first().click();
      await page.locator(tid('trip-ref')).waitFor({ timeout: 15000 }).catch(() => {});
      await shot(page, 'c03-trip', true);
    }
    await go(page, '/wallet', 'wallet-balance');
    await shot(page, 'c04-wallet', true);
    await go(page, '/account', 'acct-name');
    await shot(page, 'c05-account', true);
    await page.goto(APP + '/notifications'); await page.waitForTimeout(2000);
    await shot(page, 'c06-notifications');
  });

  await session('agent', async (page) => {
    await signIn(page, process.env.AGENT_EMAIL || 'agent@fyndmytrip.com', 'partner');
    await go(page, '/partner', 'partner-wallet');
    await page.waitForTimeout(1500);
    await shot(page, 'a01-dashboard', true);
    await go(page, '/', 'svc-flight');
    await shot(page, 'a02-home');
    await go(page, '/trips', 'trips');
    await page.waitForTimeout(1500);
    await shot(page, 'a03-bookings', true);
    await go(page, '/wallet', 'wallet-balance');
    await shot(page, 'a04-wallet', true);
    await go(page, '/account', 'acct-name');
    await shot(page, 'a05-account', true);
    await page.locator(tid('svc-flight')).count();
    await go(page, '/', 'svc-flight');
    await page.locator(tid('svc-flight')).click();
    await page.locator(tid('search-btn')).click();
    await page.locator(tid('result-card')).first().waitFor({ timeout: 30000 });
    await page.locator(tid('result-card')).first().click();
    await page.locator(tid('continue-btn')).click();
    await page.locator(tid('to-payment')).waitFor({ timeout: 15000 });
    await shot(page, 'a06-travellers', true);
    await page.locator(tid('p0-first_name')).fill('Meera');
    await page.locator(tid('p0-last_name')).fill('Iyer');
    await page.locator(tid('c-email')).fill('meera@example.com');
    await page.locator(tid('c-phone')).fill('+919800000009');
    await page.locator(tid('to-payment')).click();
    await page.locator(tid('pay-total')).waitFor({ timeout: 20000 });
    await shot(page, 'a07-payment', true);
    await page.locator(tid('pm-fmt_wallet')).click().catch(() => {});
    await page.locator(tid('pay-btn')).click();
    await page.locator(tid('done-status')).waitFor({ timeout: 30000 });
    await shot(page, 'a08-done', true);
  });
  console.log(errors.length ? 'ERRORS:\n' + errors.join('\n') : 'no errors');
})();
