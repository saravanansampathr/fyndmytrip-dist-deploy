const { chromium } = require('playwright');
// Screens of every service from search through payment and confirmation, desktop + phone.
// Test environment only: wallet/test gateway, no real money.
const FE = process.env.FE_URL || 'http://127.0.0.1:8021', API = process.env.API_URL || 'http://127.0.0.1:8011';
const OUT = process.env.OUT || '/tmp/journey';
const fs = require('fs'); fs.mkdirSync(OUT, { recursive: true });
const log = [];
const DESK = { viewport: { width: 1440, height: 900 } };
const PHONE = { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 };

async function session(browser, opts) {
  const ctx = await browser.newContext(opts);
  const page = await ctx.newPage();
  const st = { errors: [] };
  page.on('pageerror', e => st.errors.push(e.message));
  page.on('dialog', d => d.accept('ok'));
  await page.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    try {
      const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers });
      await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } });
    } catch (e) { await route.abort(); }
  });
  await page.goto(FE + '/login');
  await page.fill('input[type=email]', 'customer@fyndmytrip.com');
  await page.fill('input[type=password]', 'password');
  await Promise.all([page.waitForLoadState('networkidle'), page.click('button[type=submit]')]);
  await page.waitForTimeout(800);
  return { ctx, page, st };
}
const settle = async p => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(900); };
async function click(page, re, { scope = 'button', nth = 0 } = {}) {
  await page.locator(scope).filter({ hasText: re }).filter({ visible: true }).nth(nth).click();
  await settle(page);
}
const fillIf = async (page, sel, v) => { const l = page.locator(sel); if (await l.count()) await l.first().fill(v); };
const contact = async page => { await fillIf(page, '#contact_email', 'asha.rao@example.com'); await fillIf(page, '#contact_phone', '9876543210'); };

let cur = { dev: '', svc: '', n: 0 };
async function snap(page, step) {
  cur.n++;
  const f = `${OUT}/${cur.dev}-${cur.svc}-${String(cur.n).padStart(2, '0')}-${step.replace(/\W+/g, '_')}.png`;
  await page.evaluate(() => window.scrollTo(0, 0));
  await page.waitForTimeout(300);
  await page.screenshot({ path: f, fullPage: true });
  log.push({ dev: cur.dev, svc: cur.svc, step, file: f });
}

// Gateway route so the payment-method screen shows: untick wallet, pay, pick UPI, mark paid.
async function payAndConfirm(page) {
  const cb = page.locator('input[type=checkbox]').filter({ visible: true });
  if (await page.getByText(/Use my wallet balance/).count() && await cb.count()) { await cb.first().uncheck().catch(() => {}); await page.waitForTimeout(400); }
  await snap(page, 'Review and pay');
  await click(page, /^(Pay|Proceed to payment gateway)/);
  if (await page.getByText('Choose a payment method').count()) {
    await snap(page, 'Payment method');
    await click(page, /UPI/);
    await snap(page, 'Payment (UPI test)');
    await click(page, /completed payment/);
  }
  await page.getByText(/(Booking|Policy) confirmed|Total paid/).first().waitFor({ timeout: 15000 }).catch(() => {});
  await settle(page);
  await snap(page, 'Booking confirmed');
}

