// Loyalty points, in a browser (fresh DB from reset_db.sh):
//  1. Admin settings → Rewards: overview, per-service table (earn %, points
//     per ₹100, max use %), campaign editor; saved values reach the API.
//     Staff find a customer and add points.
//  2. Portal checkout as a customer: flight and cab review steps show the
//     points box; using points lowers the total; paying from the wallet
//     charges the lower total; the confirmation shows the points used.
//  3. My account → Rewards & privacy shows balance, rates, campaign, history.
//  4. White-label partner admin: Loyalty points page, run own programme.
//  5. Storefront payment page: points box, use and remove.
//  6. Phone (390 px): no sideways scroll on these pages.
// Screenshots go to RESULTS_DIR/loyalty/. Env: API_URL, FE_URL, SF_URL.
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const API = process.env.API_URL || 'http://127.0.0.1:8010';
const FE = process.env.FE_URL || 'http://127.0.0.1:8020';
const SF = process.env.SF_URL || 'http://127.0.0.1:8030';
const OUT = path.join(process.env.RESULTS_DIR || 'e2e/results', 'loyalty');
fs.mkdirSync(OUT, { recursive: true });
const results = [];
const check = (name, ok, detail = '') => { results.push({ name, ok: !!ok, detail: String(detail).slice(0, 300) }); console.log((ok ? 'PASS ' : 'FAIL ') + name + (ok ? '' : '  -> ' + detail)); };
const money = (t) => parseFloat(String(t).replace(/[^\d.]/g, ''));
const d = (n) => new Date(Date.now() + n * 864e5).toISOString().slice(0, 10);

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

  // ------------------------------------------------------------ 1. admin
  {
    const ctx = await context(browser); const p = await ctx.newPage(); watch(p);
    await portalLogin(p, 'admin@fyndmytrip.com');
    await p.goto(FE + '/admin-settings'); await settle(p);
    await click(p, /^Rewards & alerts$/);
    check('admin: Rewards tab shows the overview', await p.getByText('Points overview').isVisible());
    check('admin: per-service table with 9 services', (await p.locator('[data-testid=ly-services] tbody tr').count()) === 9);
    await p.getByText('Customers earn and use points').click();
    await p.fill('[data-testid=ly-earn-hotel]', '1');
    await p.fill('[data-testid=ly-max-flight]', '30');
    const per100 = await p.locator('[data-testid=ly-services] tbody tr').nth(1).locator('td').nth(3).innerText();
    check('admin: hotel 1% shows 4 points per ₹100 at ₹0.25', per100.trim() === '4', per100);
    await p.click('[data-testid=ly-add-campaign]');
    const camp = p.locator('[data-testid=ly-campaign]').first();
    await camp.locator('input').nth(0).fill('Holiday sale');
    await camp.locator('input').nth(1).fill('2');
    await camp.locator('input').nth(2).fill(d(-1));
    await camp.locator('input').nth(3).fill(d(30));
    await camp.getByRole('button', { name: 'Holidays' }).click();
    await p.click('[data-testid=rewards-save]'); await settle(p);
    check('admin: save says Saved', await p.getByText('Saved.').first().isVisible());
    const s = (await call('GET', '/admin/settings', admin)).j.data.loyalty;
    check('admin: API has enabled, hotel 1%, flight max 30%', s.enabled === true && Number(s.services.hotel.earn_percent) === 1 && Number(s.services.flight.max_redeem_percent) === 30, JSON.stringify(s.services.hotel));
    check('admin: campaign saved for holidays at 2x', s.campaigns.length === 1 && s.campaigns[0].name === 'Holiday sale' && s.campaigns[0].multiplier === 2 && s.campaigns[0].services.join() === 'holiday', JSON.stringify(s.campaigns));
    await p.screenshot({ path: path.join(OUT, '1-admin-rewards.png'), fullPage: true });
    // Find the customer, add points.
    await p.fill('[data-testid=ly-search]', 'customer@fyndmytrip'); await click(p, /^Find$/);
    await click(p, /^Add \/ remove$/);
    await p.fill('input[placeholder="+500 or -200"]', '5000'); await p.fill('input[placeholder^="Reason"]', 'Welcome bonus');
    await click(p, /^Save$/);
    check('admin: points added to the customer', await p.getByText(/New balance 5,000/).isVisible());
    await p.reload(); await settle(p); await click(p, /^Rewards & alerts$/);
    check('admin: overview shows 5,000 points out there', (await p.locator('[data-testid=ly-outstanding]').innerText()).includes('5,000'));
    await ctx.close();
  }

  // ------------------------------------------------------------ 2. portal checkout
  let paidTotal = 0;
  {
    const ctx = await context(browser); const p = await ctx.newPage(); watch(p);
    await portalLogin(p, 'customer@fyndmytrip.com');
    await p.goto(FE + '/flights'); await settle(p);
    await click(p, /^Search flights$/); await click(p, /^Book$/);
    await fillIf(p, '#contact_email', 'e2e@example.com'); await fillIf(p, '#contact_phone', '9876543210');
    await p.fill('#first-name-0', 'Asha'); await p.fill('#last-name-0', 'Rao');
    await click(p, /Continue to seats/); await click(p, /Continue to review/);
    const box = p.locator('[data-testid=points-box]');
    await box.waitFor({ timeout: 10000 }).catch(() => {});
    check('flight review: points box shows', await box.isVisible());
    check('flight review: balance 5,000 points', (await p.locator('[data-testid=points-balance]').innerText()).includes('5,000'));
    check('flight review: earn line shows', await p.locator('[data-testid=points-earn]').isVisible());
    const before = (await call('GET', '/my-bookings', cust.token)).j.data[0];
    await p.fill('[data-testid=points-input]', '400');
    await p.click('[data-testid=points-apply]'); await settle(p);
    check('flight review: 400 points used, ₹100 off', /400 points used: ₹100\.00 off/.test(await p.locator('[data-testid=points-applied]').innerText()));
    const after = (await call('GET', `/flights/bookings/${before.id}`, cust.token)).j.data;
    check('flight review: booking total down by ₹100', Math.abs(Number(before.total_amount) - Number(after.total_amount) - 100) < 0.01, `${before.total_amount} -> ${after.total_amount}`);
    const bodyT = await p.locator('body').innerText();
    check('flight review: side panel shows Points used (400)', /Points used \(400\)/.test(bodyT));
    check('flight review: page shows the new total', bodyT.includes(Number(after.total_amount).toLocaleString('en-IN', { minimumFractionDigits: 2 })) || bodyT.includes(Math.round(Number(after.total_amount)).toLocaleString('en-IN')), after.total_amount);
    await p.screenshot({ path: path.join(OUT, '2-flight-review-points.png'), fullPage: true });
    await p.setViewportSize({ width: 390, height: 844 }); await p.waitForTimeout(400);
    check('flight review (phone): no sideways scroll', await noSideScroll(p));
    await box.screenshot({ path: path.join(OUT, '2b-flight-points-phone.png') });
    await p.setViewportSize({ width: 1366, height: 900 }); await p.waitForTimeout(300);
    paidTotal = Number(after.total_amount);
    await click(p, /^(Pay|Proceed to payment gateway)/);
    await p.getByText(/Booking confirmed/).first().waitFor({ timeout: 15000 }).catch(() => {});
    check('flight: confirmed', await p.getByText(/Booking confirmed/).first().isVisible());
    check('flight confirmation: points used line', (await p.locator('[data-testid=confirm-points]').innerText().catch(() => '')).includes('400 points used'));
    await p.screenshot({ path: path.join(OUT, '3-flight-confirmation.png'), fullPage: true });
    // Cashback may land in the wallet too, so look at the payment debit itself.
    const st = (await call('GET', '/wallet/statement?per_page=10', cust.token)).j.data || [];
    const debit = st.find((e) => String(e.entry_type).toLowerCase() === 'debit');
    check('flight: wallet charged the lower total', debit && Math.abs(Number(debit.amount) - paidTotal) < 0.01, `${debit && debit.amount} vs ${paidTotal}`);
    const lo = (await call('GET', '/loyalty', cust.token)).j.data;
    check('flight: balance now 4,600', lo.points === 4600, lo.points);
    check('flight: points on the way after the trip', lo.pending.points > 0, JSON.stringify(lo.pending));

    // Cab (the other review layout): use the most, then remove.
    await p.goto(FE + '/cabs'); await settle(p);
    await click(p, /^Search cabs$/); await click(p, /^Select$/);
    await fillIf(p, '#contact_email', 'e2e@example.com'); await fillIf(p, '#contact_phone', '9876543210');
    for (let i = 0; i < 4; i++) { if (!(await p.locator(`#passenger-name-${i}`).count())) break; await p.fill(`#passenger-name-${i}`, `Traveller ${i + 1}`); await fillIf(p, `#passenger-age-${i}`, '35'); }
    await click(p, /^Continue to review$/);
    const cbox = p.locator('[data-testid=points-box]');
    await cbox.waitFor({ timeout: 10000 }).catch(() => {});
    check('cab review: points box shows', await cbox.isVisible());
    if (await cbox.isVisible()) {
      const most = cbox.getByText('Use the most');
      if (await most.count()) await most.click();
      await p.click('[data-testid=points-apply]'); await settle(p);
      check('cab review: points applied', await p.locator('[data-testid=points-applied]').isVisible());
      check('cab review: pay summary shows the points line', await p.locator('[data-testid=points-row]').isVisible());
      await p.click('[data-testid=points-remove]'); await settle(p);
      check('cab review: points removed', !(await p.locator('[data-testid=points-applied]').count()) && (await call('GET', '/loyalty', cust.token)).j.data.points === 4600);
    }
    await ctx.close();
  }

  // ------------------------------------------------------------ 3. my rewards
  {
    const ctx = await context(browser, { viewport: { width: 390, height: 844 } }); const p = await ctx.newPage(); watch(p);
    await portalLogin(p, 'customer@fyndmytrip.com');
    const link = p.locator('a').filter({ hasText: 'Rewards & privacy' }).first();
    const href = (await link.count()) ? await link.getAttribute('href') : '/my-account';
    await p.goto(FE + href); await settle(p);
    check('my rewards: balance 4,600 points', (await p.locator('[data-testid=my-points]').innerText().catch(() => '')).includes('4,600'));
    check('my rewards: points on the way', await p.locator('[data-testid=my-points-pending]').isVisible());
    const t = await p.locator('body').innerText();
    check('my rewards: rates per service and campaign', /4 per ₹100/.test(t) && /Holiday sale: 2x points on Holidays/.test(t), t.slice(0, 300));
    check('my rewards: no wallet move when switched off', !/Move to my wallet/.test(t));
    check('my rewards: history shows adjustment and use', /Adjustment/.test(t) && /Used on a booking/.test(t));
    check('my rewards (phone): no sideways scroll', await noSideScroll(p));
    await p.screenshot({ path: path.join(OUT, '4-my-rewards-phone.png'), fullPage: true });
    await ctx.close();
  }

  // ------------------------------------------------------------ 4. partner
  {
    const ctx = await context(browser); const p = await ctx.newPage(); watch(p);
    await portalLogin(p, 'admin@acmetravel.fyndmytrip.com');
    check('partner: menu has Loyalty points', (await p.locator('a[href="/loyalty-programme"]').count()) > 0);
    await p.goto(FE + '/loyalty-programme'); await settle(p);
    check('partner: page shows, on our programme', await p.locator('[data-testid=ly-partner]').isVisible() && await p.locator('[data-testid=ly-mode-master]').isChecked());
    await p.click('[data-testid=ly-mode-own]'); await p.waitForTimeout(300);
    check('partner: own programme editor shows', (await p.locator('[data-testid=ly-services] tbody tr').count()) === 9);
    await p.fill('[data-testid=ly-earn-flight]', '1');
    await p.click('[data-testid=ly-partner-save]'); await settle(p);
    const pa = (await login('admin@acmetravel.fyndmytrip.com')).token;
    const pr = (await call('GET', '/loyalty/programme', pa)).j.data;
    check('partner: API has own programme with flight 1%', pr.mode === 'own' && Number(pr.own.services.flight.earn_percent) === 1, JSON.stringify(pr.own.services?.flight));
    await p.screenshot({ path: path.join(OUT, '5-partner-programme.png'), fullPage: true });
    await p.setViewportSize({ width: 390, height: 844 }); await p.waitForTimeout(400);
    check('partner (phone): no sideways scroll', await noSideScroll(p));
    await p.click('[data-testid=ly-mode-master]'); await p.click('[data-testid=ly-partner-save]'); await settle(p);
    check('partner: back on our programme', (await call('GET', '/loyalty/programme', pa)).j.data.mode === 'master');
    await ctx.close();
  }

  // ------------------------------------------------------------ 5. storefront
  {
    const search = (await call('POST', '/flights/search', cust.token, { origin: 'DEL', destination: 'BOM', departure_date: d(12) })).j.data;
    const o = search.legs[0].offers[0];
    const hold = await call('POST', '/flights/bookings', cust.token, { legs: [{ supplier_code: o.supplier_code, external_id: o.external_id, segments: o.segments }], travel_date: d(12), contact_email: 'e2e@example.com', contact_phone: '9876543210', passengers: [{ first_name: 'Jane', last_name: 'Doe', gender: 'female' }] });
    const bid = hold.j.data?.id;
    check('storefront: flight held via API', !!bid, JSON.stringify(hold.j).slice(0, 200));
    const ctx = await context(browser, { viewport: { width: 390, height: 844 } });
    await ctx.addInitScript(([tok, user]) => { sessionStorage.setItem('fmt:token', JSON.stringify(tok)); sessionStorage.setItem('fmt:user', JSON.stringify(user)); }, [cust.token, cust.user]);
    const p = await ctx.newPage(); watch(p);
    await p.goto(`${SF}/#/payment/flight/${bid}`); await settle(p, 1200);
    const pb = p.locator('.pts-box');
    check('storefront: points box on payment', await pb.isVisible().catch(() => false));
    if (await pb.isVisible().catch(() => false)) {
      const inp = pb.locator('input');
      if (await inp.count()) await inp.first().fill('300');
      await pb.locator('button').filter({ hasText: /Use|Apply/ }).first().click(); await settle(p, 1000);
      const b2 = (await call('GET', `/flights/bookings/${bid}`, cust.token)).j.data;
      check('storefront: 300 points used (₹75 off)', Number(b2.loyalty_points_used) === 300 && Number(b2.loyalty_discount) === 75, `${b2.loyalty_points_used} ${b2.loyalty_discount}`);
      check('storefront: summary shows Points used', /Points used/.test(await p.locator('body').innerText()));
      check('storefront (phone): no sideways scroll', await noSideScroll(p));
      await p.screenshot({ path: path.join(OUT, '6-storefront-payment-phone.png'), fullPage: true });
      const rm = p.locator('.pts-box button').filter({ hasText: /Remove/ });
      if (await rm.count()) { await rm.first().click(); await settle(p, 800); }
      check('storefront: points removed again', Number((await call('GET', `/flights/bookings/${bid}`, cust.token)).j.data.loyalty_points_used) === 0);
    }
    await ctx.close();
  }

  check('no page errors', errors.length === 0, errors.join(' | '));
  await browser.close();
  fs.writeFileSync(path.join(OUT, 'results.json'), JSON.stringify(results, null, 2));
  const failed = results.filter((r) => !r.ok);
  console.log(`\n${results.length - failed.length}/${results.length} passed`);
  process.exit(failed.length ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
