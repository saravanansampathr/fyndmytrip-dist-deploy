// International card markup (Stripe), in a browser (fresh DB from reset_db.sh):
//  1. Admin → International card markup: the default rule shows, add a
//     flight + USD rule, "Try it" works out the fee; the API has it.
//  2. Portal flight checkout as a customer paying in USD by international
//     card: a dialog shows the fee, the new total and the USD amount before
//     anything is charged; "Choose another method" leaves no fee; continuing
//     confirms the booking with the fee in the total.
//  3. Storefront payment page: picking International card shows the fee
//     and the new total; paying charges it. Picking UPI shows no fee.
//  4. Phone (390 px): admin page and storefront payment, no sideways scroll.
// Screenshots go to RESULTS_DIR/card-fee/. Env: API_URL, FE_URL, SF_URL.
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const API = process.env.API_URL || 'http://127.0.0.1:8010';
const FE = process.env.FE_URL || 'http://127.0.0.1:8020';
const SF = process.env.SF_URL || 'http://127.0.0.1:8030';
const OUT = path.join(process.env.RESULTS_DIR || 'e2e/results', 'card-fee');
fs.mkdirSync(OUT, { recursive: true });
const results = [];
const check = (name, ok, detail = '') => { results.push({ name, ok: !!ok, detail: String(detail).slice(0, 300) }); console.log((ok ? 'PASS ' : 'FAIL ') + name + (ok ? '' : '  -> ' + detail)); };
const d = (n) => new Date(Date.now() + n * 864e5).toISOString().slice(0, 10);
const near = (a, b) => Math.abs(Number(a) - Number(b)) < 0.02;

async function call(method, p, token, body) {
  const r = await fetch(API + '/api' + p, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...(token ? { Authorization: 'Bearer ' + token } : {}) }, body: body ? JSON.stringify(body) : undefined });
  return { status: r.status, j: await r.json().catch(() => ({})) };
}
const login = async (email) => (await call('POST', '/auth/login', null, { email, password: 'password' })).j;

async function context(browser, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 }, ...opts });
  await ctx.route('https://api-demo.fyndmytrip.com/**', async (route) => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    try { const r = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: r, headers: { ...r.headers(), 'access-control-allow-origin': '*' } }); } catch { await route.abort(); }
  });
  await ctx.route(/fonts\.(googleapis|gstatic)\.com|picsum\.photos/, (r) => r.abort());
  return ctx;
}
const settle = async (p, ms = 700) => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(ms); };
async function portalLogin(p, email) {
  await p.goto(FE + '/login');
  await p.fill('input[type=email]', email); await p.fill('input[type=password]', 'password');
  await p.click('button[type=submit]'); await p.waitForURL((u) => !/\/login/.test(u.pathname), { timeout: 15000 }).catch(() => {});
  await settle(p);
}
async function click(p, re, scope = 'button') { await p.locator(scope).filter({ hasText: re }).filter({ visible: true }).first().click(); await settle(p); }
const fillIf = async (p, sel, v) => { const l = p.locator(sel); if (await l.count()) await l.first().fill(v); };
const noSideScroll = (p) => p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);

async function flightToGateway(p) {
  await p.goto(FE + '/flights'); await settle(p);
  await click(p, /^Search flights$/); await click(p, /^Book$/);
  await fillIf(p, '#contact_email', 'e2e@example.com'); await fillIf(p, '#contact_phone', '9876543210');
  await p.fill('#first-name-0', 'Asha'); await p.fill('#last-name-0', 'Rao');
  await click(p, /Continue to seats/); await click(p, /Continue to review/);
  await p.getByText('Use my wallet balance').click(); await settle(p);
  await click(p, /Proceed to payment gateway/);
  await click(p, /International cards/, 'button, label, [role=radio], div[role=button]').catch(async () => { await p.getByText('International cards').first().click(); await settle(p); });
}

