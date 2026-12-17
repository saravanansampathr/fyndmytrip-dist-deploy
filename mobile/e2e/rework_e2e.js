// Screen-by-screen rework checks (Dec 2026): sign-in options, round-trip
// flights with a child and an infant, hotel room choice, Manage trip, agent
// top-up and wallet labels. Same set-up as app_e2e.js:
//   APP_URL=http://127.0.0.1:8040 API_URL=http://127.0.0.1:8010/api node e2e/rework_e2e.js
const { chromium, devices } = require('playwright');
const fs = require('fs');
const path = require('path');

const APP = process.env.APP_URL || 'http://127.0.0.1:8040';
const API = process.env.API_URL || 'http://127.0.0.1:8010/api';
const OUT = process.env.RESULTS_DIR || path.join(__dirname, 'results');
fs.mkdirSync(OUT, { recursive: true });
const tid = (id) => `[data-testid="${id}"]`;
const results = [];

async function run(name, fn) {
  if (process.env.ONLY && !name.includes(process.env.ONLY)) return;
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ ...devices['Pixel 7'], deviceScaleFactor: Number(process.env.SHOT_SCALE || 1), locale: 'en-IN', timezoneId: 'Asia/Kolkata' });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));
  try {
    const info = await fn(page, ctx);
    if (errors.length) throw new Error('page errors: ' + errors.join(' | '));
    results.push({ name, ok: true }); console.log('PASS', name, info ? JSON.stringify(info) : '');
  } catch (e) {
    await page.screenshot({ path: path.join(OUT, `fail-rw-${name.replace(/\W+/g, '-')}.png`) }).catch(() => {});
    results.push({ name, ok: false }); console.log('FAIL', name, e.message);
  }
  await browser.close();
}
const shot = async (page, n) => { await page.waitForTimeout(400); await page.screenshot({ path: path.join(OUT, n + '.png') }); };
const click = (page, id) => page.locator(tid(id) + ':visible').first().click();
const text = async (page, id) => (await page.locator(tid(id) + ':visible').first().innerText()).trim();
const num = (s) => Number(String(s).replace(/[^0-9.]/g, ''));
const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const shift = (d, y = 0, m = 0, dd = 0) => { const t = new Date(d); t.setFullYear(t.getFullYear() + y); t.setMonth(t.getMonth() + m); t.setDate(t.getDate() + dd); return t; };
async function apiLogin(email) {
  const r = await fetch(API + '/auth/login', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ email, password: 'password' }) });
  return r.json();
}
async function signIn(page, email, who) {
  await page.goto(APP + '/login');
  if (who) await click(page, `auth-who-${who}`).catch(() => {});
  await page.locator(tid('a-email')).fill(email);
  await page.locator(tid('a-password')).fill('password');
  await click(page, 'a-submit');
  await page.waitForURL((u) => !u.pathname.includes('login'), { timeout: 15000 });
}
async function calPick(page, field, d) {
  await click(page, field);
  await page.locator(tid('cal-month') + ':visible').first().waitFor();
  const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
  for (let i = 0; i < 14; i++) {
    const [mn, yr] = (await text(page, 'cal-month')).split(' ');
    if (+yr === d.getFullYear() && MONTHS.indexOf(mn) === d.getMonth()) break;
    await click(page, 'cal-next');
  }
  await click(page, `cal-day-${iso(d)}`);
}

