// End-to-end run of the app's web build against a local API, on a phone-sized
// screen. Start the API (see README) and serve dist-web, then:
//   APP_URL=http://127.0.0.1:8040 node e2e/app_e2e.js
// Screenshots of every main screen go to RESULTS_DIR (default e2e/results).
const { chromium, devices } = require('playwright');
const fs = require('fs');
const path = require('path');

const APP = process.env.APP_URL || 'http://127.0.0.1:8040';
const OUT = process.env.RESULTS_DIR || path.join(__dirname, 'results');
const SCALE = Number(process.env.SHOT_SCALE || 1);
fs.mkdirSync(OUT, { recursive: true });
const results = [];
const tid = (id) => `[data-testid="${id}"]`;

async function run(name, fn) {
  if (process.env.ONLY && !name.includes(process.env.ONLY)) return;
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ ...devices['Pixel 7'], deviceScaleFactor: SCALE, locale: 'en-IN', timezoneId: 'Asia/Kolkata' });
  // NATIVE=1: send API calls the way the phone app does, with no browser
  // Origin header, so the API trusts X-Storefront-Host (a white-label build
  // then books under the partner's account, as on a real phone).
  if (process.env.NATIVE) {
    await ctx.route(/\/api\//, async (r) => {
      const req = r.request();
      if (req.method() === 'OPTIONS') return r.fulfill({ status: 204, headers: { 'access-control-allow-origin': '*', 'access-control-allow-headers': '*', 'access-control-allow-methods': '*' } });
      const headers = { ...req.headers() }; delete headers.origin; delete headers.referer;
      const resp = await r.fetch({ headers });
      await r.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } });
    });
  }
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));
  const t0 = Date.now();
  try {
    const info = await fn(page);
    if (errors.length) throw new Error('page errors: ' + errors.join(' | '));
    results.push({ name, ok: true, ms: Date.now() - t0, ...info });
    console.log('PASS', name, info ? JSON.stringify(info) : '');
  } catch (e) {
    await page.screenshot({ path: path.join(OUT, `fail-${name.replace(/\W+/g, '-')}.png`) }).catch(() => {});
    results.push({ name, ok: false, error: String(e.message || e), errors });
    console.log('FAIL', name, e.message);
  }
  await browser.close();
}

const shot = async (page, n) => { await page.waitForTimeout(400); await page.screenshot({ path: path.join(OUT, n + '.png') }); };
const text = async (page, id) => (await page.locator(tid(id)).first().innerText()).trim();
const num = (s) => Number(String(s).replace(/[^0-9.]/g, ''));
const click = (page, id) => page.locator(tid(id)).first().click();

async function open(page) {
  await page.goto(APP + '/');
  await page.locator(tid('svc-flight')).waitFor({ timeout: 30000 });
}
const CUSTOMER = process.env.CUSTOMER_EMAIL || 'customer@fyndmytrip.com';
const AGENT = process.env.AGENT_EMAIL || 'agent@fyndmytrip.com';
async function signIn(page, email = CUSTOMER) {
  await page.goto(APP + '/login');
  await page.locator(tid('a-email')).fill(email);
  await page.locator(tid('a-password')).fill('password');
  await click(page, 'a-submit');
  await page.waitForURL((u) => !u.pathname.includes('login'), { timeout: 15000 });
  await page.locator(tid('svc-flight')).waitFor({ timeout: 30000 }).catch(() => {});
}
/** Home → service tile → search screen → results → first option. */
async function searchAndPick(page, svc) {
  await click(page, 'svc-' + svc);
  await page.locator(tid('search-btn')).waitFor({ timeout: 15000 });
  await click(page, 'search-btn');
  await page.locator(tid('result-card')).first().waitFor({ timeout: 30000 });
  const count = await text(page, 'result-count');
  await page.locator(tid('result-card')).first().click();
  await page.locator(tid('continue-btn')).waitFor();
  return count;
}
async function fillTravellers(page, values) {
  await page.locator(tid('to-payment')).waitFor({ timeout: 15000 });
  for (const [id, v] of Object.entries(values)) {
    const loc = page.locator(tid(id));
    if (await loc.count()) await loc.first().fill(String(v));
  }
}
async function payAndConfirm(page, method) {
  await page.locator(tid('pay-total')).waitFor({ timeout: 20000 });
  const quoted = num(await text(page, 'pay-total'));
  const summary = await page.locator(tid('pay-summary')).innerText();
  await click(page, 'pm-' + method);
  await click(page, 'pay-btn');
  await page.locator(tid('done-status')).waitFor({ timeout: 30000 });
  await page.getByText('Booking confirmed').first().waitFor({ timeout: 15000 });
  const paid = num(await text(page, 'done-paid'));
  if (Math.abs(paid - quoted) > 0.01) throw new Error(`paid ${paid} != quoted ${quoted}`);
  if (/markup|margin|convenience fee|service charge/i.test(summary)) throw new Error('summary shows our fee as its own line: ' + summary);
  return { quoted, paid, ref: await text(page, 'done-ref'), status: await text(page, 'done-status'), summary: summary.replace(/\s+/g, ' ') };
}

