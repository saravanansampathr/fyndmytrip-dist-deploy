const { chromium } = require('playwright');
const { execFileSync } = require('child_process');
// Booking activity and accounts in the browser (Dec 26):
//   1. a super admin sets the supplier refunds email and the Cashfree charge (Booking accounts → Settings)
//   2. the customer books two flights; booking A is paid from the wallet, booking B on Cashfree (test mode)
//   3. A is cancelled with a refund to the wallet; B is cancelled from My bookings (phone) choosing
//      "the card / UPI I paid with"
//   4. staff open B's activity: milestones, supplier response time, refund in progress to the card;
//      they mark it done with the gateway reference
//   5. staff open A's activity: refund to the wallet done, supplier refund due; they record what the
//      supplier paid back (₹100 less: the rest shows as the supplier's charge)
//   6. Booking accounts: totals, list, supplier dues, settings; activity page on a phone
// Screenshots: $RESULTS_DIR/shots/ba-*.png. Run after e2e/reset_db.sh with the API and portal started as in
// e2e/run.sh; BACKEND_DIR and E2E_DB as there.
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
  page.on('dialog', d => d.accept(d.type() === 'prompt' ? 'E2E check' : undefined));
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
const shot = (page, n) => page.screenshot({ path: `${OUT}/shots/ba-${n}.png`, fullPage: true }).catch(() => {});
function tinker(code) {
  return execFileSync('php', ['artisan', 'tinker', '--execute=' + code], { cwd: process.env.BACKEND_DIR, env: { ...process.env, DB_CONNECTION: 'sqlite', DB_DATABASE: process.env.E2E_DB, CACHE_STORE: 'file' } }).toString();
}

async function bookFlight(tok, days) {
  const s = await api(tok, 'POST', '/flights/search', { origin: 'DEL', destination: 'BOM', departure_date: day(days), adults: 1 });
  const o = s.json?.data?.legs?.[0]?.offers?.[0];
  const h = await api(tok, 'POST', '/flights/bookings', { legs: [{ supplier_code: o.supplier_code, external_id: o.external_id, segments: o.segments }], travel_date: day(days),
    passengers: [{ first_name: 'Asha', last_name: 'Rao', passenger_type: 'adult', gender: 'female' }], contact_email: 'asha@example.com', contact_phone: '9876543210' });
  const b = h.json?.data;
  const c = await api(tok, 'POST', `/flights/bookings/${b.id}/confirm`, { wallet_amount: String(b.total_amount ?? b.gross_amount) });
  return c.json?.data || { id: b?.id, status: 'error ' + c.status };
}

