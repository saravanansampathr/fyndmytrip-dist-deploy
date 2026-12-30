const { chromium } = require('playwright');
// Cancel some travellers (Dec 30 2026), in the browser:
//   1. the customer books one flight for two adults and a child, paid from the wallet
//   2. My bookings (desktop): "Cancel some travellers", tick one adult, see the estimate, send
//   3. the child can't be left without an adult (the API refuses, the page shows why)
//   4. staff open Traveller cancellations, confirm the refund the airline gave back
//   5. My bookings on a phone: the traveller shows as cancelled, the wallet got the refund,
//      the booking is still ticketed for the other two
// Screenshots: $RESULTS_DIR/shots/tc-*.png. Run after e2e/reset_db.sh with the API and portal
// started as in e2e/run.sh.
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
require('fs').mkdirSync(OUT + '/shots', { recursive: true });
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 400) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const ADMIN = 'admin@fyndmytrip.com', CUSTOMER = 'customer@fyndmytrip.com';
const day = n => new Date(Date.now() + n * 864e5).toISOString().slice(0, 10);

async function api(token, method, path, body) {
  const r = await fetch(API + '/api' + path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...(token ? { Authorization: 'Bearer ' + token } : {}) }, body: body ? JSON.stringify(body) : undefined });
  let j = null; try { j = await r.json(); } catch (e) {}
  return { status: r.status, json: j };
}
const login = async (email, password = 'password') => (await api(null, 'POST', '/auth/login', { email, password })).json?.token;

async function session(browser, email, viewport = { width: 1366, height: 900 }) {
  const ctx = await browser.newContext({ viewport });
  const page = await ctx.newPage();
  const st = { errors: [] };
  page.on('pageerror', e => st.errors.push('pageerror: ' + e.message));
  await page.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers['host'];
    try { const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
  });
  await page.goto(FE + '/login');
  await page.fill('input[type=email]', email);
  await page.fill('input[type=password]', 'password');
  await Promise.all([page.waitForLoadState('networkidle'), page.click('button[type=submit]')]);
  await page.waitForTimeout(800);
  return { ctx, page, st };
}
async function go(page, path) { await page.goto(FE + path); await page.waitForLoadState('networkidle'); await page.waitForTimeout(1200); }
const shot = (page, n) => page.screenshot({ path: `${OUT}/shots/tc-${n}.png`, fullPage: true }).catch(() => {});

async function openActions(page, code) {
  // My bookings opens a booking's actions from its row (desktop table or phone card).
  const row = page.locator('tr, [role=row], li, article', { hasText: code }).first();
  for (const sel of ['[data-testid=pax-cancel-open]', '[data-testid=booking-cancel]', 'button:has-text("Cancel")', 'button:has-text("View")', 'a:has-text("View")']) {
    const b = row.locator(sel);
    if (await b.count()) { await b.first().click(); await page.waitForTimeout(1000); break; }
  }
  if (!(await page.locator('[data-testid=pax-cancel-open]').count())) { await row.click().catch(() => {}); await page.waitForTimeout(1000); }
}

