// Payment charges and payment offers, in a browser (fresh DB from reset_db.sh):
//  1. Admin → Payment charges: both switches start off (we absorb the charge),
//     switch B2C on, add a 2% credit card rule, "Try it" works out the gross-up.
//  2. Admin → Payment offers: add a Paytm wallet cashback offer and a bank
//     offer, switch them on; the list shows them.
//  3. Portal checkout as a customer: each method shows "+ ₹X payment charge"
//     or "No extra charge" (UPI), the offers show, choosing credit card asks
//     before paying, "Choose another method" leaves no charge, continuing
//     confirms with the charge in the total.
//  4. Storefront payment page (phone): method tags, offers, the charge note
//     and the new total for credit card, none for UPI.
// Screenshots go to RESULTS_DIR/payment-offers/. Env: API_URL, FE_URL, SF_URL.
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const API = process.env.API_URL || 'http://127.0.0.1:8010';
const FE = process.env.FE_URL || 'http://127.0.0.1:8020';
const SF = process.env.SF_URL || 'http://127.0.0.1:8030';
const OUT = path.join(process.env.RESULTS_DIR || 'e2e/results', 'payment-offers');
fs.mkdirSync(OUT, { recursive: true });
const results = [];
const check = (name, ok, detail = '') => { results.push({ name, ok: !!ok, detail: String(detail).slice(0, 300) }); console.log((ok ? 'PASS ' : 'FAIL ') + name + (ok ? '' : '  -> ' + detail)); };
const d = (n) => new Date(Date.now() + n * 864e5).toISOString().slice(0, 10);
const near = (a, b) => Math.abs(Number(a) - Number(b)) < 0.02;
// Same as PaymentChargeService::gross(): the total is rounded up to 4 places, then the charge up to 2.
const gross = (fare) => { const total = Math.ceil((fare / (1 - 0.02 * 1.18)) * 1e4 - 1e-6) / 1e4; return Math.ceil((total - fare) * 100 - 1e-6) / 100; };
const rupees = (v) => [Math.floor(v), Math.round(v)].map((n) => n.toLocaleString('en-IN'));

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