const flows = {
  async flights(page) {
    await page.goto(FE + '/flights'); await settle(page); await snap(page, 'Search');
    await click(page, /^Search flights$/); await snap(page, 'Results');
    await click(page, /^Book$/);
    await contact(page); await page.fill('#first-name-0', 'Asha'); await page.fill('#last-name-0', 'Rao');
    await snap(page, 'Traveller details');
    await click(page, /Continue to seats/); await snap(page, 'Seats and extras');
    await click(page, /Continue to review/);
    await payAndConfirm(page);
  },
  async hotels(page) {
    await page.goto(FE + '/hotels'); await settle(page);
    await page.fill('#hotel-rooms', '1'); await page.fill('#hotel-guests', '2');
    await snap(page, 'Search');
    await click(page, /^Search hotels$/); await snap(page, 'Results');
    await click(page, /^View rooms$/, { scope: 'a' }); await snap(page, 'Hotel and rooms');
    await click(page, /^Book now$/);
    await contact(page); await page.fill('#guest-name-0', 'Asha Rao'); await page.fill('#guest-age-0', '34');
    await fillIf(page, '#guest-name-1', 'Ravi Rao'); await fillIf(page, '#guest-age-1', '36');
    await snap(page, 'Guest details');
    await click(page, /^Continue to review$/);
    await payAndConfirm(page);
  },
  async buses(page) {
    await page.goto(FE + '/buses'); await settle(page); await snap(page, 'Search');
    await click(page, /^Search buses$/); await snap(page, 'Results');
    await click(page, /^View seats$/);
    const seats = page.locator('button[title^="Seat "]:not([disabled])');
    for (const i of [0, 1]) { await seats.nth(i).click(); await page.waitForTimeout(300); }
    await snap(page, 'Seat selection');
    await click(page, /Continue to passenger details/);
    await contact(page);
    const titles = page.locator('select').filter({ has: page.locator('option', { hasText: /^Mrs$/ }) });
    for (const i of [0, 1]) { await page.fill(`#passenger-name-${i}`, ['Asha Rao', 'Meera Rao'][i]); await page.fill(`#passenger-age-${i}`, '35'); if (await titles.nth(i).count()) await titles.nth(i).selectOption('Mrs'); }
    await snap(page, 'Passenger details');
    await click(page, /^Continue to review$/);
    await payAndConfirm(page);
  },
  async holidays(page) {
    await page.goto(FE + '/holidays'); await settle(page); await snap(page, 'Search');
    await page.goto(FE + '/packages/goa-beach-escape-north-south-goa'); await settle(page);
    await snap(page, 'Package details');
    await page.fill('main input[type=date]', new Date(Date.now() + 40 * 864e5).toISOString().slice(0, 10));
    await contact(page); await fillIf(page, 'input[placeholder="Contact email"]', 'asha.rao@example.com'); await fillIf(page, 'input[placeholder="10-digit mobile number"]', '9876543210');
    await page.fill('input[placeholder="First name"]', 'Asha'); await page.fill('input[placeholder="Last name"]', 'Rao');
    await click(page, /Add travell?er/); await page.locator('input[placeholder="First name"]').nth(1).fill('Ravi'); await page.locator('input[placeholder="Last name"]').nth(1).fill('Rao');
    await page.waitForTimeout(800);
    await snap(page, 'Travellers and price');
    await click(page, /^Request booking$/);
    await page.locator('.fmt-hpay input[type=checkbox]').uncheck().catch(() => {}); await page.waitForTimeout(500);
    await page.screenshot({ path: `${OUT}/${cur.dev}-${cur.svc}-pay-viewport.png` });
    await snap(page, 'Review and pay');
    await click(page, /Proceed to payment gateway/);
    if (await page.getByText('Choose a payment method').count()) await snap(page, 'Payment method');
    await click(page, /UPI/); await snap(page, 'Payment (UPI test)');
    await click(page, /completed payment/);
    await snap(page, 'Booking confirmed');
  },
  async visa(page) {
    await page.goto(FE + '/visa'); await settle(page); await snap(page, 'Search');
    await page.fill('main input', 'Thailand'); await page.waitForTimeout(1500);
    await snap(page, 'Results');
    const det = page.locator('button').filter({ hasText: /^Visa details$/ }).filter({ visible: true });
    if (await det.count()) { await det.first().click(); await settle(page); await snap(page, 'Visa details'); await page.keyboard.press('Escape'); await page.waitForTimeout(400); }
    await click(page, /^Apply now$/);
    await page.fill('input[aria-label="Travel date"]', new Date(Date.now() + 30 * 864e5).toISOString().slice(0, 10));
    await page.fill('input[placeholder="Full name (as on passport)"]', 'Asha Rao'); await page.fill('input[placeholder="Passport no."]', 'Z1234567');
    await page.fill('input[aria-label="Applicant 1 Passport expiry *"]', new Date(Date.now() + 900 * 864e5).toISOString().slice(0, 10));
    await snap(page, 'Applicant details');
    await click(page, /Continue to payment/);
    await snap(page, 'Review and pay');
    await click(page, /^Pay ₹/);
    await snap(page, 'Booking confirmed');
  },
};
for (const [svc, path, btn, extra] of [
  ['cabs', '/cabs', /^Search cabs$/, null],
  ['cruises', '/cruises', /^Search sailings$/, null],
  ['activities', '/activities', /^Search activities$/, ['#activity-travellers', '2']],
  ['insurance', '/insurance', /^Search plans$/, ['[data-testid=fhd-ins-dob]', '1990-04-12']],
]) {
  flows[svc] = async page => {
    await page.goto(FE + path); await settle(page);
    if (svc === 'insurance') await page.click('[data-testid=fhd-ins-open]');
    if (extra) await page.fill(extra[0], extra[1]);
    if (svc === 'insurance') await page.click('.fhd-ins-done');
    await snap(page, 'Search');
    await click(page, btn); await snap(page, 'Results');
    await click(page, /^Select$/);
    await contact(page);
    for (let i = 0; i < 4; i++) {
      if (!(await page.locator(`#passenger-name-${i}`).count())) break;
      await page.fill(`#passenger-name-${i}`, ['Asha Rao', 'Ravi Rao', 'Meera Rao', 'Kiran Rao'][i]);
      await fillIf(page, `#passenger-age-${i}`, '35');
      await fillIf(page, `#ins-dob-${i}`, '1990-04-12');
      await fillIf(page, `#ins-passport-${i}`, 'Z123456' + i);
      await fillIf(page, `#ins-passport-expiry-${i}`, new Date(Date.now() + 900 * 864e5).toISOString().slice(0, 10));
    }
    await snap(page, 'Traveller details');
    await click(page, /^Continue to review$/);
    await payAndConfirm(page);
  };
}

