const { chromium } = require('playwright');
// Supplier routing: two demo flight suppliers sell the same flights; each
// flight is listed once at the cheaper one, the admin switches a supplier
// off per service, limits it to one airline, compares prices live and sees
// recommendations, and a booking goes to the winning supplier. Run via e2e/run.sh.
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
const results = []; const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 300) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
async function open(browser, viewport) {
  const ctx = await browser.newContext({ viewport: viewport || { width: 1440, height: 900 }, deviceScaleFactor: viewport ? 2 : 1 });
  const page = await ctx.newPage(); const errors = [];
  page.on('pageerror', e => errors.push('pageerror: ' + e.message));
  await page.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers['host'];
    try { const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
  });
  return { ctx, page, errors };
}
async function login(page, email) {
  await page.goto(FE + '/login'); await page.fill('input[type=email]', email); await page.fill('input[type=password]', 'password');
  await Promise.all([page.waitForLoadState('networkidle'), page.click('button[type=submit]')]); await page.waitForTimeout(800);
}
async function apiToken(email) {
  const r = await fetch(API + '/api/auth/login', { method: 'POST', headers: { 'content-type': 'application/json', accept: 'application/json' }, body: JSON.stringify({ email, password: 'password' }) });
  const j = await r.json(); return j.token || j.data?.token || j.access_token;
}
const day = n => new Date(Date.now() + n * 864e5).toISOString().slice(0, 10);
async function api(token, method, path, body) {
  const r = await fetch(API + '/api' + path, { method, headers: { 'content-type': 'application/json', accept: 'application/json', authorization: 'Bearer ' + token }, body: body ? JSON.stringify(body) : undefined });
  return { status: r.status, json: await r.json().catch(() => ({})) };
}
const flights = async (token, n = 12) => (await api(token, 'POST', '/flights/search', { origin: 'DEL', destination: 'BOM', departure_date: day(n) })).json.data?.legs?.[0]?.offers || [];
const fkey = o => String(o.flight_number).replace(/[^A-Z0-9]/gi, '') + '@' + (o.segments?.[0]?.departure_at || '').slice(0, 16) + o.is_refundable + o.baggage_allowance_kg;
const seen = (page, text) => page.waitForSelector(`text=${text}`, { timeout: 8000 }).then(() => true, () => false);
(async () => {
  require('fs').mkdirSync(OUT + '/shots', { recursive: true });
  const browser = await chromium.launch();
  const cust = await apiToken('customer@fyndmytrip.com');

  // Six searches so the recommendations have enough comparisons.
  for (const n of [12, 13, 14, 15, 16, 17]) await flights(cust, n);
  let offers = await flights(cust);
  const codes = [...new Set(offers.map(o => o.supplier_code))].sort();
  // Customers see stand-in supplier codes (which suppliers we use stays private).
  check('both demo flight suppliers in one result list', codes.length === 2 && codes.every(c => /^sp_[0-9a-f]{10}$/.test(c)), codes);
  const keys = offers.map(fkey);
  check('each flight listed once', new Set(keys).size === keys.length, `${keys.length} offers, ${new Set(keys).size} unique`);
  const merged = offers.filter(o => o.compared_suppliers === 2);
  check('shared flights compared', merged.length > 0, merged.length);
  check('customers do not see supplier prices', offers.every(o => !('price_comparison' in o) && !('net_amount' in o)));

  // Book one shared flight: it goes to the supplier that was listed.
  const pick = merged[0];
  const hold = await api(cust, 'POST', '/flights/bookings', { legs: [{ supplier_code: pick.supplier_code, external_id: pick.external_id, segments: pick.segments }], travel_date: day(12), passengers: [{ first_name: 'Asha', last_name: 'Rao', gender: 'female' }] });
  check('hold created', hold.status === 201, hold.status + ' ' + JSON.stringify(hold.json).slice(0, 200));
  check('booked with the listed (cheaper) supplier', hold.json.data?.supplier_code === pick.supplier_code, hold.json.data?.supplier_code);

  let { ctx, page, errors } = await open(browser);
  await login(page, 'admin@fyndmytrip.com');
  check('menu has Supplier routing', await seen(page, 'Supplier routing'));
  await page.goto(FE + '/supplier-routing'); await page.waitForLoadState('networkidle');
  check('page loads', await seen(page, 'Flights: how suppliers are used'));
  const sup = c => page.locator(`[data-sr-supplier="${c}"]`);
  check('demo supplier B live', (await sup('MOCKAIR2').locator('[data-status=live]').count()) === 1);
  check('Akbar shown waiting for API docs', (await sup('AKBAR').locator('[data-status=waiting_for_api]').count()) === 1);
  check('recommendation shown', await seen(page, 'comparisons'));
  await page.screenshot({ path: OUT + '/shots/supplier-routing-flights.png', fullPage: true });

  // Switch demo supplier B off for flights.
  await page.locator('[data-testid=sr-on-MOCKAIR2]').uncheck();
  await page.click('[data-testid=sr-save]'); check('saves', await seen(page, 'Flights routing saved'));
  offers = await flights(cust, 20);
  check('switched-off supplier no longer used', offers.length > 0 && offers.every(o => o.supplier_code === 'MOCKAIR'), [...new Set(offers.map(o => o.supplier_code))]);

  // Back on, but only for BlueNest Air (BN).
  await page.locator('[data-testid=sr-on-MOCKAIR2]').check();
  await page.fill('[data-testid=sr-include-MOCKAIR2]', 'BN');
  await page.click('[data-testid=sr-save]'); await page.waitForTimeout(700);
  // Mock fares are fixed per date and supplier B is listed only where it is
  // cheaper, so on some dates B wins no BlueNest flight at all (this check
  // failed on such a date). Use the first day from +21 where B is listed.
  for (let n = 21; n < 45; n++) { offers = await flights(cust, n); if (offers.some(o => o.supplier_code === 'MOCKAIR2')) break; }
  const bOffers = offers.filter(o => o.supplier_code === 'MOCKAIR2');
  check('airline rule: supplier B only sells BN', bOffers.length > 0 && bOffers.every(o => String(o.flight_number).startsWith('BN')), bOffers.map(o => o.flight_number));
  await page.fill('[data-testid=sr-include-MOCKAIR2]', ''); await page.click('[data-testid=sr-save]'); await page.waitForTimeout(700);

  // Live comparison.
  await page.fill('[data-testid=sr-cmp-origin]', 'DEL');
  await page.click('[data-testid=sr-compare]');
  check('comparison table', await page.waitForSelector('[data-testid=sr-compare-result] table', { timeout: 10000 }).then(() => true, () => false));
  check('comparison marks the listed supplier', (await page.locator('[data-testid=sr-compare-result] >> text=listed').count()) > 0);
  await page.locator('[data-testid=sr-compare-result]').scrollIntoViewIfNeeded();
  await page.screenshot({ path: OUT + '/shots/supplier-routing-compare.png', fullPage: true });

  await page.click('[data-testid=sr-tab-hotel]');
  check('hotels tab', await seen(page, 'Hotels: how suppliers are used'));
  check('OYO listed for hotels', (await sup('OYO').count()) === 1);
  await page.screenshot({ path: OUT + '/shots/supplier-routing-hotels.png', fullPage: false });
  check('no page errors (admin)', errors.length === 0, errors.join(' | '));
  await ctx.close();

  ({ ctx, page, errors } = await open(browser));
  await login(page, 'admin@acmetravel.fyndmytrip.com');
  await page.goto(FE + '/supplier-routing'); await page.waitForLoadState('networkidle');
  check('partner admin sees the page', await seen(page, 'Flights: how suppliers are used'));
  check('no page errors (partner)', errors.length === 0, errors.join(' | '));
  await ctx.close();

  ({ ctx, page, errors } = await open(browser, { width: 390, height: 844 }));
  await login(page, 'admin@fyndmytrip.com');
  await page.goto(FE + '/supplier-routing'); await page.waitForLoadState('networkidle'); await seen(page, 'Flights: how suppliers are used');
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  check('phone: no sideways scroll', overflow <= 1, overflow);
  await page.screenshot({ path: OUT + '/shots/supplier-routing-phone.png', fullPage: false });
  check('no page errors (phone)', errors.length === 0, errors.join(' | '));
  await ctx.close();

  await browser.close();
  require('fs').writeFileSync(OUT + '/ui_supplier_routing_results.json', JSON.stringify(results, null, 2));
  const failed = results.filter(r => !r.ok).length; console.log(`${results.length - failed}/${results.length} passed`); process.exit(failed ? 1 : 0);
})();