(async () => {
  const browser = await chromium.launch();
  const errors = [];
  const watch = (p) => { p.on('pageerror', (e) => errors.push(e.message)); p.on('dialog', (dl) => dl.accept()); };
  const admin = (await login('admin@fyndmytrip.com')).token;
  const cust = await login('customer@fyndmytrip.com');

  // ------------------------------------------------------------ 1. payment charges
  {
    const ctx = await context(browser); const p = await ctx.newPage(); watch(p);
    await portalLogin(p, 'admin@fyndmytrip.com');
    check('admin: menu has Payment charges and Payment offers', (await p.locator('a[href="/payment-charges"]').count()) > 0 && (await p.locator('a[href="/payment-offers"]').count()) > 0);
    await p.goto(FE + '/payment-charges'); await settle(p, 1200);
    const page = p.locator('[data-pa-charges]');
    check('charges: page shows', await page.isVisible());
    check('charges: both switches start off', !(await p.locator('[data-sw=b2c_customer_pays]').isChecked()) && !(await p.locator('[data-sw=b2b_customer_pays]').isChecked()));
    await p.locator('[data-sw=b2c_customer_pays]').check(); await settle(p);
    check('charges: B2C switched on', (await call('GET', '/admin/payment-charges', admin)).j.settings?.b2c_customer_pays === true);
    const form = p.locator('form[data-form]');
    await form.locator('select[name=audience]').selectOption('b2c');
    await form.locator('select[name=payment_method]').selectOption('credit_card');
    await form.locator('input[name=percent]').fill('2');
    await form.locator('button[type=submit]').click(); await settle(p);
    const rules = (await call('GET', '/admin/payment-charges', admin)).j.data || [];
    check('charges: 2% credit card rule saved', rules.some((r) => r.payment_method === 'credit_card' && Number(r.percent) === 2 && r.audience === 'b2c'), JSON.stringify(rules));
    check('charges: rule in the table', (await p.locator('tr[data-rule]').count()) >= 1);
    await p.locator('form[data-try] button[type=submit]').click(); await settle(p);
    const out = await p.locator('[data-try-out]').innerText();
    check('charges: Try it grosses up ₹10,000 at 2%', /you receive ₹10,000/i.test(out), out);
    await p.screenshot({ path: path.join(OUT, '1-admin-payment-charges.png'), fullPage: true });
    await p.setViewportSize({ width: 390, height: 844 }); await p.waitForTimeout(400);
    check('charges (phone): no sideways scroll', await noSideScroll(p));
    await p.screenshot({ path: path.join(OUT, '1b-admin-payment-charges-phone.png'), fullPage: true });

    // ------------------------------------------------------------ 2. payment offers
    await p.setViewportSize({ width: 1366, height: 900 });
    await p.goto(FE + '/payment-offers'); await settle(p, 1200);
    check('offers: page shows', await p.locator('[data-pa-offers]').isVisible());
    const add = async (o) => {
      const f = p.locator('form[data-offer]');
      await f.locator('select[name=kind]').selectOption(o.kind);
      await f.locator('input[name=title]').fill(o.title);
      await f.locator('input[name=code]').fill(o.code || '');
      await f.locator('select[name=payment_method]').selectOption(o.method);
      await f.locator('input[name=provider]').fill(o.provider || '');
      await f.locator('select[name=value_type]').selectOption(o.type);
      await f.locator('input[name=value]').fill(String(o.value));
      if (o.max) await f.locator('input[name=max_reward]').fill(String(o.max));
      await f.locator('select[name=status]').selectOption('active');
      await f.locator('textarea[name=terms]').fill('Valid once per customer. FyndMyTrip may change or end this offer.');
      await f.locator('button[type=submit]').click(); await settle(p);
    };
    await add({ kind: 'cashback', title: 'Paytm wallet: 5% cashback', method: 'wallet', provider: 'paytm', type: 'percentage', value: 5, max: 150 });
    await add({ kind: 'provider', title: 'HDFC credit cards: ₹500 off on the bank app', code: 'HDFCTRIP', method: 'credit_card', provider: 'HDFC', type: 'flat', value: 500 });
    const offs = (await call('GET', '/admin/payment-offers', admin)).j.data || [];
    check('offers: both saved and active', offs.filter((o) => o.status === 'active').length === 2, JSON.stringify(offs.map((o) => [o.title, o.status])));
    check('offers: list shows them', (await p.locator('tr[data-offer-row]').count()) === 2);
    await p.screenshot({ path: path.join(OUT, '2-admin-payment-offers.png'), fullPage: true });
    await ctx.close();
  }

  // ------------------------------------------------------------ 3. portal checkout
  {
    const ctx = await context(browser); const p = await ctx.newPage(); watch(p);
    await portalLogin(p, 'customer@fyndmytrip.com');
    await p.goto(FE + '/flights'); await settle(p);
    await click(p, /^Search flights$/); await click(p, /^Book$/);
    await fillIf(p, '#contact_email', 'e2e@example.com'); await fillIf(p, '#contact_phone', '9876543210');
    await p.fill('#first-name-0', 'Asha'); await p.fill('#last-name-0', 'Rao');
    await click(p, /Continue to seats/); await click(p, /Continue to review/);
    await p.getByText('Use my wallet balance').click(); await settle(p);
    await click(p, /Proceed to payment gateway/);
    await p.waitForTimeout(1500);
    const bk = (await call('GET', '/my-bookings', cust.token)).j.data[0];
    const base = Number(bk.total_amount); const fee = gross(base);
    const tags = await p.locator('.po-tag').allInnerTexts();
    check('portal: credit card shows the payment charge', tags.some((t) => /\+ ₹[\d,.]+ payment charge/i.test(t)), tags.join(' | '));
    check('portal: UPI shows no extra charge', tags.some((t) => /No extra charge/i.test(t)), tags.join(' | '));
    const panel = await p.locator('[data-po-panel]').innerText().catch(() => '');
    check('portal: offers show on the payment step', /Paytm wallet: 5% cashback/.test(panel) && /HDFCTRIP/.test(panel), panel);
    await p.screenshot({ path: path.join(OUT, '3-portal-payment-step.png'), fullPage: true });
    await click(p, /Credit card/, 'button, label, [role=radio], div[role=button]').catch(async () => { await p.getByText('Credit card').first().click(); await settle(p); });
    await p.waitForTimeout(800);
    const sum = await p.locator('[data-po-sum]').innerText().catch(() => '');
    check('portal: summary adds the payment charge and You pay', /Payment charge/.test(sum) && /You pay/.test(sum), sum);
    await click(p, /I've completed payment/);
    const dlg = p.locator('[data-po-dialog]');
    await dlg.waitFor({ timeout: 10000 }).catch(() => {});
    const txt = await dlg.innerText().catch(() => '');
    check('portal: asks before paying with the charge', await dlg.isVisible() && txt.includes(fee.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })), `${fee} in ${txt.replace(/\s+/g, ' ')}`);
    await p.screenshot({ path: path.join(OUT, '4-portal-charge-dialog.png') });
    await p.click('[data-po-dialog] .po-no'); await settle(p);
    const held = (await call('GET', `/flights/bookings/${bk.id}`, cust.token)).j.data;
    check('portal: going back leaves no charge', held.status === 'held' && near(held.total_amount, base), JSON.stringify([held.status, held.total_amount]));
    await click(p, /I've completed payment/);
    await dlg.waitFor({ timeout: 10000 }).catch(() => {});
    await p.click('[data-po-dialog] .po-yes');
    await p.getByText(/Booking confirmed/).first().waitFor({ timeout: 20000 }).catch(() => {});
    check('portal: confirmed', await p.getByText(/Booking confirmed/).first().isVisible());
    const paid = (await call('GET', `/flights/bookings/${bk.id}`, cust.token)).j.data;
    check('portal: total includes the payment charge', near(paid.total_amount, base + fee), JSON.stringify([paid.total_amount, base, fee]));
    await p.screenshot({ path: path.join(OUT, '5-portal-confirmed.png'), fullPage: true });
    await ctx.close();
  }

  // ------------------------------------------------------------ 4. storefront (phone)
  {
    const search = (await call('POST', '/flights/search', cust.token, { origin: 'DEL', destination: 'BOM', departure_date: d(14) })).j.data;
    const o = search.legs[0].offers[0];
    const hold = await call('POST', '/flights/bookings', cust.token, { legs: [{ supplier_code: o.supplier_code, external_id: o.external_id, segments: o.segments }], travel_date: d(14), contact_email: 'e2e@example.com', contact_phone: '9876543210', passengers: [{ first_name: 'Jane', last_name: 'Doe', gender: 'female' }] });
    const bid = hold.j.data?.id; const base = Number(hold.j.data?.total_amount); const fee = gross(base);
    check('storefront: flight held via API', !!bid, JSON.stringify(hold.j).slice(0, 200));
    const ctx = await context(browser, { viewport: { width: 390, height: 844 } });
    await ctx.addInitScript(([tok, user]) => { sessionStorage.setItem('fmt:token', JSON.stringify(tok)); sessionStorage.setItem('fmt:user', JSON.stringify(user)); }, [cust.token, cust.user]);
    const p = await ctx.newPage(); watch(p);
    await p.goto(`${SF}/#/payment/flight/${bid}`); await settle(p, 1500);
    const tags = await p.locator('[data-pm-tag]').allInnerTexts();
    check('storefront: method tags (charge on credit card, none on UPI)', tags.some((t) => /payment charge/i.test(t)) && tags.some((t) => /No extra charge/i.test(t)), tags.join(' | '));
    check('storefront: offers show', /Paytm wallet: 5% cashback/.test(await p.locator('[data-pay-offers]').innerText().catch(() => '')));
    const pick = async (m) => {
      const sel = p.locator('[data-pm-select]');
      if (await sel.count()) await sel.selectOption(m);
      else if (await p.locator(`input[name=pm][value=${m}]`).count()) await p.locator(`input[name=pm][value=${m}]`).check();
      else await p.locator(`[data-pm=${m}]`).first().click();
      await settle(p, 900);
    };
    await pick('upi');
    check('storefront: UPI adds nothing', await p.locator('[data-card-fee]').isHidden());
    await pick('credit_card');
    const nt = await p.locator('[data-card-fee]').innerText().catch(() => '');
    check('storefront: credit card shows the charge and new total', /Payment charge/.test(nt) && rupees(fee).some((r) => nt.includes(`₹${r}`)), `${fee} in ${nt}`);
    check('storefront (phone): no sideways scroll', await noSideScroll(p));
    await p.screenshot({ path: path.join(OUT, '6-storefront-payment-phone.png'), fullPage: true });
    await p.locator('[data-pay]').first().click();
    await p.waitForURL(/#\/done\//, { timeout: 20000 }).catch(() => {}); await settle(p, 1000);
    const paid = (await call('GET', `/flights/bookings/${bid}`, cust.token)).j.data;
    check('storefront: paid with the charge in the total', ['confirmed', 'ticketed'].includes(paid.status) && near(paid.total_amount, base + fee), JSON.stringify([paid.status, paid.total_amount, base + fee]));
    await ctx.close();
  }

  check('no page errors', errors.length === 0, errors.join(' | '));
  await browser.close();
  fs.writeFileSync(path.join(OUT, 'results.json'), JSON.stringify(results, null, 2));
  const failed = results.filter((r) => !r.ok);
  console.log(`\n${results.length - failed.length}/${results.length} passed`);
  process.exit(failed.length ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
