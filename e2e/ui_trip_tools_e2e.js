const { chromium } = require('playwright');
// Saved travellers + Manage trip: a customer saves a traveller, picks them on
// the flight traveller step (fills names), opens Manage on a ticketed flight
// (web check-in open, airline links), raises a date change (lands in the
// support desk) and sees the refund tracker after cancelling. Run via e2e/run.sh.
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
async function ticketedFlight(token, n) {
  // n === 1 means "check-in open now": the first departure 9 to 30 hours away (offer times are India time, read here as UTC) (today or tomorrow), whatever the time of day.
  let offers = [];
  for (const d of (n === 1 ? [day(0), day(1)] : [day(n)])) offers = offers.concat((await api(token, 'POST', '/flights/search', { origin: 'DEL', destination: 'BOM', departure_date: d })).json.data?.legs?.[0]?.offers || []);
  const t = x => new Date(x.segments[0].departure_at).getTime();
  const o = (n === 1 ? offers.filter(x => t(x) > Date.now() + 9 * 36e5 && t(x) < Date.now() + 30 * 36e5).sort((a, b) => t(a) - t(b))[0] : null)
    || offers.find(x => t(x) > Date.now() + 3 * 36e5) || offers[offers.length - 1];
  const travel = o.segments[0].departure_at.slice(0, 10);
  const hold = await api(token, 'POST', '/flights/bookings', { legs: [{ supplier_code: o.supplier_code, external_id: o.external_id, segments: o.segments }], travel_date: travel, passengers: [{ title: 'Mr', first_name: 'Ravi', last_name: 'Kumar', gender: 'male' }], contact_email: 'customer@fyndmytrip.com', contact_phone: '9876543210' });
  const id = hold.json.data?.id;
  const total = hold.json.data?.total_amount || hold.json.data?.gross_amount;
  const conf = await api(token, 'POST', `/flights/bookings/${id}/confirm`, { wallet_amount: total });
  return { id, status: conf.status, body: conf.json };
}
const seen = (page, text) => page.waitForSelector(`text=${text}`, { timeout: 8000 }).then(() => true, () => false);
(async () => {
  require('fs').mkdirSync(OUT + '/shots', { recursive: true });
  const browser = await chromium.launch();
  const cust = await apiToken('customer@fyndmytrip.com');
  const soon = await ticketedFlight(cust, 1);
  check('flight departing tomorrow paid', soon.status === 200, soon.status + ' ' + JSON.stringify(soon.body).slice(0, 200));
  const later = await ticketedFlight(cust, 20);
  check('flight in 20 days paid', later.status === 200, later.status);

  let { ctx, page, errors } = await open(browser);
  await login(page, 'customer@fyndmytrip.com');

  // Saved travellers page.
  await page.goto(FE + '/my-travellers'); await page.waitForLoadState('networkidle');
  check('travellers page loads', await seen(page, 'Saved travellers'));
  check('past passenger suggested', await page.locator('[data-testid=tt-suggestions] >> text=Ravi Kumar').count() === 1);
  await page.click('[data-testid=tt-add]');
  await page.selectOption('[data-testid=tt-form] select >> nth=0', 'Mrs');
  await page.fill('[data-testid=tt-first]', 'Asha'); await page.fill('[data-testid=tt-last]', 'Rao');
  await page.fill('[data-testid=tt-dob]', '1991-05-14'); await page.fill('[data-testid=tt-passport]', 'P7654321');
  await page.click('text=+ Add frequent flyer number');
  await page.fill('input[aria-label="Airline code"]', '6E'); await page.fill('input[aria-label="Membership number"]', 'IG998877');
  await page.click('[data-testid=tt-save]');
  check('traveller saved', await seen(page, 'Mrs Asha Rao'));
  check('passport masked on the card', await seen(page, '••••4321'));
  await page.click('[data-testid=tt-suggestions] >> text=Ravi Kumar'); await page.click('[data-testid=tt-save]');
  await page.waitForTimeout(800);
  check('suggestion saved in one click', (await page.locator('[data-testid=tt-card]').count()) === 2, await page.locator('[data-testid=tt-card]').count());
  await page.screenshot({ path: OUT + '/shots/tt-01-saved-travellers.png', fullPage: true });

  // Picker on the flight traveller step.
  await page.goto(FE + '/flights'); await page.waitForLoadState('networkidle');
  await page.getByRole('button', { name: /^Search flights$/ }).first().click(); await page.waitForTimeout(1500);
  await page.getByRole('button', { name: /^Book$/ }).first().click(); await page.waitForTimeout(1500);
  await page.click('#first-name-0');
  const picker = await page.waitForSelector('[data-testid=tt-picker]', { timeout: 6000 }).then(() => true, () => false);
  check('saved traveller picker opens on the name box', picker);
  if (picker) {
    await page.screenshot({ path: OUT + '/shots/tt-02-checkout-picker.png' });
    await page.locator('[data-testid=tt-picker] button', { hasText: 'Asha Rao' }).dispatchEvent('mousedown');
    await page.waitForTimeout(300);
    check('first and last name filled', (await page.inputValue('#first-name-0')) === 'Asha' && (await page.inputValue('#last-name-0')) === 'Rao', (await page.inputValue('#first-name-0')) + ' ' + (await page.inputValue('#last-name-0')));
  }

  // Manage trip from My Trips.
  await page.goto(FE + '/my-bookings'); await page.waitForLoadState('networkidle');
  check('Manage button on My Trips rows', (await page.locator('[data-testid=manage-trip-link]').count()) >= 2);
  await page.goto(FE + '/manage-trip/' + soon.id); await page.waitForLoadState('networkidle');
  check('manage page loads', await seen(page, 'Check-in and flight status'));
  check('web check-in open for tomorrow', await seen(page, 'Web check-in is open'));
  const fsLinks = await page.locator('a', { hasText: 'Flight status' }).allTextContents();
  // One link per flight: a connecting itinerary (DEL → HYD → BOM) shows one card per leg.
  const legs = await page.locator('[data-testid=mt-flight]').count();
  check('flight status link on every flight', legs >= 1 && fsLinks.length === legs, `${fsLinks.length} links, ${legs} flights`);
  await page.selectOption('[data-testid=mt-change-form] select >> nth=0', 'date_change');
  await page.fill('[data-testid=mt-new-date]', day(4)); await page.fill('[data-testid=mt-details]', 'Please move me to a later flight, same route.');
  await page.click('[data-testid=mt-send]');
  check('change request sent', await seen(page, 'Request sent'));
  check('request listed', await page.waitForSelector('[data-testid=mt-requests] >> text=Change travel date', { timeout: 8000 }).then(() => true, () => false));
  await page.screenshot({ path: OUT + '/shots/tt-03-manage-trip.png', fullPage: true });
  const staff = await apiToken('admin@fyndmytrip.com');
  const tickets = await api(staff, 'GET', '/support-tickets?per_page=50');
  check('request reaches the support desk as date change', JSON.stringify(tickets.json).includes('date_change'), tickets.status);

  await page.goto(FE + '/manage-trip/' + later.id); await page.waitForLoadState('networkidle');
  check('check-in not open yet for later flight', await seen(page, 'Opens'));

  // Cancel the later flight -> refund tracker.
  const c = await api(cust, 'POST', `/my-bookings/${later.id}/cancel`, { reason: 'Plans changed' });
  check('cancelled', c.status === 200, c.status + JSON.stringify(c.json).slice(0, 150));
  await page.reload(); await page.waitForLoadState('networkidle');
  const hasRefund = await page.locator('[data-testid=mt-refund]').count();
  check('refund tracker or cancelled state shown', hasRefund > 0 || await seen(page, 'cancelled'), hasRefund);
  await page.screenshot({ path: OUT + '/shots/tt-04-refund-tracker.png', fullPage: true });
  check('no page errors (desktop)', errors.length === 0, errors.join(' | '));
  await ctx.close();

  // Phone.
  ({ ctx, page, errors } = await open(browser, { width: 390, height: 844 }));
  await login(page, 'customer@fyndmytrip.com');
  await page.goto(FE + '/manage-trip/' + soon.id); await page.waitForLoadState('networkidle'); await page.waitForTimeout(500);
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - innerWidth);
  check('phone: no sideways scroll on Manage trip', overflow <= 1, overflow);
  await page.screenshot({ path: OUT + '/shots/tt-05-manage-trip-phone.png', fullPage: true });
  await page.goto(FE + '/my-travellers'); await page.waitForLoadState('networkidle'); await page.waitForTimeout(500);
  await page.screenshot({ path: OUT + '/shots/tt-06-travellers-phone.png', fullPage: true });
  check('no page errors (phone)', errors.length === 0, errors.join(' | '));
  await browser.close();
  require('fs').writeFileSync(OUT + '/ui_trip_tools_results.json', JSON.stringify(results, null, 1));
  const failed = results.filter(r => !r.ok).length; console.log(`${results.length - failed}/${results.length} passed`); process.exit(failed ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