(async () => {
  const browser = await chromium.launch();
  const only = (process.env.ONLY || '').split(',').filter(Boolean);
  const devs = (process.env.DEVS || 'desktop,phone').split(',');
  for (const [dev, opts] of [['desktop', DESK], ['phone', PHONE]]) {
    if (!devs.includes(dev)) continue;
    for (const svc of ['flights', 'hotels', 'buses', 'cabs', 'holidays', 'cruises', 'activities', 'insurance', 'visa']) {
      if (only.length && !only.includes(svc)) continue;
      cur = { dev, svc, n: 0 };
      const { ctx, page, st } = await session(browser, opts);
      let ok = true, err = '';
      try { await flows[svc](page); } catch (e) { ok = false; err = e.message.split('\n')[0]; await snap(page, 'FAILED here').catch(() => {}); }
      const conf = log.filter(l => l.dev === dev && l.svc === svc && l.step === 'Booking confirmed').length > 0;
      const txt = ok ? await page.locator('body').innerText() : '';
      const confirmed = /(Booking|Policy) confirmed|booking confirmed|Payment received/i.test(txt);
      console.log(`${ok && confirmed ? 'PASS' : 'FAIL'} ${dev} ${svc} ${err} ${st.errors.length ? 'jserr:' + st.errors.join('|').slice(0, 200) : ''}`);
      log.push({ dev, svc, result: ok && confirmed ? 'pass' : 'fail', err, jserr: st.errors.slice(0, 3) });
      await ctx.close();
    }
  }
  fs.writeFileSync(`${OUT}/log.json`, JSON.stringify(log, null, 1));
  await browser.close();
})();