(async () => {
  await run('guest flight: calendar, travellers sheet, sort/filter, promo code, UPI', async (page) => {
    await open(page);
    // EXPECT_BRAND="Acme Travel": a white-label build shows only the partner's brand.
    if (process.env.EXPECT_BRAND) {
      await page.waitForTimeout(800);
      const name = await text(page, 'brand-name').catch(() => null);
      const logo = await page.locator(tid('brand-logo')).count();
      if (name !== process.env.EXPECT_BRAND && !logo) throw new Error('home shows brand ' + name);
      if (/fyndmytrip/i.test(await page.locator('body').innerText())) throw new Error('FyndMyTrip shown in a partner app');
      if (/fyndmytrip/i.test(await page.title())) throw new Error('FyndMyTrip in the page title: ' + await page.title());
    }
    await shot(page, '01-home');
    await click(page, 'svc-flight');
    await page.locator(tid('search-btn')).waitFor();
    // airport sheet: pick BLR as destination
    await click(page, 'f-destination');
    await page.locator(tid('f-destination-search')).fill('BLR');
    await click(page, 'f-destination-opt-BLR');
    // calendar sheet: next month, 12th
    await click(page, 'f-departure_date');
    await page.locator(tid('cal-next')).waitFor();
    await shot(page, '03-calendar');
    await click(page, 'cal-next');
    const [mName, yr] = (await text(page, 'cal-month')).split(' ');
    const months = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    const target = new Date(+yr, months.indexOf(mName), 12);
    const iso = `${target.getFullYear()}-${String(target.getMonth() + 1).padStart(2, '0')}-12`;
    await click(page, `cal-day-${iso}`);
    // travellers & class sheet
    await click(page, 'f-pax');
    await click(page, 'f-adults-plus');
    await click(page, 'f-cabin_class-economy');
    await shot(page, '04-travellers-sheet');
    await click(page, 'pax-done');
    const pax = await text(page, 'pax-summary');
    if (!/2 Travellers/.test(pax)) throw new Error('pax summary ' + pax);
    await shot(page, '02-search');
    await click(page, 'search-btn');
    await page.locator(tid('result-card')).first().waitFor({ timeout: 30000 });
    const title = await text(page, 'results-title');
    if (!/DEL → BLR/.test(title)) throw new Error('results title ' + title);
    await shot(page, '05-results');
    // sort sheet
    await click(page, 'sort-btn');
    await page.locator(tid('sort-early')).waitFor();
    await shot(page, '06-sort-sheet');
    await click(page, 'sort-early');
    // filter sheet: non-stop
    await click(page, 'filter-btn');
    await page.locator(tid('flt-nonstop')).waitFor();
    await click(page, 'flt-nonstop');
    await shot(page, '07-filter-sheet');
    await click(page, 'filter-apply');
    const count = await text(page, 'result-count');
    // the date strip re-searches the next day
    await click(page, `date-${(() => { const t = new Date(target); t.setDate(13); return `${t.getFullYear()}-${String(t.getMonth() + 1).padStart(2, '0')}-13`; })()}`);
    await page.locator(tid('result-card')).first().waitFor({ timeout: 30000 });
    await page.locator(tid('result-card')).first().click();
    await page.locator(tid('continue-btn')).waitFor();
    await shot(page, '08-review');
    await click(page, 'continue-btn');
    await fillTravellers(page, { 'p0-first_name': 'Asha', 'p0-last_name': 'Raman', 'p1-first_name': 'Vikram', 'p1-last_name': 'Raman', 'c-email': 'asha.guest@example.com', 'c-phone': '+919800000001' });
    await shot(page, '09-travellers');
    await click(page, 'to-payment');
    await page.locator(tid('pay-total')).waitFor({ timeout: 20000 });
    const before = num(await text(page, 'pay-total'));
    await page.locator(tid('coupon-input')).fill('FLYFIRST10');
    await click(page, 'coupon-apply');
    await page.locator(tid('coupon-applied')).waitFor({ timeout: 15000 });
    const after = num(await text(page, 'pay-total'));
    if (!(after < before)) throw new Error(`promo code did not lower the total: ${before} -> ${after}`);
    await click(page, 'pm-upi');
    await shot(page, '10-payment');
    const r = await payAndConfirm(page, 'upi');
    await shot(page, '11-confirmed');
    if (!/Base Fare/.test(r.summary)) throw new Error('no Base Fare line');
    // a guest is never signed in: My Trips asks to sign in; the search is in Recent
    await page.goto(APP + '/');
    await page.locator(tid('recent-card')).first().waitFor({ timeout: 10000 });
    const recent = await page.locator(tid('recent-card')).first().innerText();
    await page.goto(APP + '/trips');
    await page.locator(tid('trips-login')).waitFor({ timeout: 10000 });
    return { pax, count, before, after, recent: recent.replace(/\s+/g, ' '), ...r };
  });

  await run('guest bus booking with seat choice', async (page) => {
    await open(page);
    await searchAndPick(page, 'bus');
    await page.locator(tid('seat-free')).first().waitFor({ timeout: 20000 });
    await page.locator(tid('seat-free')).first().click();
    const seats = await text(page, 'seat-note');
    await shot(page, '12-bus-seats');
    await click(page, 'continue-btn');
    await fillTravellers(page, { 'p0-name': 'Ravi Kumar', 'p0-age': '34', 'c-email': 'ravi.guest@example.com' });
    await click(page, 'to-payment');
    return { seats, ...(await payAndConfirm(page, 'credit_card')) };
  });

  await run('cab needs an account for guests', async (page) => {
    await open(page);
    await searchAndPick(page, 'cab');
    await click(page, 'continue-btn');
    await page.getByText('Sign in to continue').waitFor({ timeout: 10000 });
    await fillTravellers(page, { 'p0-name': 'Guest Person', 'p0-age': '40', 'c-email': 'g@example.com' });
    await click(page, 'to-payment');
    await page.locator(tid('toast')).waitFor({ timeout: 5000 });
    return { toast: await text(page, 'toast') };
  });

  await run('customer hotel booking with wallet, then cancel in My Trips', async (page) => {
    await signIn(page);
    await shot(page, '13-home-signed-in');
    await searchAndPick(page, 'hotel');
    await click(page, 'continue-btn');
    await page.locator(tid('booking-as')).waitFor();
    await fillTravellers(page, { 'p0-age': '35', 'p1-name': 'Second Guest', 'p1-age': '33' });
    await click(page, 'to-payment');
    const r = await payAndConfirm(page, 'fmt_wallet');
    await page.locator(tid('dl-invoice')).waitFor({ timeout: 10000 });
    await page.goto(APP + '/trips');
    await page.locator(tid('trip-row')).first().waitFor({ timeout: 20000 });
    await shot(page, '14-my-trips');
    await page.locator(tid('trip-row')).first().click();
    const tripRef = await text(page, 'trip-ref');
    if (tripRef !== r.ref) throw new Error(`newest trip ${tripRef} is not ${r.ref}`);
    await shot(page, '15-trip');
    await click(page, 'trip-cancel');
    await page.locator(tid('cancel-quote')).waitFor({ timeout: 15000 });
    const refund = await page.locator(tid('refund-amt')).count() ? await text(page, 'refund-amt') : '';
    await click(page, 'cancel-confirm');
    await page.getByText(/^Cancelled$|Refund in progress|Refunded/).first().waitFor({ timeout: 20000 });
    // the refund shows in the wallet statement
    await page.goto(APP + '/wallet');
    await page.locator(tid('wallet-balance')).waitFor({ timeout: 15000 });
    await page.locator(tid('wallet-row')).first().waitFor({ timeout: 15000 });
    await shot(page, '16-wallet');
    // notifications list the booking
    await page.goto(APP + '/notifications');
    await page.locator(tid('note')).first().waitFor({ timeout: 15000 });
    const notes = await page.locator(tid('note')).count();
    await shot(page, '17-notifications');
    return { ...r, refund, notes, balance: await (async () => { await page.goto(APP + '/wallet'); await page.locator(tid('wallet-balance')).waitFor(); return text(page, 'wallet-balance'); })() };
  });

  await run('customer holiday package, pay later from My Trips', async (page) => {
    await signIn(page);
    await searchAndPick(page, 'holiday');
    await click(page, 'continue-btn');
    await fillTravellers(page, { 'p1-name': 'Partner Traveller' });
    await click(page, 'to-payment');
    await page.locator(tid('pay-total')).waitFor({ timeout: 20000 });
    const quoted = num(await text(page, 'pay-total'));
    await page.goto(APP + '/trips');
    await page.locator(tid('trip-row')).first().waitFor({ timeout: 20000 });
    await page.locator(tid('trip-row')).first().click();
    await click(page, 'trip-pay');
    const r = await payAndConfirm(page, 'netbanking');
    if (Math.abs(r.paid - quoted) > 0.01) throw new Error('paid differs from first quote');
    return r;
  });

  await run('offers tab lists live promo codes', async (page) => {
    await open(page);
    await click(page, 'tab-offers');
    await page.locator(tid('offer-card')).first().waitFor({ timeout: 15000 });
    await shot(page, '18-offers');
    return { codes: await page.locator(tid('offer-code')).allInnerTexts() };
  });

  await run('currency switch to USD', async (page) => {
    await open(page);
    await click(page, 'tab-account');
    await click(page, 'acct-currency');
    await page.locator(tid('cur-USD')).waitFor();
    await shot(page, '19-currency-sheet');
    await click(page, 'cur-USD');
    await click(page, 'tab-home');
    await click(page, 'svc-flight');
    await click(page, 'search-btn');
    await page.locator(tid('result-card')).first().waitFor({ timeout: 30000 });
    const card = await page.locator(tid('result-card')).first().innerText();
    if (!card.includes('$')) throw new Error('price not in USD: ' + card);
    return { sample: card.split('\n').find((l) => l.includes('$')) };
  });

  await run('sign in, account and sign out', async (page) => {
    await page.goto(APP + '/login');
    await page.locator(tid('a-email')).waitFor();
    await shot(page, '20-login');
    await signIn(page);
    await page.goto(APP + '/account');
    const name = await text(page, 'acct-name');
    await page.locator(tid('acct-wallet')).waitFor({ timeout: 10000 });
    await shot(page, '21-account');
    await click(page, 'acct-logout');
    await page.locator(tid('acct-login')).waitFor({ timeout: 10000 });
    return { name };
  });

  // Each app only accepts its own brand's accounts (OTHER_BRAND_EMAILS: comma list).
  await run('accounts of another brand cannot sign in', async (page) => {
    const refused = [];
    for (const email of (process.env.OTHER_BRAND_EMAILS || 'customer@acmetravel.fyndmytrip.com,agent@acmetravel.fyndmytrip.com').split(',')) {
      await page.goto(APP + '/login' + (email.startsWith('agent') ? '?who=partner' : ''));
      await page.locator(tid('a-email')).fill(email);
      await page.locator(tid('a-password')).fill('password');
      await click(page, 'a-submit');
      await page.getByText('These credentials do not match our records.').first().waitFor({ timeout: 15000 });
      if (!new URL(page.url()).pathname.includes('login')) throw new Error(email + ' was signed in');
      const token = await page.evaluate(() => Object.keys(localStorage).filter((k) => /token/i.test(k) && localStorage.getItem(k)).length);
      if (token) throw new Error(email + ' got a session');
      refused.push(email);
    }
    await shot(page, '21b-other-brand-refused');
    return { refused };
  });

  await run('partner (agent) books for a customer from wallet', async (page) => {
    await page.goto(APP + '/login?who=partner');
    await page.locator(tid('a-email')).waitFor();
    await shot(page, '22-partner-login');
    await page.locator(tid('a-email')).fill(AGENT);
    await page.locator(tid('a-password')).fill('password');
    await click(page, 'a-submit');
    await page.locator(tid('partner-wallet')).waitFor({ timeout: 20000 });
    await page.locator(tid('partner-count')).waitFor({ timeout: 20000 });
    const walletBefore = await text(page, 'partner-wallet');
    await shot(page, '23-partner-dashboard');
    await click(page, 'quick-flight');
    await page.locator(tid('search-btn')).waitFor({ timeout: 20000 });
    await click(page, 'search-btn');
    await page.locator(tid('result-card')).first().waitFor({ timeout: 30000 });
    await page.locator(tid('result-card')).first().click();
    await click(page, 'continue-btn');
    await page.locator(tid('booking-as')).waitFor();
    const email = await page.locator(tid('c-email')).inputValue();
    if (email) throw new Error('customer email should start empty for a partner, got ' + email);
    await fillTravellers(page, { 'p0-first_name': 'Meena', 'p0-last_name': 'Iyer', 'c-email': 'meena.customer@example.com' });
    await click(page, 'to-payment');
    await page.locator(tid('pay-total')).waitFor({ timeout: 20000 });
    const r = await payAndConfirm(page, 'fmt_wallet');
    await page.getByText('Ticket without fare').waitFor({ timeout: 10000 });
    await shot(page, '24-partner-confirmed');
    await page.goto(APP + '/trips');
    await page.locator(tid('trips-search')).fill(r.ref);
    await page.locator(tid('trips-search')).press('Enter');
    await page.waitForTimeout(1500);
    await page.locator(tid('trip-row')).first().waitFor({ timeout: 20000 });
    const rows = await page.locator(tid('trip-row')).count();
    await shot(page, '25-partner-bookings');
    await page.goto(APP + '/partner');
    await page.locator(tid('partner-recent')).first().waitFor({ timeout: 20000 });
    await page.waitForTimeout(1000);
    const walletAfter = await text(page, 'partner-wallet');
    if (num(walletAfter) >= num(walletBefore)) throw new Error(`wallet not charged: ${walletBefore} -> ${walletAfter}`);
    // partners see Dashboard + Bookings, not the customer Offers tab
    if (await page.locator(tid('tab-offers')).count()) throw new Error('partner sees Offers tab');
    return { ...r, rows, walletBefore, walletAfter, count: await text(page, 'partner-count') };
  });

  await run('customer login does not show the Dashboard tab', async (page) => {
    await signIn(page);
    await page.goto(APP + '/account');
    await page.locator(tid('acct-name')).waitFor();
    const partnerTab = await page.locator(tid('tab-partner')).count();
    if (partnerTab) throw new Error('customer sees Partner dashboard tab');
    return { partnerTab };
  });

  await run('only services switched on for the account are shown', async (page) => {
    await page.route('**/api/account/services', (r) => r.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: { account: null, services: ['flight', 'hotel'], inventories: [] } }) }));
    await open(page);
    await page.locator(tid('svc-hotel')).waitFor({ timeout: 15000 });
    await page.waitForTimeout(500);
    const bus = await page.locator(tid('svc-bus')).count();
    const visa = await page.locator(tid('svc-visa')).count();
    if (bus || visa) throw new Error('switched-off services still shown');
    return { shown: ['flight', 'hotel'] };
  });

  // A customer brought over from the old app (php artisan customers:import)
  // has no password here yet: Forgot password -> emailed code -> new
  // password -> signed in, all inside the app. Needs BACKEND_DIR and E2E_DB
  // (as in the README) and MAIL_MAILER=log on the API, to read the code.
  if (process.env.BACKEND_DIR && process.env.E2E_DB) await run('customer from the old app sets a password with the emailed code', async (page) => {
    const { execFileSync } = require('child_process');
    const email = `oldapp${Date.now()}@example.test`;
    const csv = path.join(OUT, 'old_app_customers.csv');
    fs.writeFileSync(csv, `email,name,phone\n${email},Old App User,\n`);
    const env = { ...process.env, DB_CONNECTION: 'sqlite', DB_DATABASE: process.env.E2E_DB };
    const out = execFileSync('php', ['artisan', 'customers:import', csv], { cwd: process.env.BACKEND_DIR, env }).toString();
    if (!/Created 1 customers/.test(out)) throw new Error('import: ' + out);
    const log = path.join(process.env.BACKEND_DIR, 'storage/logs/laravel.log');
    const before = fs.existsSync(log) ? fs.statSync(log).size : 0;

    await page.goto(APP + '/login');
    await page.locator(tid('a-email')).waitFor();
    // The note for people from the old app shows when store/existing-listing.json names the old app.
    const L = JSON.parse(fs.readFileSync(path.join(__dirname, '..', 'store', 'existing-listing.json'), 'utf8'));
    const wantNote = !!((L.android || {}).package || (L.ios || {}).bundleId);
    const note = (await page.locator(tid('old-app-note')).count()) > 0;
    if (note !== wantNote) throw new Error(`old-app note shown=${note}, expected ${wantNote}`);
    if (note) {
      // People from the old app start fresh: the note's link opens Create account.
      await click(page, 'old-app-register');
      await page.locator(tid('a-name')).waitFor({ timeout: 5000 });
      await page.goto(APP + '/login');
      await page.locator(tid('a-email')).waitFor();
    }
    await click(page, 'a-forgot');
    await page.locator(tid('a-email')).fill(email);
    await click(page, 'a-submit');
    await page.locator(tid('a-reset-code')).waitFor({ timeout: 15000 });
    let code = null;
    for (let i = 0; i < 20 && !code; i++) {
      await page.waitForTimeout(300);
      const m = fs.existsSync(log) && fs.readFileSync(log).subarray(before).toString().match(/password reset code is: ([A-Za-z0-9]{8})/);
      code = m && m[1];
    }
    if (!code) throw new Error('no reset code in the API log (MAIL_MAILER=log?)');
    await page.locator(tid('a-reset-code')).fill(code.toLowerCase()); // typed in lower case still works
    await page.locator(tid('a-password')).fill('newpass123');
    await page.screenshot({ path: path.join(OUT, 'reset-code.png') });
    await click(page, 'a-submit');
    await page.waitForURL((u) => !u.pathname.includes('login'), { timeout: 15000 });
    await page.goto(APP + '/account');
    await page.locator(tid('acct-name')).waitFor({ timeout: 15000 });
    const name = await page.locator(tid('acct-name')).innerText();
    if (!/Old App User/.test(name)) throw new Error('signed in as ' + name);
    return { email, signedInAs: name, oldAppNote: note };
  });

  fs.writeFileSync(path.join(OUT, 'app_results.json'), JSON.stringify(results, null, 2));
  const bad = results.filter((r) => !r.ok);
  console.log(`\n${results.length - bad.length}/${results.length} passed`);
  process.exit(bad.length ? 1 : 0);
})();