(async () => {
  const browser = await chromium.launch();
  try {
    const custTok = await login(CUSTOMER);
    const s = await api(custTok, 'POST', '/flights/search', { origin: 'DEL', destination: 'BOM', departure_date: day(25), adults: 2, children: 1 });
    const o = s.json?.data?.legs?.[0]?.offers?.[0];
    const h = await api(custTok, 'POST', '/flights/bookings', { legs: [{ supplier_code: o?.supplier_code, external_id: o?.external_id, segments: o?.segments }], travel_date: day(25),
      passengers: [
        { title: 'Ms', first_name: 'Asha', last_name: 'Rao', passenger_type: 'adult' },
        { title: 'Mr', first_name: 'Ravi', last_name: 'Rao', passenger_type: 'adult' },
        { title: 'Miss', first_name: 'Meera', last_name: 'Rao', passenger_type: 'child', dob: day(-8 * 365) },
      ], contact_email: 'asha@example.com', contact_phone: '9876543210' });
    const held = h.json?.data;
    const c = await api(custTok, 'POST', `/flights/bookings/${held?.id}/confirm`, { wallet_amount: String(held?.total_amount ?? held?.gross_amount) });
    const B = c.json?.data || {};
    check('flight booked for 2 adults and a child', ['confirmed', 'ticketed'].includes(B.status), c.status + ' ' + JSON.stringify(c.json).slice(0, 200));
    const pax = (await api(custTok, 'GET', `/my-bookings/${B.id}/manage`)).json?.data?.travellers || [];
    const ravi = pax.find(p => /Ravi/.test(p.name)), asha = pax.find(p => /Asha/.test(p.name));
    var give = '0';
    const walletBefore = parseFloat((await api(custTok, 'GET', '/wallet')).json?.data?.balance ?? (await api(custTok, 'GET', '/wallet')).json?.balance ?? 0);

    // ---- 2-3. customer on desktop ----
    const cu = await session(browser, CUSTOMER);
    await go(cu.page, '/my-bookings');
    await openActions(cu.page, B.booking_code);
    const btn = cu.page.locator('[data-testid=pax-cancel-open]');
    check('My bookings offers "Cancel some travellers"', await btn.count() > 0);
    await btn.first().click().catch(() => {});
    await cu.page.waitForTimeout(500);
    // Both adults: the child would be left alone.
    if (asha) await cu.page.locator(`[data-testid=pax-cancel-${asha.id}]`).check().catch(() => {});
    if (ravi) await cu.page.locator(`[data-testid=pax-cancel-${ravi.id}]`).check().catch(() => {});
    await cu.page.getByRole('button', { name: /See refund estimate/ }).click().catch(() => {});
    await cu.page.waitForTimeout(1200);
    const refusal = await cu.page.locator('[data-testid=pax-cancel]').innerText().catch(() => '');
    check('the page says a child cannot be left without an adult', /adult/i.test(refusal) && !(await cu.page.locator('[data-testid=pax-cancel-quote]').count()), refusal.slice(0, 300));
    await shot(cu.page, '01-child-alone-refused');
    if (asha) await cu.page.locator(`[data-testid=pax-cancel-${asha.id}]`).uncheck().catch(() => {});
    await cu.page.getByRole('button', { name: /See refund estimate/ }).click().catch(() => {});
    await cu.page.waitForTimeout(1200);
    const est = await cu.page.locator('[data-testid=pax-cancel-estimate]').innerText().catch(() => '');
    check('estimate shown for Ravi alone', /₹\d/.test(est), est);
    await shot(cu.page, '02-estimate');
    await cu.page.getByRole('button', { name: /Cancel these travellers/ }).click().catch(() => {});
    await cu.page.waitForTimeout(1500);
    const doneTxt = await cu.page.locator('[data-testid=trip-action-done]').innerText().catch(() => '');
    check('request sent, says our team confirms with the airline', /confirms .*with the airline/i.test(doneTxt), doneTxt);
    await shot(cu.page, '03-asked');
    check('no page errors for the customer', cu.st.errors.length === 0, cu.st.errors.join(' | '));

    // ---- 4. staff confirm ----
    const ad = await session(browser, ADMIN);
    await go(ad.page, '/traveller-cancellations');
    const list = await ad.page.locator('[data-testid=traveller-cancellations]').innerText().catch(() => '');
    check('staff page lists the request with Ravi', /Ravi Rao/.test(list) && new RegExp(B.booking_code || 'x').test(list), list.slice(0, 300));
    await shot(ad.page, '04-staff-list');
    const req = (await api(await login(ADMIN), 'GET', '/reports/traveller-cancellations')).json?.data?.[0] || {};
    give = Math.min(1000, parseFloat(req.max_refund || 0)).toFixed(2);
    const over = await api(await login(ADMIN), 'POST', `/reports/traveller-cancellations/${req.id}/confirm`, { refund_amount: parseFloat(req.max_refund || 0) + 1 });
    check('staff cannot refund more than those travellers\' share', over.status === 422, over.status + ' ' + (over.json?.message || ''));
    await ad.page.getByRole('button', { name: /^Confirm refund$/ }).first().click().catch(() => {});
    await ad.page.locator('input[type=number]').first().fill(give).catch(() => {});
    await ad.page.getByRole('button', { name: /Refund and mark cancelled/ }).click().catch(() => {});
    await ad.page.waitForTimeout(1500);
    const msg = await ad.page.locator('[role=status]').innerText().catch(() => '');
    check('staff confirm says refund made', /refund has been made/i.test(msg), msg);
    await shot(ad.page, '05-staff-confirmed');
    check('no page errors for staff', ad.st.errors.length === 0, ad.st.errors.join(' | '));

    // ---- 5. customer on a phone ----
    const walletAfter = parseFloat((await api(custTok, 'GET', '/wallet')).json?.data?.balance ?? (await api(custTok, 'GET', '/wallet')).json?.balance ?? 0);
    check('wallet got the confirmed refund back', Math.abs(walletAfter - walletBefore - parseFloat(give)) < 0.01, walletBefore + ' -> ' + walletAfter + ' (refund ' + give + ')');
    const after = (await api(custTok, 'GET', `/my-bookings/${B.id}/manage`)).json?.data;
    check('booking still active for the other two', ['confirmed', 'ticketed'].includes(after?.status) && (after?.travellers || []).filter(t => t.cancelled).length === 1, JSON.stringify(after?.travellers));
    const ph = await session(browser, CUSTOMER, { width: 390, height: 844 });
    await go(ph.page, '/my-bookings');
    await openActions(ph.page, B.booking_code);
    const st = await ph.page.locator('[data-testid=pax-cancel-status]').innerText().catch(() => '');
    check('phone: Ravi shows as cancelled', /Ravi Rao · cancelled/.test(st), st);
    const wide = await ph.page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    check('phone: no sideways scroll', wide <= 1, 'extra ' + wide + 'px');
    await shot(ph.page, '06-phone-cancelled');
  } catch (e) {
    check('run finished', false, e.stack);
  } finally {
    await browser.close();
    require('fs').writeFileSync(OUT + '/traveller_cancel.json', JSON.stringify(results, null, 1));
    const bad = results.filter(r => !r.ok).length;
    console.log(`${results.length - bad}/${results.length} passed`);
    process.exit(bad ? 1 : 0);
  }
})();
