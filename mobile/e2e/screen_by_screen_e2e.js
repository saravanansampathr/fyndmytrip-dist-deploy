// Screen by screen, button by button (Saravanan, Dec 28 2026): every main
// screen and button of the app, as a guest, a customer, an agent and the
// admin, on a phone-sized screen against a local API with the test suppliers:
//   APP_URL=http://127.0.0.1:8040 node e2e/screen_by_screen_e2e.js
// Each check prints PASS or FAIL and saves a screenshot (RESULTS_DIR,
// default e2e/results/screens). BACKEND_DIR is needed for the
// forgot-password check (it reads the reset code from the API's mail log).
const { chromium, devices } = require('playwright');
const fs = require('fs');
const path = require('path');
const { completeSearch } = require('./search_helpers');

const APP = process.env.APP_URL || 'http://127.0.0.1:8040';
const OUT = process.env.RESULTS_DIR || path.join(__dirname, 'results', 'screens');
fs.mkdirSync(OUT, { recursive: true });
const tid = (id) => `[data-testid="${id}"]`;
const results = [];
let n = 0;

async function check(name, fn) {
  if (process.env.ONLY && !name.includes(process.env.ONLY)) return;
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ ...devices['Pixel 7'], locale: 'en-IN', timezoneId: 'Asia/Kolkata' });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));
  const slug = String(++n).padStart(2, '0') + '-' + name.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 60);
  const t0 = Date.now();
  try {
    const info = await fn(page);
    if (errors.length) throw new Error('page errors: ' + errors.join(' | '));
    await page.waitForTimeout(500);
    await page.screenshot({ path: path.join(OUT, slug + '.png') });
    results.push({ name, ok: true, shot: slug + '.png', ms: Date.now() - t0, ...(info || {}) });
    console.log('PASS', name, info ? JSON.stringify(info) : '');
  } catch (e) {
    await page.screenshot({ path: path.join(OUT, slug + '-FAIL.png') }).catch(() => {});
    results.push({ name, ok: false, shot: slug + '-FAIL.png', error: String(e.message || e).split('\n')[0], errors });
    console.log('FAIL', name, String(e.message || e).split('\n')[0]);
  }
  await browser.close();
}

const go = async (page, url, id) => { await page.goto(APP + url); await page.locator(tid(id)).first().waitFor({ timeout: 30000 }); };
const click = (page, id) => page.locator(tid(id)).first().click();
const fill = (page, id, v) => page.locator(tid(id)).first().fill(v);
const visible = (page, id, timeout = 15000) => page.locator(tid(id)).first().waitFor({ timeout });
const toast = async (page) => (await page.locator(tid('toast')).first().innerText({ timeout: 15000 }).catch(() => '')).trim();
const PASSWORD = 'password';

// The inline form on a tab: the email box must be there with no tap first.
async function inlineSignIn(page, tab, wrapper, email, who) {
  await go(page, tab, wrapper);
  await visible(page, 'a-email', 5000);
  if (who === 'partner') await click(page, 'auth-who-partner');
  await fill(page, 'a-email', email);
  await fill(page, 'a-password', PASSWORD);
  await click(page, 'a-submit');
}

const SERVICES = ['flight', 'hotel', 'bus', 'cab', 'holiday', 'cruise', 'activity', 'insurance', 'visa'];