(async () => {
  await run('sign-in screen: password eye, one-time code, terms, agent sign-up', async (page, ctx) => {
    // The one-time code API is mocked: request answers like the real one;
    // verify returns a real sign-in for the demo customer.
    const real = await apiLogin('customer@fyndmytrip.com');
    let sent = null;
    await ctx.route(/\/api\/auth\/otp\/request/, (r) => { sent = JSON.parse(r.request().postData() || '{}'); r.fulfill({ status: 200, contentType: 'application/json', headers: { 'access-control-allow-origin': '*' }, body: JSON.stringify({ message: 'We sent a 6-digit code.', resend_after: 30 }) }); });
    await ctx.route(/\/api\/auth\/otp\/verify/, (r) => {
      const b = JSON.parse(r.request().postData() || '{}');
      if (b.code !== '123456') return r.fulfill({ status: 422, contentType: 'application/json', headers: { 'access-control-allow-origin': '*' }, body: JSON.stringify({ message: 'That code is wrong or has expired.' }) });
      r.fulfill({ status: 200, contentType: 'application/json', headers: { 'access-control-allow-origin': '*' }, body: JSON.stringify(real) });
    });
    await page.goto(APP + '/login');
    await page.locator(tid('a-password')).fill('secret-pass');
    const typeBefore = await page.locator(tid('a-password')).getAttribute('type');
    await click(page, 'a-password-eye');
    const typeAfter = await page.locator(tid('a-password')).getAttribute('type');
    if (typeBefore !== 'password' || (typeAfter && typeAfter !== 'text')) throw new Error(`eye toggle ${typeBefore} -> ${typeAfter}`);
    await shot(page, 'rw-01-login');
    await click(page, 'a-use-otp');
    if (await page.locator(tid('a-password')).count()) throw new Error('password box still shown for one-time code');
    await page.locator(tid('a-otp-login')).fill('customer@fyndmytrip.com');
    await click(page, 'a-submit');
    await page.locator(tid('a-otp-code')).waitFor({ timeout: 10000 });
    if (sent?.login !== 'customer@fyndmytrip.com') throw new Error('otp request body ' + JSON.stringify(sent));
    const resend = await text(page, 'a-otp-resend');
    if (!/new code in \d+s/.test(resend)) throw new Error('resend label ' + resend);
    await shot(page, 'rw-02-login-otp');
    await page.locator(tid('a-otp-code')).fill('000000');
    await click(page, 'a-submit');
    await page.getByText('That code is wrong or has expired.').first().waitFor({ timeout: 10000 });
    await page.locator(tid('a-otp-code')).fill('123456');
    await click(page, 'a-submit');
    await page.waitForURL((u) => !u.pathname.includes('login'), { timeout: 15000 });
    // sign-up shows terms and the agent link
    await page.goto(APP + '/login');
    await page.getByText('Create account').first().click();
    await page.locator(tid('a-terms')).waitFor();
    await page.locator(tid('agent-register-link')).waitFor();
    await click(page, 'agent-register-link');
    await page.locator(tid('become-partner')).waitFor({ timeout: 5000 });
    await shot(page, 'rw-03-partner-login');
    return { otp: 'ok', resend };
  });

  await run('round-trip flight with a child and an infant, end to end', async (page) => {
    const dep = shift(new Date(), 0, 1, 0); dep.setDate(12);
    const ret = shift(dep, 0, 0, 3);
    await page.goto(APP + '/');
    await click(page, 'svc-flight');
    await page.locator(tid('search-btn')).waitFor();
    await click(page, 'trip-type-round_trip');
    await calPick(page, 'f-departure_date', dep);
    // the round-trip tile opens the calendar for the return date
    if (!(await page.locator(tid('cal-month') + ':visible').count())) await click(page, 'f-return_date');
    await calPick(page, 'f-return_date', ret).catch(async () => { await click(page, `cal-day-${iso(ret)}`); });
    await click(page, 'f-pax');
    await click(page, 'f-children-plus');
    await click(page, 'f-infants-plus');
    await shot(page, 'rw-04-pax-sheet');
    await click(page, 'pax-done');
    const pax = await text(page, 'pax-summary');
    if (!/3 Travellers/.test(pax)) throw new Error('pax ' + pax);
    await shot(page, 'rw-05-round-search');
    await click(page, 'search-btn');
    await page.locator(tid('leg-bar')).waitFor({ timeout: 30000 });
    const title = await text(page, 'results-title');
    if (!/⇄/.test(title)) throw new Error('title ' + title);
    await shot(page, 'rw-06-onward');
    await page.locator(tid('result-card')).first().click();
    await page.waitForTimeout(500);
    const legText = await text(page, 'leg-bar');
    await page.locator(tid('card-round-total')).first().waitFor({ timeout: 10000 });
    await shot(page, 'rw-07-return');
    await page.locator(tid('result-card')).first().click();
    await page.locator(tid('continue-btn')).waitFor({ timeout: 15000 });
    await page.locator(tid('leg-onward')).waitFor(); await page.locator(tid('leg-return')).waitFor();
    const review = (await page.locator('body').innerText()).replace(/\s+/g, ' ');
    if (!/1 adult, 1 child, 1 infant/i.test(review)) throw new Error('fare line missing pax mix');
    await shot(page, 'rw-08-review');
    await click(page, 'continue-btn');
    await page.locator(tid('to-payment')).waitFor({ timeout: 15000 });
    const heads = [];
    for (let i = 0; i < 3; i++) heads.push((await text(page, `p${i}-heading`)).split('\n')[0]);
    if (heads.join('|') !== 'Adult 1 (lead)|Child 1|Infant 1') throw new Error('headings ' + heads.join('|'));
    const fill = async (id, v) => page.locator(tid(id)).first().fill(v);
    await fill('p0-first_name', 'Meera'); await fill('p0-last_name', 'Iyer');
    await fill('p1-first_name', 'Arjun'); await fill('p1-last_name', 'Iyer');
    await fill('p2-first_name', 'Diya'); await fill('p2-last_name', 'Iyer');
    await fill('c-email', 'meera.guest@example.com');
    // child too young: blocked with the age rule
    await fill('p1-dob', iso(shift(dep, -1)));
    await fill('p2-dob', iso(shift(dep, 0, -8)));
    await click(page, 'to-payment');
    await page.getByText(/Child 1: A child must be at least 2/).first().waitFor({ timeout: 8000 });
    await fill('p1-dob', iso(shift(dep, -7)));
    await shot(page, 'rw-09-travellers');
    await click(page, 'to-payment');
    await page.locator(tid('pay-total')).waitFor({ timeout: 20000 });
    const quoted = num(await text(page, 'pay-total'));
    await click(page, 'pm-upi');
    await click(page, 'pay-btn');
    await page.locator(tid('done-ref')).waitFor({ timeout: 30000 });
    const ref = await text(page, 'done-ref');
    const paid = num(await text(page, 'done-paid'));
    if (Math.abs(paid - quoted) > 0.01) throw new Error(`paid ${paid} != ${quoted}`);
    return { pax, title, legText: legText.replace(/\s+/g, ' '), heads, quoted, ref };
  });

  await run('hotel: one card per hotel, choose a room', async (page) => {
    await page.goto(APP + '/');
    await click(page, 'svc-hotel');
    await page.locator(tid('search-btn')).waitFor();
    await click(page, 'search-btn');
    await page.locator(tid('result-card')).first().waitFor({ timeout: 30000 });
    const names = await page.locator(tid('result-card')).evaluateAll((els) => els.map((e) => e.innerText.split('\n').map((l) => l.trim()).find((l) => l.length > 3)));
    const dup = names.filter((n, i) => names.indexOf(n) !== i);
    if (dup.length) throw new Error('same hotel twice: ' + dup.join(', '));
    await shot(page, 'rw-10-hotels');
    await page.locator(tid('result-card')).first().click();
    await page.locator(tid('continue-btn')).waitFor({ timeout: 15000 });
    const rooms = await page.locator(tid('room-opt')).count();
    if (rooms > 1) { await page.locator(tid('room-opt')).nth(1).click(); await page.waitForTimeout(300); }
    await shot(page, 'rw-11-room-choice');
    return { hotels: names.length, rooms };
  });

  await run('customer Manage trip: itinerary, travellers, change request', async (page) => {
    await signIn(page, 'customer@fyndmytrip.com');
    // book a one-way flight with wallet so there is a confirmed flight trip
    await page.goto(APP + '/');
    await click(page, 'svc-flight');
    await click(page, 'search-btn');
    await page.locator(tid('result-card')).first().waitFor({ timeout: 30000 });
    await page.locator(tid('result-card')).first().click();
    await click(page, 'continue-btn');
    await page.locator(tid('to-payment')).waitFor({ timeout: 15000 });
    await page.locator(tid('p0-last_name')).fill('Customer');
    await click(page, 'to-payment');
    await page.locator(tid('pay-total')).waitFor({ timeout: 20000 });
    await click(page, 'pm-fmt_wallet');
    await click(page, 'pay-btn');
    await page.locator(tid('done-ref')).waitFor({ timeout: 30000 });
    const ref = await text(page, 'done-ref');
    await page.goto(APP + '/trips');
    await page.locator(tid('trip-row')).first().waitFor({ timeout: 15000 });
    const row = (await page.locator(tid('trip-row')).first().innerText()).replace(/\s+/g, ' ');
    if (/Flight booking/.test(row)) throw new Error('row still says Flight booking: ' + row);
    await page.locator(tid('trip-row')).first().click();
    await page.locator(tid('trip-flights')).waitFor({ timeout: 15000 });
    await page.locator(tid('trip-travellers')).waitFor();
    await shot(page, 'rw-12-trip');
    await click(page, 'chg-date_change');
    await page.locator(tid('chg-date')).fill(iso(shift(new Date(), 0, 1, 5)));
    await page.locator(tid('chg-details')).fill('Please move this flight by a few days.');
    await click(page, 'chg-send');
    await page.locator(tid('trip-request')).first().waitFor({ timeout: 10000 });
    await shot(page, 'rw-13-trip-request');
    return { ref, row, request: (await text(page, 'trip-request')).replace(/\s+/g, ' ') };
  });

  await run('agent: 9 service tiles, add money request, wallet shows booking IDs', async (page) => {
    await signIn(page, 'agent@fyndmytrip.com', 'partner');
    await page.goto(APP + '/partner');
    await page.locator(tid('partner-topup')).waitFor({ timeout: 20000 });
    const tiles = await page.locator('[data-testid^="quick-"]').count();
    if (tiles !== 9) throw new Error('service tiles ' + tiles);
    await shot(page, 'rw-14-partner');
    await click(page, 'partner-topup');
    await page.locator(tid('tu-amount')).waitFor({ timeout: 10000 });
    await click(page, 'tu-quick-25000');
    await page.locator(tid('tu-ref')).fill('UTR' + Date.now());
    await page.locator(tid('tu-date')).fill(iso(new Date()));
    await click(page, 'tu-submit');
    await page.locator(tid('tu-row')).first().waitFor({ timeout: 10000 });
    const row = (await text(page, 'tu-row')).replace(/\s+/g, ' ');
    if (!/25,000/.test(row) || !/Being checked/.test(row)) throw new Error('top-up row ' + row);
    await shot(page, 'rw-15-topup');
    await page.goto(APP + '/wallet');
    await page.locator(tid('wallet-topup')).waitFor({ timeout: 15000 });
    const body = await page.locator('body').innerText();
    if (/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-/.test(body)) throw new Error('wallet still shows a UUID');
    await shot(page, 'rw-16-wallet');
    return { tiles, row };
  });

  const bad = results.filter((r) => !r.ok).length;
  console.log(`${results.length - bad}/${results.length} passed`);
  process.exit(bad ? 1 : 0);
})();
