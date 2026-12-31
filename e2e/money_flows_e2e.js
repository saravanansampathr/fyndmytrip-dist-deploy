const { chromium } = require('playwright');
// Money flows, as a travel agent and as a traveller, mostly in the browser:
//   1. agent wallet: balance, "Add money" (bank transfer / UPI request when instant top-up is off)
//   2. agent reports a bank transfer on Offline payments; FyndMyTrip finance approves it;
//      the wallet goes up by that amount and the statement shows the credit
//   3. agent books a bus from the wallet: balance goes down, statement shows the debit,
//      My bookings (history) lists it as ticketed
//   4. agent cancels it in My bookings: refund quote first, then the refund comes back
//      to the wallet (statement credit), and the booking reads cancelled
//   5. a rejected transfer adds nothing; a traveller's wallet explains refunds/cashback
// Screenshots: $RESULTS_DIR/shots/mf-*.png. Run with the API started with
// WALLET_ALLOW_FREE_TOPUP=false (as on demo and live), after e2e/reset_db.sh.
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
require('fs').mkdirSync(OUT + '/shots', { recursive: true });
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 400) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const money = t => parseFloat(String(t).replace(/[₹,\s]/g, ''));
const day = n => { const d = new Date(Date.now() + n * 864e5); return d.toISOString().slice(0, 10); };
const AGENT = 'agent@acmetravel.fyndmytrip.com', ADMIN = 'admin@fyndmytrip.com', CUSTOMER = 'customer@fyndmytrip.com';

async function api(token, method, path, body) {
  const r = await fetch(API + '/api' + path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...(token ? { Authorization: 'Bearer ' + token } : {}) }, body: body ? JSON.stringify(body) : undefined });
  let j = null; try { j = await r.json(); } catch (e) {}
  return { status: r.status, json: j };
}
const token = async email => (await api(null, 'POST', '/auth/login', { email, password: 'password' })).json?.token;

async function session(browser, email, viewport = { width: 1366, height: 900 }) {
  const ctx = await browser.newContext({ viewport });
  const page = await ctx.newPage();
  const st = { errors: [] };
  page.on('pageerror', e => st.errors.push('pageerror: ' + e.message));
  page.on('dialog', d => d.accept('E2E check'));
  await page.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers['host'];
    try { const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
  });
  await page.goto(FE + '/login');
  await page.fill('input[type=email]', email);
  await page.fill('input[type=password]', 'password');
  await Promise.all([page.waitForLoadState('networkidle'), page.click('button[type=submit]')]);
  await page.waitForTimeout(700);
  return { ctx, page, st };
}
async function go(page, path) { await page.goto(FE + path); await page.waitForLoadState('networkidle'); await page.waitForTimeout(900); }
async function balance(page) { await go(page, '/wallet'); const t = await page.locator('main').innerText(); const m = t.match(/Current balance\s*₹\s*([\d,]+\.\d{2})/); return m ? money(m[1]) : NaN; }
async function statementRows(page) { return (await page.locator('main table').first().locator('tbody tr').allInnerTexts()).map(r => r.replace(/\s+/g, ' ')); }
const shot = (page, n) => page.screenshot({ path: `${OUT}/shots/mf-${n}.png`, fullPage: true }).catch(() => {});

async function reportTransfer(page, amount, ref) {
  await go(page, '/offline-payments');
  await page.getByRole('button', { name: '+ Report a payment' }).click(); await page.waitForTimeout(400);
  const mode = page.locator('select').filter({ has: page.locator('option', { hasText: /^UPI$/ }) }).last();
  await mode.selectOption({ label: 'UPI' });
  await page.fill('#amount', String(amount));
  await page.fill('#transaction_date', day(0));
  await page.fill('#ref_number', ref);
  await page.fill('#remarks', 'E2E transfer');
  await page.getByRole('button', { name: 'Submit for review' }).click();
  await page.waitForLoadState('networkidle'); await page.waitForTimeout(800);
}