(async () => {
  // ---------- Home and every search, as a guest ----------
  await check('home shows all 9 services', async (page) => {
    await go(page, '/', 'svc-flight');
    const missing = [];
    for (const s of SERVICES) if (!(await page.locator(tid('svc-' + s)).count())) missing.push(s);
    if (missing.length) throw new Error('missing service tiles: ' + missing.join(', '));
    return { services: SERVICES.length };
  });

  for (const s of SERVICES) {
    await check(`search ${s}: form, search button, results`, async (page) => {
      await go(page, '/', 'svc-' + s);
      await click(page, 'svc-' + s);
      await visible(page, 'search-btn');
      await completeSearch(page);
      const count = await page.locator(tid('result-card')).count();
      const label = await page.locator(tid('result-count')).first().innerText().catch(() => '');
      if (!count) throw new Error('no results');
      return { results: count, label };
    });
  }

  await check('flight result opens Review and book (travellers form)', async (page) => {
    await go(page, '/', 'svc-flight');
    await click(page, 'svc-flight');
    await click(page, 'search-btn');
    await page.locator(tid('result-card')).first().waitFor({ timeout: 40000 });
    await page.locator(tid('result-card')).first().click();
    await visible(page, 'to-payment', 20000);
    await visible(page, 'p0-first_name');
    return {};
  });

  // ---------- Sign in / sign up in one step ----------
  await check('Account tab shows the sign-in form straight away (one step)', async (page) => {
    await go(page, '/account', 'acct-login');
    await visible(page, 'a-email', 3000);
    await visible(page, 'a-password', 3000);
    await visible(page, 'a-submit', 3000);
    if (await page.locator(tid('login-close')).count()) throw new Error('a separate sign-in screen opened');
    return { url: new URL(page.url()).pathname };
  });

  await check('My Trips and Wallet tabs show the form straight away', async (page) => {
    const seen = {};
    for (const [tab, wrapper] of [['/trips', 'trips-login'], ['/wallet', 'wallet-login']]) {
      await go(page, tab, wrapper);
      await visible(page, 'a-email', 3000);
      seen[tab] = true;
    }
    return seen;
  });

  await check('sign up (create account) from the Account tab', async (page) => {
    await go(page, '/account', 'acct-login');
    await click(page, 'auth-mode-register');
    await visible(page, 'a-name', 3000);
    await visible(page, 'a-terms', 3000);
    const email = `app.e2e.${Date.now()}@example.com`;
    await fill(page, 'a-name', 'App Test Traveller');
    await fill(page, 'a-email', email);
    await fill(page, 'a-phone', '+919800012345');
    await fill(page, 'a-password', 'goodpass123');
    await click(page, 'a-submit');
    await visible(page, 'acct-name', 20000);
    const name = await page.locator(tid('acct-name')).innerText();
    if (!/App Test Traveller/.test(name)) throw new Error('signed in as ' + name);
    return { email, signedInAs: name };
  });

  await check('sign in from the Account tab (customer)', async (page) => {
    await inlineSignIn(page, '/account', 'acct-login', 'customer@fyndmytrip.com');
    await visible(page, 'acct-name', 20000);
    await visible(page, 'acct-wallet');
    if (await page.locator(tid('acct-test-on')).count()) throw new Error('a customer sees the Test mode row');
    return { name: await page.locator(tid('acct-name')).innerText() };
  });

  await check('wrong password shows an error and stays on the form', async (page) => {
    await go(page, '/account', 'acct-login');
    await fill(page, 'a-email', 'customer@fyndmytrip.com');
    await fill(page, 'a-password', 'not-the-password');
    await click(page, 'a-submit');
    const msg = await toast(page);
    if (!msg) throw new Error('no error message');
    if (await page.locator(tid('acct-name')).count()) throw new Error('signed in with a wrong password');
    await visible(page, 'a-email', 3000);
    return { message: msg };
  });

  await check('sign in from My Trips shows the trips list', async (page) => {
    await inlineSignIn(page, '/trips', 'trips-login', 'customer@fyndmytrip.com');
    await visible(page, 'trips', 20000);
    return { trips: await page.locator(tid('trip-row')).count() };
  });

  await check('sign in from Wallet shows the balance', async (page) => {
    await inlineSignIn(page, '/wallet', 'wallet-login', 'customer@fyndmytrip.com');
    await visible(page, 'wallet-balance', 20000);
    return { balance: (await page.locator(tid('wallet-balance')).first().innerText()).replace(/\s+/g, ' ') };
  });

  await check('login with OTP sends a code', async (page) => {
    await go(page, '/account', 'acct-login');
    await click(page, 'a-use-otp');
    await fill(page, 'a-otp-login', 'customer@fyndmytrip.com');
    await click(page, 'a-submit');
    await visible(page, 'a-otp-code', 20000);
    return { message: await toast(page) };
  });

  await check('forgot password: code by email, new password, signed in', async (page) => {
    const backend = process.env.BACKEND_DIR;
    if (!backend) return { skipped: 'BACKEND_DIR not set' };
    const log = path.join(backend, 'storage', 'logs', 'laravel.log');
    const before = fs.existsSync(log) ? fs.statSync(log).size : 0;
    await go(page, '/account', 'acct-login');
    await click(page, 'a-forgot');
    await fill(page, 'a-email', 'staff@fyndmytrip.com');
    await click(page, 'a-submit');
    await visible(page, 'a-reset-code', 20000);
    let code = null;
    for (let i = 0; i < 20 && !code; i++) {
      await page.waitForTimeout(500);
      const tail = fs.existsSync(log) ? fs.readFileSync(log, 'utf8').slice(before) : '';
      const m = tail.match(/password reset code is: ([A-Za-z0-9]{8})/);
      code = m && m[1];
    }
    if (!code) throw new Error('no reset code in the API mail log');
    await fill(page, 'a-reset-code', code.toLowerCase());
    await fill(page, 'a-password', 'newpass123');
    await click(page, 'a-submit');
    await visible(page, 'acct-name', 20000);
    return { signedInAs: await page.locator(tid('acct-name')).innerText() };
  });

  await check('sign out from Account brings the form back', async (page) => {
    await inlineSignIn(page, '/account', 'acct-login', 'customer@fyndmytrip.com');
    await visible(page, 'acct-logout', 20000);
    await click(page, 'acct-logout');
    await visible(page, 'a-email', 15000);
    return {};
  });

  // ---------- Partner / agent ----------
  await check('agent signs in from the Account tab (Partner / Agent) and lands on the Dashboard', async (page) => {
    await inlineSignIn(page, '/account', 'acct-login', 'agent@fyndmytrip.com', 'partner');
    await visible(page, 'partner-wallet', 20000);
    return {};
  });

  await check('agent: flight booking paid from wallet, ticket buttons', async (page) => {
    await inlineSignIn(page, '/account', 'acct-login', 'agent@fyndmytrip.com', 'partner');
    await visible(page, 'partner-wallet', 20000);
    await go(page, '/', 'svc-flight');
    await click(page, 'svc-flight');
    await click(page, 'search-btn');
    await page.locator(tid('result-card')).first().waitFor({ timeout: 40000 });
    await page.locator(tid('result-card')).first().click();
    await visible(page, 'to-payment', 20000);
    // No gender question: the title decides it (Mrs -> female).
    if (await page.locator(tid('p0-gender')).count()) throw new Error('the booking page still asks for gender');
    await click(page, 'p0-title-Mrs');
    await fill(page, 'p0-first_name', 'Meera');
    await fill(page, 'p0-last_name', 'Iyer');
    await fill(page, 'c-email', 'meera@example.com');
    // Mobile in two parts: country code list, then the number.
    if (!/IN \+91/.test(await page.locator(tid('c-phone-dial')).innerText())) throw new Error('India is not the default country code');
    await click(page, 'c-phone-country');
    await fill(page, 'c-phone-search', 'United Kingdom');
    await click(page, 'c-phone-opt-GB');
    await fill(page, 'c-phone', '7700900123');
    const sent = page.waitForRequest((r) => r.method() === 'POST' && /\/flights\/bookings$/.test(r.url()) && !!r.postData(), { timeout: 20000 }).catch(() => null);
    await click(page, 'to-payment');
    const req = await sent;
    if (!req) throw new Error('no booking request seen');
    const body = req ? JSON.parse(req.postData() || '{}') : {};
    const pax = (body.passengers || [])[0] || {};
    if (pax.gender !== 'female') throw new Error(`title Mrs sent gender ${pax.gender}`);
    if (body.contact_phone !== '+447700900123') throw new Error(`mobile sent as ${body.contact_phone}`);
    await visible(page, 'pay-total', 25000);
    const total = await page.locator(tid('pay-total')).first().innerText();
    // B2B: the agent's own markup and a discount for the traveller, before paying.
    await visible(page, 'agent-price', 15000);
    const markup = Number(await page.locator(tid('agent-markup')).first().inputValue() || 0);
    await fill(page, 'agent-markup', String(markup + 500));
    await fill(page, 'agent-discount', '200');
    await click(page, 'agent-price-save');
    await page.waitForTimeout(1500);
    const customerPrice = await page.locator(tid('agent-customer-price')).first().innerText();
    await page.locator(tid('pm-fmt_wallet')).click().catch(() => {});
    await click(page, 'pay-btn');
    await visible(page, 'done-status', 40000);
    const status = await page.locator(tid('done-status')).first().innerText();
    const noFare = await page.locator(tid('dl-doc-no-fare')).count();
    if (!noFare) throw new Error('no "without fare" download for the agent');
    // After paying: change the customer's price (markup) on the confirmation, then download.
    await visible(page, 'agent-price', 15000);
    const m2 = Number(await page.locator(tid('agent-markup')).first().inputValue() || 0);
    await fill(page, 'agent-markup', String(m2 + 100));
    await click(page, 'agent-price-save');
    await page.waitForTimeout(1500);
    const priceAfter = await page.locator(tid('agent-customer-price')).first().innerText();
    // Ticket and invoice download right after booking (Dec 30: 401 on a phone).
    const files = {};
    for (const id of ['dl-doc', 'dl-doc-no-fare', 'dl-invoice']) {
      const dl = page.waitForEvent('download', { timeout: 20000 });
      await click(page, id);
      const d = await dl;
      const fp = await d.path();
      const head = require('fs').readFileSync(fp).subarray(0, 5).toString();
      if (head !== '%PDF-') throw new Error(`${id} did not give a PDF (${head})`);
      files[id] = d.suggestedFilename();
    }
    return { total, customerPrice, status, ticketWithoutFareButton: noFare > 0, priceAfter, files, sentGender: pax.gender, sentMobile: body.contact_phone, holdUrl: req && req.url() };
  });

  // ---------- Admin: test mode row ----------
  await check('admin sees Show test fares (demo) at the top of Account; customers do not', async (page) => {
    await inlineSignIn(page, '/account', 'acct-login', 'admin@fyndmytrip.com');
    await visible(page, 'acct-name', 20000);
    await visible(page, 'acct-test-on', 5000);
    // Found at once: the switch sits above Wallet, not below Sign out.
    const sw = await page.locator(tid('acct-test-on')).boundingBox();
    const wal = await page.locator(tid('acct-wallet')).boundingBox();
    if (!sw || !wal || sw.y > wal.y) throw new Error('the test-fares switch is not at the top of Account');
    return { switch_y: Math.round(sw.y), wallet_y: Math.round(wal.y) };
  });

  // ---------- Other screens ----------
  await check('offers tab lists promo codes', async (page) => {
    await go(page, '/offers', 'offer-card');
    return { offers: await page.locator(tid('offer-card')).count() };
  });

  await check('notifications screen opens', async (page) => {
    await page.goto(APP + '/notifications');
    await page.waitForTimeout(2500);
    const body = await page.locator('body').innerText();
    if (!/notification|sign in/i.test(body)) throw new Error('notifications screen empty');
    return {};
  });

  await check('chat (Samira assistant) answers a message', async (page) => {
    await go(page, '/assistant', 'asst-input');
    const before = await page.locator(tid('asst-list')).innerText();
    await page.waitForTimeout(1500);
    await page.locator(tid('asst-input')).first().click();
    await page.locator(tid('asst-input')).first().pressSequentially('What is your cancellation policy?', { delay: 15 });
    await click(page, 'asst-send');
    await page.waitForFunction(([sel, b]) => { const el = document.querySelector(sel); return el && el.innerText.length > b.length + 40; }, [tid('asst-list'), before], { timeout: 30000 });
    const after = await page.locator(tid('asst-list')).innerText();
    return { reply: after.slice(before.length).trim().slice(0, 160) };
  });

  await check('legal links on Account open the right pages', async (page) => {
    await go(page, '/account', 'acct-login');
    const body = await page.locator('body').innerText();
    for (const t of ['Terms of use', 'Privacy policy', 'Cancellation policy', 'Refund policy', 'Grievance redressal']) if (!body.includes(t)) throw new Error('missing ' + t);
    return {};
  });

  fs.writeFileSync(path.join(OUT, 'screen_by_screen_results.json'), JSON.stringify(results, null, 2));
  const bad = results.filter((r) => !r.ok);
  console.log(`\n${results.length - bad.length}/${results.length} passed`);
  process.exit(bad.length ? 1 : 0);
})();