(async () => {
  const browser = await chromium.launch();
  const errors = [];
  const watch = (p) => { p.on('pageerror', (e) => errors.push(e.message)); p.on('dialog', (dl) => dl.accept()); };
  const admin = (await login('admin@fyndmytrip.com')).token;
  const cust = await login('customer@fyndmytrip.com');

  // ------------------------------------------------------------ 1. admin
  {
    const ctx = await context(browser); const p = await ctx.newPage(); watch(p);
    await portalLogin(p, 'admin@fyndmytrip.com');
    check('admin: menu has International card markup', (await p.locator('a[href="/card-fees"]').count()) > 0);
    await p.goto(FE + '/card-fees'); await settle(p);
    check('admin: page shows', await p.locator('[data-card-fees]').isVisible());
    const rows = p.locator('[data-cf-row]');
    check('admin: default rule 3.5% for every service and currency', (await rows.count()) === 1 && /Every service\s+Every currency\s+Everyone\s+3\.5%/.test(await rows.first().innerText()), await rows.first().innerText().catch(() => ''));
    const sels = p.locator('[data-card-fees] select');
    await sels.nth(0).selectOption('flight'); await sels.nth(1).selectOption('USD');
    await p.fill('[data-cf-percent]', '5');
    await p.click('[data-cf-save]'); await settle(p);
    check('admin: rule added', (await rows.count()) === 2 && /Flight\s+USD\s+Everyone\s+5%/.test(await p.locator('[data-card-fees] tbody').innerText()));
    const api = (await call('GET', '/admin/card-fee-rules', admin)).j.data;
    check('admin: API has flight USD 5%', api.some((r) => r.module === 'flight' && r.currency === 'USD' && Number(r.percent) === 5), JSON.stringify(api));
    await p.click('[data-cf-preview]'); await settle(p);
    check('admin: Try it shows ₹1,250 on ₹25,000 flight in USD', /International card fee ₹1,250\.00 · customer pays ₹26,250\.00/.test(await p.locator('[data-cf-result]').innerText().catch(() => '')), await p.locator('[data-cf-result]').innerText().catch(() => ''));
    await p.screenshot({ path: path.join(OUT, '1-admin-card-fees.png'), fullPage: true });
    await p.setViewportSize({ width: 390, height: 844 }); await p.waitForTimeout(400);
    check('admin (phone): no sideways scroll', await noSideScroll(p));
    await p.screenshot({ path: path.join(OUT, '1b-admin-card-fees-phone.png'), fullPage: true });
    await ctx.close();
  }

  // ------------------------------------------------------------ 2. portal checkout in USD
  {
    const ctx = await context(browser); await ctx.addInitScript(() => localStorage.setItem('fyndmytrip_currency', 'USD'));
    const p = await ctx.newPage(); watch(p);
    await portalLogin(p, 'customer@fyndmytrip.com');
    await flightToGateway(p);
    const bk = (await call('GET', '/my-bookings', cust.token)).j.data[0];
    const base = Number(bk.total_amount);
    await click(p, /I've completed payment/);
    const dlg = p.locator('[data-card-fee-dialog]');
    await dlg.waitFor({ timeout: 10000 }).catch(() => {});
    const txt = await dlg.innerText().catch(() => '');
    const fee = Math.round(base * 0.05 * 100) / 100;
    check('portal: fee dialog before paying', await dlg.isVisible(), txt);
    check('portal: dialog shows the 5% flight USD fee', txt.includes(fee.toLocaleString('en-IN', { minimumFractionDigits: 2 })) || txt.includes(fee.toLocaleString('en-IN')), `${fee} in ${txt}`);
    check('portal: dialog shows the USD amount', /charged USD \d/.test(txt), txt);
    await p.screenshot({ path: path.join(OUT, '2-portal-fee-dialog.png') });
    await p.click('[data-cf-back]'); await settle(p);
    const held = (await call('GET', `/flights/bookings/${bk.id}`, cust.token)).j.data;
    check('portal: going back leaves it on hold with no fee', held.status === 'held' && near(held.total_amount, base) && Number(held.card_fee) === 0, JSON.stringify([held.status, held.total_amount, held.card_fee]));
    await click(p, /I've completed payment/);
    await dlg.waitFor({ timeout: 10000 }).catch(() => {});
    await p.click('[data-cf-ok]');
    await p.getByText(/Booking confirmed/).first().waitFor({ timeout: 20000 }).catch(() => {});
    check('portal: confirmed', await p.getByText(/Booking confirmed/).first().isVisible());
    const paid = (await call('GET', `/flights/bookings/${bk.id}`, cust.token)).j.data;
    check('portal: total includes the fee', near(paid.total_amount, base + fee) && near(paid.card_fee, fee), JSON.stringify([paid.total_amount, paid.card_fee, base, fee]));
    const pays = (await call('GET', '/my-payments', cust.token)).j;
    const row = (pays.data || pays).find((x) => x.booking_code === bk.booking_code) || {};
    check('portal: charged in USD with the fee on the payment', row.charge_currency === 'USD' && near(row.card_fee, fee) && near(row.charge_amount, Math.round((base + fee) * 0.012 * 100) / 100), JSON.stringify(row).slice(0, 200));
    await p.screenshot({ path: path.join(OUT, '3-portal-confirmed.png'), fullPage: true });
    await ctx.close();
  }

  // ------------------------------------------------------------ 3. storefront
  {
    const search = (await call('POST', '/flights/search', cust.token, { origin: 'DEL', destination: 'BOM', departure_date: d(14) })).j.data;
    const o = search.legs[0].offers[0];
    const hold = await call('POST', '/flights/bookings', cust.token, { legs: [{ supplier_code: o.supplier_code, external_id: o.external_id, segments: o.segments }], travel_date: d(14), contact_email: 'e2e@example.com', contact_phone: '9876543210', passengers: [{ first_name: 'Jane', last_name: 'Doe', gender: 'female' }] });
    const bid = hold.j.data?.id; const base = Number(hold.j.data?.total_amount);
    check('storefront: flight held via API', !!bid, JSON.stringify(hold.j).slice(0, 200));
    const ctx = await context(browser, { viewport: { width: 390, height: 844 } });
    await ctx.addInitScript(([tok, user]) => { sessionStorage.setItem('fmt:token', JSON.stringify(tok)); sessionStorage.setItem('fmt:user', JSON.stringify(user)); localStorage.setItem('fyndmytrip_currency', 'EUR'); }, [cust.token, cust.user]);
    const p = await ctx.newPage(); watch(p);
    await p.goto(`${SF}/#/payment/flight/${bid}`); await settle(p, 1200);
    const pick = async (m) => {
      const sel = p.locator('[data-pm-select]');
      if (await sel.count()) await sel.selectOption(m);
      else if (await p.locator(`input[name=pm][value=${m}]`).count()) await p.locator(`input[name=pm][value=${m}]`).check();
      else await p.locator(`[data-pm=${m}]`).first().click();
      await settle(p, 900);
    };
    await pick('upi');
    check('storefront: UPI shows no card fee', await p.locator('[data-card-fee]').isHidden());
    await pick('international_card');
    const note = p.locator('[data-card-fee]');
    const fee = Math.round(base * 0.035 * 100) / 100; // flight in EUR: the 3.5% default
    const nt = await note.innerText().catch(() => '');
    check('storefront: international card shows the fee', await note.isVisible() && /International card fee/.test(nt), nt);
    check('storefront: note shows the EUR amount', /charged EUR \d/.test(nt), nt);
    const btn = await p.locator('[data-pay]').first().innerText().catch(() => '');
    check('storefront: pay button shows the new total', btn.replace(/[^\d.]/g, '').length > 0 && !btn.includes(Math.round(base).toLocaleString('en-IN')) , `${btn} base ${base}`);
    check('storefront: the plain currency note is hidden (no conflicting amount)', await p.locator('[data-charge-note]').isHidden().catch(() => true));
    check('storefront (phone): no sideways scroll', await noSideScroll(p));
    await p.screenshot({ path: path.join(OUT, '4-storefront-card-fee-phone.png'), fullPage: true });
    await p.locator('[data-pay]').first().click();
    await p.waitForURL(/#\/done\//, { timeout: 20000 }).catch(() => {}); await settle(p, 1000);
    const paid = (await call('GET', `/flights/bookings/${bid}`, cust.token)).j.data;
    check('storefront: paid with the fee in the total', ['confirmed', 'ticketed'].includes(paid.status) && near(paid.total_amount, base + fee) && near(paid.card_fee, fee), JSON.stringify([paid.status, paid.total_amount, paid.card_fee, base + fee]));
    await p.screenshot({ path: path.join(OUT, '5-storefront-done-phone.png'), fullPage: true });
    await ctx.close();
  }

  check('no page errors', errors.length === 0, errors.join(' | '));
  await browser.close();
  fs.writeFileSync(path.join(OUT, 'results.json'), JSON.stringify(results, null, 2));
  const failed = results.filter((r) => !r.ok);
  console.log(`\n${results.length - failed.length}/${results.length} passed`);
  process.exit(failed.length ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