(async () => {
  const browser = await chromium.launch();
  const at = await token(AGENT);
  const adminTok = await token(ADMIN);
  check('agent and admin can sign in', !!at && !!adminTok);

  // ---- 1. wallet page ----
  const ag = await session(browser, AGENT);
  const b0 = await balance(ag.page);
  check('agent wallet shows a balance', Number.isFinite(b0) && b0 > 0, b0);
  const instant = (await api(at, 'GET', '/wallet')).json?.data?.instant_topup;
  check('API says instant top-up is off (as on demo / live)', instant === false, instant);
  check('wallet offers "Add money by bank transfer or UPI" (no demo top-up)', await ag.page.locator('[data-testid=wallet-add-offline-go]').count() === 1 && !/Top up \(demo\)/.test(await ag.page.locator('main').innerText()));
  await shot(ag.page, '01-agent-wallet');
  await ag.page.locator('[data-testid=wallet-add-offline-go]').click(); await ag.page.waitForLoadState('networkidle');
  check('"Add money" opens Offline payments', /\/offline-payments$/.test(ag.page.url()), ag.page.url());
  await ag.page.getByText(/Tell us about a payment|then approve to credit/).first().waitFor({ timeout: 8000 }).catch(() => {});
  const intro = await ag.page.locator('main').innerText();
  check('agent sees "tell us about a payment", not the approve wording', /Tell us about a payment/.test(intro) && !/then approve to credit the wallet/.test(intro));

  // ---- 2. report a transfer, finance approves it ----
  const ref = 'UTR' + Date.now();
  await reportTransfer(ag.page, 25000, ref);
  const row = (await ag.page.locator('tbody tr').allInnerTexts()).find(r => r.includes(ref)) || '';
  check('agent sees the transfer as pending review', /pending/i.test(row), row);
  check('agent has no Approve button on their own request', await ag.page.locator('tbody tr', { hasText: ref }).getByRole('button', { name: /Approve/ }).count() === 0);
  await shot(ag.page, '02-agent-reported-transfer');
  check('wallet unchanged until it is checked', await balance(ag.page) === b0);

  const ad = await session(browser, ADMIN);
  await go(ad.page, '/offline-payments');
  const adRow = ad.page.locator('tbody tr', { hasText: ref });
  check('finance sees the agent\'s transfer', await adRow.count() === 1);
  await shot(ad.page, '03-finance-review-list');
  await adRow.getByRole('button', { name: /Approve/ }).click();
  await ad.page.waitForLoadState('networkidle'); await ad.page.waitForTimeout(900);
  check('finance approves it', /approved/i.test(await ad.page.locator('tbody tr', { hasText: ref }).innerText()));
  await shot(ad.page, '04-finance-approved');

  const b1 = await balance(ag.page);
  check(`wallet goes up by ₹25,000 (${b0} → ${b1})`, Math.abs(b1 - (b0 + 25000)) < 0.01, b1);
  const rows1 = await statementRows(ag.page);
  check('statement shows the ₹25,000 credit', rows1.some(r => /credit/i.test(r) && /25,000\.00/.test(r)), rows1.slice(0, 3).join(' | '));
  await shot(ag.page, '05-agent-wallet-after-topup');

  // ---- rejected transfer adds nothing ----
  const ref2 = 'UTR' + (Date.now() + 1);
  await reportTransfer(ag.page, 999, ref2);
  await go(ad.page, '/offline-payments');
  await ad.page.locator('tbody tr', { hasText: ref2 }).getByRole('button', { name: /Reject/ }).click(); await ad.page.waitForTimeout(500);
  await ad.page.fill('#reject-reason', 'No such credit in our bank statement');
  await ad.page.getByRole('button', { name: /^Reject$/ }).last().click();
  await ad.page.waitForLoadState('networkidle'); await ad.page.waitForTimeout(800);
  check('finance rejects a transfer that did not arrive', /rejected/i.test(await ad.page.locator('tbody tr', { hasText: ref2 }).innerText().catch(() => '')));
  check('rejected transfer adds nothing to the wallet', await balance(ag.page) === b1);

  // ---- 3. book a bus from the wallet ----
  const s = await api(at, 'POST', '/bus/search', { origin: 'Chennai', destination: 'Bengaluru', departure_date: day(6) });
  // The mock operator's refund rule changes by date: take a refundable seat so the refund step has money to show.
  const offers = s.json?.data?.offers || [];
  const o = offers.find((x) => x.is_refundable) || offers[0];
  check('bus search returns seats', !!o, s.status);
  const m = await api(at, 'POST', '/bus/seatmap', { supplier_code: o.supplier_code, external_id: o.external_id, travel_date: day(6), bus_type: o.bus_type, seats_available: o.seats_available });
  const seat = m.json.data.rows.flatMap(r => r.seats).find(x => x.state === 'available').seat_number;
  const h = await api(at, 'POST', '/bus/bookings', { supplier_code: o.supplier_code, external_id: o.external_id, segment: o.segments[0], travel_date: day(6), bus_type: o.bus_type, seats_available: o.seats_available,
    boarding_point: (o.boarding_points || [{}])[0].point || o.boarding_point, dropping_point: (o.dropping_points || [{}])[0].point || o.dropping_point,
    passengers: [{ name: 'Ravi Kumar', seat_number: seat, gender: 'male', title: 'Mr', age: 34 }], contact_email: 'traveller@example.com', contact_phone: '9876543210' });
  check('bus held for the agent', h.status === 201, h.status + JSON.stringify(h.json).slice(0, 200));
  const bk = h.json.data; const amount = money(bk.total_amount ?? bk.gross_amount);
  const c = await api(at, 'POST', `/bus/bookings/${bk.id}/confirm`, { wallet_amount: String(bk.total_amount ?? bk.gross_amount) });
  check('paid from the wallet and ticketed', c.status === 200 && c.json?.data?.status === 'ticketed', c.status + JSON.stringify(c.json).slice(0, 200));
  const code = c.json?.data?.booking_code || bk.booking_code || '';

  const b2 = await balance(ag.page);
  check(`wallet goes down by the fare ₹${amount} (${b1} → ${b2})`, Math.abs(b1 - amount - b2) < 0.01, b2);
  const rows2 = await statementRows(ag.page);
  check('statement shows the booking debit', rows2.some(r => /debit/i.test(r) && r.includes(amount.toLocaleString('en-IN', { minimumFractionDigits: 2 }))), rows2.slice(0, 3).join(' | '));
  await shot(ag.page, '06-agent-wallet-after-booking');

  await go(ag.page, '/my-bookings');
  const mine = ag.page.locator('tbody tr', { hasText: code }).first();
  check(`My bookings (history) lists ${code} as ticketed`, !!code && /ticketed/i.test(await mine.innerText().catch(() => '')), code);
  await shot(ag.page, '07-agent-my-bookings');

  // ---- 4. cancel in My bookings: quote first, refund to the wallet ----
  // Row actions are icons since Dec 26 (aria-label "Cancel booking <code>").
  const cancelBtn = mine.locator('[data-testid=booking-cancel]');
  check('booking row has a Cancel button', await cancelBtn.count() > 0);
  await cancelBtn.first().click(); await ag.page.waitForTimeout(1000);
  const inDetail = ag.page.getByRole('button', { name: /^Cancel booking$/ });
  check('booking details offer "Cancel booking"', await inDetail.count() > 0);
  await inDetail.first().click(); await ag.page.waitForTimeout(1200);
  const quote = ag.page.locator('[data-testid=cancel-quote]');
  const refund = money(await quote.locator('[data-testid=refund-amount]').innerText().catch(() => 'NaN'));
  check(`refund quote shown before cancelling (₹${refund})`, await quote.count() === 1 && Number.isFinite(refund) && refund <= amount);
  await shot(ag.page, '08-cancel-quote');
  await quote.getByRole('button', { name: /Yes, cancel booking/ }).click(); await ag.page.waitForTimeout(1200);
  check('booking cancelled', await ag.page.locator('[data-testid=trip-action-done]').count() === 1, await ag.page.locator('main').innerText().catch(() => '').then(t => t.slice(0, 200)));
  await shot(ag.page, '09-cancelled');

  const b3 = await balance(ag.page);
  check(`refund ₹${refund} back in the wallet (${b2} → ${b3})`, Math.abs(b2 + refund - b3) < 0.01, b3);
  const rows3 = await statementRows(ag.page);
  check('statement shows the refund credit', rows3.some(r => /credit/i.test(r) && /refund/i.test(r)), rows3.slice(0, 3).join(' | '));
  await shot(ag.page, '10-agent-wallet-after-refund');
  await go(ag.page, '/my-bookings');
  check(`My bookings shows ${code} as cancelled / refunded`, /cancel|refund/i.test(await ag.page.locator('tbody tr', { hasText: code }).first().innerText().catch(() => '')));
  await shot(ag.page, '11-agent-my-bookings-cancelled');

  // ---- statement export ----
  await go(ag.page, '/wallet');
  await ag.page.click('[data-testid=fmt-dt-export]');
  await ag.page.waitForSelector('[data-testid=fmt-dt-count]', { timeout: 15000 }).catch(() => {});
  const dl = ag.page.waitForEvent('download', { timeout: 15000 }).catch(() => null);
  await ag.page.click('[data-testid=fmt-dt-export-go]');
  const f = await dl;
  check('wallet statement downloads', !!f, 'no download');
  if (f) { const p = OUT + '/shots/mf-statement-' + f.suggestedFilename(); await f.saveAs(p).catch(() => {}); }

  // ---- 5. traveller wallet + phone view ----
  const cu = await session(browser, CUSTOMER, { width: 390, height: 844 });
  await go(cu.page, '/wallet');
  check('traveller wallet explains refunds and cashback (no demo top-up)', await cu.page.locator('[data-testid=wallet-add-info]').count() === 1);
  await shot(cu.page, '12-traveller-wallet-phone');

  for (const s of [ag, ad, cu]) check(`no page errors (${s === ag ? 'agent' : s === ad ? 'finance' : 'traveller'})`, s.st.errors.length === 0, s.st.errors.join(' | '));
  await browser.close();
  require('fs').writeFileSync(OUT + '/money_flows_results.json', JSON.stringify(results, null, 1));
  const failed = results.filter(r => !r.ok).length;
  console.log(`\nmoney flows: ${results.length - failed} passed, ${failed} failed`);
  process.exit(failed ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