(async () => {
  // CHROMIUM_PATH: a Chromium of your own when Playwright's download is not available.
  const browser = await chromium.launch(process.env.CHROMIUM_PATH ? { executablePath: process.env.CHROMIUM_PATH, args: ['--no-sandbox', '--disable-gpu', '--no-zygote'] } : {});
  const adminTok = await login(ADMIN), custTok = await login(CUSTOMER);
  check('admin and customer can sign in', !!adminTok && !!custTok);

  // ---- 1. settings ----
  const set = await api(adminTok, 'PUT', '/admin/booking-accounts/settings', { supplier_emails: { MOCKAIR: 'refunds@mockair.example', MOCKAIR2: 'refunds@mockair.example' }, gateway_charge_percent: { cashfree: 1.9 }, supplier_refund_days: 7 });
  check('super admin saves Booking accounts settings', set.status === 200, set.status + JSON.stringify(set.json).slice(0, 200));

  // The staff alert list gets a line at every money step.
  tinker(`app(App\\Domains\\Settings\\Services\\SettingsService::class)->put('monitoring', ['alert_emails' => ['ops@fyndmytrip.example']]); echo 'ok';`);

  // ---- 2. two flights ----
  const A = await bookFlight(custTok, 15), B = await bookFlight(custTok, 18);
  check('booking A ticketed (wallet)', A.status === 'ticketed', JSON.stringify(A).slice(0, 200));
  check('booking B ticketed', B.status === 'ticketed', JSON.stringify(B).slice(0, 200));
  // B was paid on Cashfree in test mode, not from the wallet.
  tinker(`$b=App\\Domains\\Booking\\Models\\Booking::withoutTenantScope()->find(${B.id}); $w=App\\Domains\\Wallet\\Models\\Wallet::where('owner_type','user')->where('owner_id',$b->created_by_user_id)->first();` +
    `App\\Domains\\Wallet\\Models\\WalletLedgerEntry::where('reference_type','booking_payment')->where('reference_id',$b->id)->delete(); $w->increment('balance',$b->total_amount);` +
    `$p=App\\Domains\\Payments\\Models\\PaymentTransaction::withoutTenantScope()->create(['booking_id'=>$b->id,'tenant_id'=>$b->tenant_id,'gateway'=>'cashfree','method'=>'upi','amount'=>$b->total_amount,'status'=>'initiated','gateway_order_id'=>'order_e2e_${B.id}','is_live'=>false]);` +
    `$p->created_at=now()->subMinutes(3); $p->save(); $p->update(['status'=>'success','gateway_payment_id'=>'cf_pay_e2e_${B.id}']); echo 'ok';`);

  // ---- 3. cancel A to the wallet (API), B to the card from My bookings (phone) ----
  const qa = await api(custTok, 'GET', `/my-bookings/${A.id}/cancellation-quote`);
  check('wallet-paid booking offers only a wallet refund', JSON.stringify(qa.json?.data?.refund_options) === '["wallet"]', JSON.stringify(qa.json?.data?.refund_options));
  const ca = await api(custTok, 'POST', `/my-bookings/${A.id}/cancel`, { refund_to: 'wallet', reason: 'Plans changed' });
  check('A cancelled, refund to the wallet', ca.status === 200 && /wallet/i.test(ca.json?.message || ''), ca.status + ' ' + (ca.json?.message || ''));

  const cu = await session(browser, CUSTOMER, { width: 390, height: 844 });
  await go(cu.page, '/my-bookings');
  const row = cu.page.locator('tr, [role=row], li', { hasText: B.booking_code }).first();
  let opened = false;
  for (const sel of ['[data-testid=booking-cancel]', 'button:has-text("Cancel")']) {
    const b = row.locator(sel);
    if (await b.count()) { await b.first().click(); opened = true; break; }
  }
  await cu.page.waitForTimeout(1000);
  const inDetail = cu.page.getByRole('button', { name: /^Cancel booking$/ });
  if (await inDetail.count()) { await inDetail.first().click(); await cu.page.waitForTimeout(1200); }
  const choice = cu.page.locator('[data-testid=refund-to]');
  check('cancel dialog asks where the refund should go', opened && await choice.count() === 1, 'opened=' + opened);
  if (await choice.count()) await choice.locator('input[value=source]').check();
  await shot(cu.page, '01-phone-refund-choice');
  await cu.page.locator('[data-testid=cancel-quote]').getByRole('button', { name: /Yes, cancel booking/ }).click().catch(() => {});
  await cu.page.waitForTimeout(1500);
  const doneTxt = await cu.page.locator('[data-testid=trip-action-done]').innerText().catch(() => '');
  check('B cancelled with a refund to the card / UPI', /card(,| \/) UPI/i.test(doneTxt), doneTxt);
  await shot(cu.page, '02-phone-cancelled-to-card');

  // ---- 4. staff: B's activity, refund to source ----
  const ad = await session(browser, ADMIN);
  await go(ad.page, `/booking-activity?id=${B.id}`);
  const txtB = await ad.page.locator('.ba').innerText().catch(() => '');
  check('B activity: milestones, supplier response time, Cashfree payment', /Milestones/.test(txtB) && /answered in/.test(txtB) && /Cashfree/i.test(txtB), txtB.slice(0, 300));
  check('B activity: refund in progress to the card', /Refund started to the card/.test(txtB) && /Processing/i.test(txtB), txtB.slice(0, 300));
  await shot(ad.page, '03-activity-refund-to-card-processing');
  await ad.page.fill(`[data-ba-ref]`, 'CF-RFND-E2E-1');
  await ad.page.getByRole('button', { name: 'Mark done' }).click();
  await ad.page.waitForTimeout(1500);
  const txtB2 = await ad.page.locator('.ba').innerText().catch(() => '');
  check('staff mark the card refund done with its reference', /Refund completed to the card/.test(txtB2) && /CF-RFND-E2E-1/.test(txtB2), txtB2.slice(0, 300));
  await shot(ad.page, '04-activity-refund-to-card-done');

  // ---- 5. A's activity: wallet refund done, supplier refund due → received ----
  await go(ad.page, `/booking-activity?id=${A.id}`);
  const txtA = await ad.page.locator('.ba').innerText().catch(() => '');
  check('A activity: refund credited to the wallet, supplier refund due', /Refund completed to the customer's wallet/.test(txtA) && /Refund from supplier/.test(txtA), txtA.slice(0, 300));
  check('A activity: supplier emailed and staff told', /Supplier: booking cancelled|supplier cancellation/i.test(txtA) && /money step/i.test(txtA), (txtA.match(/Email[^\n]*/g) || []).join(' | ').slice(0, 400));
  await shot(ad.page, '05-activity-refund-to-wallet');
  await ad.page.getByRole('button', { name: 'Record refund received' }).click();
  const amt = ad.page.locator('form[data-ba=settle] input[name=amount]');
  const expected = Number(await amt.inputValue());
  await amt.fill(String((expected - 100).toFixed(2)));
  await ad.page.fill('form[data-ba=settle] input[name=reference]', 'MOCKAIR-CN-4471');
  await ad.page.locator('form[data-ba=settle] button[type=submit]').click();
  await ad.page.waitForTimeout(1500);
  const txtA2 = await ad.page.locator('.ba').innerText().catch(() => '');
  check('supplier refund recorded, ₹100 shows as kept by the supplier', /Refund received/.test(txtA2) && /Kept by the supplier/.test(txtA2) && /MOCKAIR-CN-4471/.test(txtA2), txtA2.slice(0, 400));
  await shot(ad.page, '06-activity-supplier-refund-received');

  // ---- 5b. wide screen: both columns end with the screen and scroll on their own ----
  const fit = await ad.page.evaluate(() => {
    const g = document.querySelector('.ba-grid.ba-fit');
    if (!g) return { ok: false, why: 'no fitted grid' };
    const sc = document.scrollingElement, cols = [...g.children];
    return { ok: true, bottom: Math.round(g.getBoundingClientRect().bottom), view: innerHeight, pageGrows: sc.scrollHeight - sc.clientHeight,
      leftScrolls: cols[0].scrollHeight > cols[0].clientHeight, colsSame: cols[0].clientHeight === cols[1].clientHeight };
  });
  check('wide screen: timeline and money columns end with the screen, page does not grow', fit.ok && fit.bottom <= fit.view && fit.pageGrows <= 2 && fit.colsSame, JSON.stringify(fit));
  check('wide screen: long timeline scrolls inside its column', fit.leftScrolls, JSON.stringify(fit));
  await ad.page.screenshot({ path: `${OUT}/shots/ba-06b-activity-fits-screen.png` }).catch(() => {});
  await ad.page.locator('.ba-grid.ba-fit > div').first().evaluate(c => { c.scrollTop = c.scrollHeight; });
  await ad.page.screenshot({ path: `${OUT}/shots/ba-06c-timeline-scrolled.png` }).catch(() => {});

  // ---- 5c. staff without the accounts right: whole history, no supplier cost / selling price / profit ----
  const staffTok = await login('staff@fyndmytrip.com');
  const sv = await api(staffTok, 'GET', `/admin/bookings/${A.id}/activity`);
  const svj = JSON.stringify(sv.json || {});
  check('staff (no accounts right): activity opens with supplier calls, no money statement', sv.status === 200 && sv.json?.data?.level === 'team' && sv.json?.data?.accounts === null && /answered in/.test(svj), sv.status + ' ' + svj.slice(0, 200));
  check('staff (no accounts right): no supplier cost, margin or supplier money anywhere', !/supplier_net|margin|"cost"|Refund received from|Paid supplier/.test(svj), svj.slice(0, 300));
  const sa = await api(staffTok, 'GET', '/admin/booking-accounts');
  const sp = await api(staffTok, 'GET', '/business-reports/profit');
  check('staff (no accounts right): Booking accounts and profit report refused', sa.status === 403 && sp.status === 403, sa.status + '/' + sp.status);
  const st = await session(browser, 'staff@fyndmytrip.com');
  await go(st.page, `/booking-activity?id=${A.id}`);
  const txtS = await st.page.locator('.ba').innerText().catch(() => '');
  check('staff screen: no Money in and out or Supplier card, says who can see it', !/Money in and out|Supplier lines|Margin/.test(txtS) && /only to the accounts team/.test(txtS), txtS.slice(0, 300));
  await st.page.screenshot({ path: `${OUT}/shots/ba-06d-staff-view.png` }).catch(() => {});
  await go(st.page, '/booking-accounts');
  const txtSA = await st.page.locator('.ba').innerText().catch(() => '');
  check('staff screen: Booking accounts explains the accounts right', /needs? the accounts right/.test(txtSA), txtSA.slice(0, 200));

  // ---- 5d. traveller: own trip steps only ----
  const mt = await api(custTok, 'GET', `/my-bookings/${A.id}/manage`);
  const mtj = JSON.stringify(mt.json?.data?.activity || []);
  check('traveller: trip steps with payment and refund, nothing from the supplier', mt.status === 200 && /Booking started/.test(mtj) && /Refund completed to your wallet/.test(mtj) && !/MOCKAIR|Supplier|supplier_net|margin|Staff money/.test(mtj), mt.status + ' ' + mtj.slice(0, 300));
  const ca2 = await api(custTok, 'GET', `/admin/bookings/${A.id}/activity`);
  check('traveller: back-office activity page refused', ca2.status === 403, ca2.status);
  await go(cu.page, `/manage-trip/${A.id}`);
  const txtM = await cu.page.locator('[data-testid=mt-activity]').innerText().catch(() => '');
  check('traveller screen: Manage trip shows the booking timeline', /Booking started/.test(txtM) && /Refund completed to your wallet/.test(txtM), txtM.slice(0, 200));
  await cu.page.locator('[data-testid=mt-activity]').scrollIntoViewIfNeeded().catch(() => {});
  await cu.page.screenshot({ path: `${OUT}/shots/ba-06e-traveller-manage-trip.png` }).catch(() => {});

  // ---- 5e. booking ID opens the booking; payment history with mode and gateway charge ----
  // The dashboard's "Recent flight bookings" (the list in his screenshot), as the traveller sees it on a computer.
  const cd = await session(browser, CUSTOMER);
  await go(cd.page, '/dashboard');
  const idLink = cd.page.locator('[data-x=fmt-booking-links] a').first();
  const idHref = await idLink.getAttribute('href').catch(() => null);
  check('Recent flight bookings: booking ID is a link to the booking', /^\/manage-trip\/\d+$/.test(idHref || ''), idHref);
  if (idHref) {
    await cd.page.screenshot({ path: `${OUT}/shots/ba-06f-dashboard-booking-id-link.png` }).catch(() => {});
    await idLink.click(); await cd.page.waitForTimeout(1800);
    const txtMt = await cd.page.locator('[data-testid=manage-trip-page]').innerText().catch(() => '');
    check('clicking the booking ID opens the trip with its ticket and payments', /Payments/.test(txtMt) && await cd.page.locator('[data-testid=mt-payments]').count() === 1, txtMt.slice(0, 200));
    check('traveller: no gateway charge and no staff link on the trip page', !/Gateway charge/.test(txtMt) && await cd.page.locator('[data-testid=mt-activity-link]').count() === 0, txtMt.slice(0, 200));
    await cd.page.locator('[data-testid=mt-payments]').scrollIntoViewIfNeeded().catch(() => {});
    await cd.page.screenshot({ path: `${OUT}/shots/ba-06g-trip-payments-traveller.png` }).catch(() => {});
  }
  await go(ad.page, `/manage-trip/${B.id}`);
  check('staff trip page: payments with gateway charge and a link to the activity page', /Gateway charge \(MDR\)/.test(await ad.page.locator('[data-testid=mt-payments]').innerText().catch(() => '')) && await ad.page.locator('[data-testid=mt-activity-link]').count() === 1);
  await ad.page.locator('[data-testid=mt-payments]').scrollIntoViewIfNeeded().catch(() => {});
  await ad.page.screenshot({ path: `${OUT}/shots/ba-06h-trip-payments-admin.png` }).catch(() => {});
  await go(ad.page, `/booking-activity?id=${B.id}`);
  const payTxt = await ad.page.locator('[data-ba-card=payments]').innerText().catch(() => '');
  check('activity: payments card with gateway, mode and gateway charge (MDR + GST)', /Cashfree/i.test(payTxt) && /Gateway charge \(MDR\)/.test(payTxt), payTxt.slice(0, 300));
  const stPay = await api(staffTok, 'GET', `/admin/bookings/${B.id}/activity`);
  check('staff: payments without gateway charge', Array.isArray(stPay.json?.data?.payments) && stPay.json.data.payments.length > 0 && !JSON.stringify(stPay.json.data.payments).includes('mdr'), JSON.stringify(stPay.json?.data?.payments || []).slice(0, 200));
  const rep = await api(adminTok, 'GET', '/reports/payments');
  check('payments report: mode and gateway charge for super admin', (rep.json?.data || []).some(r => r.mdr_total !== undefined && 'mode' in r), JSON.stringify(rep.json?.data?.[0] || {}).slice(0, 200));

  // ---- 6. Booking accounts ----
  await go(ad.page, '/booking-accounts');
  const txtL = await ad.page.locator('.ba').innerText().catch(() => '');
  check('Booking accounts lists both bookings with totals', txtL.includes(A.booking_code) && txtL.includes(B.booking_code) && /Received from customers/.test(txtL), txtL.slice(0, 300));
  await shot(ad.page, '07-accounts-list');
  await ad.page.getByRole('tab', { name: 'Supplier dues' }).click(); await ad.page.waitForTimeout(1200);
  const txtD = await ad.page.locator('.ba').innerText().catch(() => '');
  check('Supplier dues shows B\'s refund still due from MOCKAIR', txtD.includes(B.booking_code) && /MOCKAIR/.test(txtD), txtD.slice(0, 300));
  await shot(ad.page, '08-accounts-supplier-dues');
  await ad.page.getByRole('tab', { name: 'Settings' }).click(); await ad.page.waitForTimeout(1200);
  check('Settings show the saved supplier email', await ad.page.locator('input[name="se:MOCKAIR"]').inputValue() === 'refunds@mockair.example');
  await shot(ad.page, '09-accounts-settings');

  const ph = await session(browser, ADMIN, { width: 390, height: 844 });
  await go(ph.page, `/booking-activity?id=${A.id}`);
  const wide = await ph.page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  check('activity page fits a phone (no sideways scroll)', wide <= 2, wide);
  await shot(ph.page, '10-phone-activity');

  const errs = [...cu.st.errors, ...ad.st.errors, ...ph.st.errors, ...st.st.errors, ...cd.st.errors];
  check('no page errors', errs.length === 0, errs.join(' | '));
  await browser.close();
  require('fs').writeFileSync(OUT + '/booking_accounts_e2e.json', JSON.stringify(results, null, 1));
  const failed = results.filter(r => !r.ok).length;
  console.log(`${results.length - failed}/${results.length} passed`);
  process.exit(failed ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
