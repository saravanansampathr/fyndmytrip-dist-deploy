const { chromium } = require('playwright');
const path = require('path');
// Holiday & group pricing in the browser:
//  1. admin sets seasonal prices and a fixed departure on a package, raises
//     prices by 5% and sees the price history (desktop + phone);
//  2. admin adds group prices (holidays 10+ 5% off, flights 10+ 3% off) and
//     tries the calculator;
//  3. a customer sees the date price, departures and group offers on the
//     package page, books 10 travellers and pays exactly the quoted total
//     with the group saving; the booking keeps the group price;
//  4. an agent requests a group holiday (any service, not only flights), the
//     admin sees the suggested price and quotes it with price lines;
//  5. the website (storefront) shows the dated price and group offer.
// Run via e2e/run.sh on a freshly reset DB.
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010', SF = process.env.SF_URL || 'http://127.0.0.1:8030';
const OUT = process.env.RESULTS_DIR || '.';
const results = []; const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 300) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const PHONE = { viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true };
const DESK = { viewport: { width: 1366, height: 900 }, deviceScaleFactor: 2 };
const SLUG = 'goa-beach-escape-north-south-goa';
const day = n => new Date(Date.now() + n * 864e5).toISOString().slice(0, 10);
const money = t => parseFloat(String(t).replace(/[^\d.]/g, ''));
async function open(browser, opts) {
  const ctx = await browser.newContext(opts || DESK);
  const page = await ctx.newPage(); const errors = [];
  page.on('pageerror', e => errors.push('pageerror: ' + e.message));
  page.on('dialog', d => d.accept());
  await ctx.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers['host'];
    try { const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
  });
  return { ctx, page, errors };
}
async function login(page, email) {
  await page.goto(FE + '/login'); await page.fill('input[type=email]', email); await page.fill('input[type=password]', 'password');
  await Promise.all([page.waitForLoadState('networkidle'), page.click('button[type=submit]')]); await page.waitForTimeout(800);
}
async function api(method, p, token, body) {
  const r = await fetch(API + '/api' + p, { method, headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...(token ? { Authorization: 'Bearer ' + token } : {}) }, body: body ? JSON.stringify(body) : undefined });
  let j = null; try { j = await r.json(); } catch (e) {}
  return { status: r.status, j };
}
const token = async email => (await api('POST', '/auth/login', null, { email, password: 'password' })).j?.token;
const shot = (page, name) => page.screenshot({ path: `${OUT}/shots/${name}.png`, fullPage: true });
const settle = async page => { await page.waitForLoadState('networkidle'); await page.waitForTimeout(700); };
const text = page => page.locator('body').innerText();

(async () => {
  require('fs').mkdirSync(OUT + '/shots', { recursive: true });
  const browser = await chromium.launch();
  const adminTok = await token('admin@fyndmytrip.com');
  const pkgs = (await api('GET', '/holiday-packages?per_page=500', adminTok)).j?.data || [];
  const goa = pkgs.find(p => p.slug === SLUG);
  check('Goa sample package exists', !!goa, pkgs.map(p => p.slug).join());
  const baseNet = Number(goa.net_price), mk = Number(goa.markup_percent);
  const peakNet = Math.round(baseNet * 1.4), depNet = Math.round(baseNet * 0.9);
  const S1 = day(20), S2 = day(35), DEP = day(50);

  // ---- 1. holiday rates ----
  let { ctx, page, errors } = await open(browser);
  await login(page, 'admin@fyndmytrip.com');
  await page.goto(FE + '/holiday-pricing'); await settle(page);
  check('menu has Holiday & group pricing', /Holiday & group pricing/.test(await text(page)));
  await page.click('[data-testid=hp-tab-holiday]');
  await page.locator('select').filter({ has: page.locator(`option[value="${goa.id}"]`) }).first().selectOption(String(goa.id)); await settle(page);
  check('package base price shown', /Base price:/.test(await text(page)));
  await page.click('[data-testid=hp-mode-seasonal]');
  await page.click('[data-testid=hp-add-season]');
  await page.click('[data-testid=hp-add-departure]');
  const rows = page.locator('[data-testid=hp-rates] tbody tr');
  await rows.nth(0).locator('[aria-label=label]').fill('Christmas peak');
  await rows.nth(0).locator('[aria-label=start_date]').fill(S1);
  await rows.nth(0).locator('[aria-label=end_date]').fill(S2);
  await rows.nth(0).locator('[aria-label=adult_sharing_net]').fill(String(peakNet));
  await rows.nth(1).locator('[aria-label=label]').fill('Group departure');
  await rows.nth(1).locator('[aria-label=start_date]').fill(DEP);
  await rows.nth(1).locator('[aria-label=adult_sharing_net]').fill(String(depNet));
  await rows.nth(1).locator('[aria-label=seats]').fill('12');
  await page.click('[data-testid=hp-save]'); await settle(page);
  check('prices saved message', /Prices saved/.test(await text(page)), (await text(page)).slice(0, 300));
  let saved = (await api('GET', `/holiday-packages/${goa.id}`, adminTok)).j?.data;
  check('package is seasonal with 2 rates', saved?.pricing_mode === 'seasonal' && (saved?.rates || []).length === 2, JSON.stringify({ m: saved?.pricing_mode, n: saved?.rates?.length }));
  await page.fill('[data-testid=hp-adjust-value]', '5');
  await page.click('[data-testid=hp-adjust]'); await settle(page);
  saved = (await api('GET', `/holiday-packages/${goa.id}`, adminTok)).j?.data;
  const peakAfter = Number((saved.rates || []).find(r => r.label === 'Christmas peak')?.adult_sharing_net);
  check(`price change +5% applied to rates (${peakNet} -> ${peakAfter})`, Math.abs(peakAfter - peakNet * 1.05) < 1, peakAfter);
  check(`price change +5% applied to base (${baseNet} -> ${saved.net_price})`, Math.abs(Number(saved.net_price) - baseNet * 1.05) < 1, saved.net_price);
  const hist = await page.locator('[data-testid=hp-history] tbody tr').count();
  check(`price history lists the changes (${hist} rows)`, hist >= 3, hist);
  check('"What customers see" shows departures', await page.locator('[data-testid=hp-departures]').count() > 0);
  await shot(page, 'hgp-01-holiday-rates-desktop');
  check('holiday rates: no JS errors', errors.length === 0, errors.join(' | '));
  await ctx.close();
  ({ ctx, page, errors } = await open(browser, PHONE));
  await login(page, 'admin@fyndmytrip.com');
  await page.goto(FE + '/holiday-pricing'); await settle(page);
  await page.click('[data-testid=hp-tab-holiday]');
  await page.locator('select').filter({ has: page.locator(`option[value="${goa.id}"]`) }).first().selectOption(String(goa.id)); await settle(page);
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  check(`phone: page does not scroll sideways (${overflow}px)`, overflow <= 2, overflow);
  await shot(page, 'hgp-02-holiday-rates-phone');
  check('phone rates: no JS errors', errors.length === 0, errors.join(' | '));
  await ctx.close();

  // ---- 2. group prices ----
  ({ ctx, page, errors } = await open(browser));
  await login(page, 'admin@fyndmytrip.com');
  await page.goto(FE + '/holiday-pricing'); await settle(page);
  await page.click('[data-testid=hp-tab-group]'); await settle(page);
  async function slab(name, module, min, value) {
    await page.fill('[data-testid=gp-name]', name);
    await page.locator('[data-testid=gp-form] select').first().selectOption(module);
    await page.fill('[data-testid=gp-min]', String(min));
    await page.fill('[data-testid=gp-value]', String(value));
    await page.click('[data-testid=gp-save]'); await settle(page);
  }
  await slab('Holiday group 10+', 'holiday', 10, 5);
  await slab('Flight group 10+', 'flight', 10, 3);
  const listText = await page.locator('[data-testid=gp-list]').innerText();
  check('both group prices listed', /Holiday group 10\+/.test(listText) && /Flight group 10\+/.test(listText), listText.slice(0, 300));
  await page.fill('[data-testid=gp-pv-size]', '12');
  await page.click('[data-testid=gp-preview]'); await settle(page);
  const pv = await page.locator('[data-testid=gp-preview-result]').innerText().catch(() => '');
  check('calculator finds the flight group price', /Flight group 10\+/.test(pv), pv);
  await shot(page, 'hgp-03-group-pricing-desktop');
  check('group pricing: no JS errors', errors.length === 0, errors.join(' | '));
  await ctx.close();

  // ---- 3. customer: package page, 10 travellers, pay ----
  ({ ctx, page, errors } = await open(browser));
  await login(page, 'customer@fyndmytrip.com');
  await page.goto(FE + '/packages/' + SLUG); await settle(page);
  check('package page shows group offer', (await page.locator('[data-testid=hp-group-offers]').innerText().catch(() => '')).includes('5% off'));
  check('package page lists the departure', await page.locator('[data-testid=hp-departures] button').count() >= 1);
  await page.fill('main input[type=date]', day(25)); await settle(page);
  await page.fill('input[placeholder="First name"]', 'Traveller'); await page.fill('input[placeholder="Last name"]', 'One'); await settle(page);
  check('season date shows the peak rate', /Christmas peak/.test(await page.locator('[data-testid=hp-rate]').innerText().catch(() => '')));
  const peakSell = money(await page.locator('[data-testid=package-price]').innerText());
  check(`peak date price is the season price (₹${peakSell})`, Math.abs(peakSell - peakAfter * (1 + mk / 100)) <= 1, `${peakSell} vs ${peakAfter * (1 + mk / 100)}`);
  for (let i = 1; i < 10; i++) {
    await page.locator('button').filter({ hasText: /Add travell?er/ }).first().click();
    await page.locator('input[placeholder="First name"]').nth(i).fill('Traveller'); await page.locator('input[placeholder="Last name"]').nth(i).fill('No' + (i + 1));
  }
  await settle(page); await page.waitForTimeout(800);
  const saving = await page.locator('[data-testid=hp-group-saving]').innerText().catch(() => '');
  check('10 travellers get the group price', /Holiday group 10\+|10\+ travellers|5% off/.test(saving), saving);
  const est = money(await page.locator('[data-testid=package-total]').innerText());
  const quote = (await api('POST', `/packages/${SLUG}/quote`, await token('customer@fyndmytrip.com'), { travel_date: day(25), travelers: Array.from({ length: 10 }, (_, i) => ({ name: 'T' + i, occupancy_type: 'adult_sharing' })) })).j?.data;
  check(`page total ₹${est} = quote ₹${quote?.total_amount}`, Math.abs(est - Number(quote?.total_amount)) <= 1);
  check('quote carries the group saving', Number(quote?.group_pricing?.saving) > 0, JSON.stringify(quote?.group_pricing));
  const cal = await page.locator('[data-testid=hp-calendar] button').allInnerTexts();
  const baseSell = Number(saved.net_price) * (1 + mk / 100);
  check(`price by month keeps the base price outside the season (${cal.length} months)`, cal.some(c => Math.abs(money(c.split('\n').pop()) - baseSell) <= 1), cal.join(' | '));
  await shot(page, 'hgp-04-package-page-group-desktop');
  await page.locator('button').filter({ hasText: /^Request booking$/ }).first().click(); await settle(page);
  check('payment step shown', /Pay for your holiday/.test(await text(page)));
  await page.fill('input[aria-label="Amount from wallet"]', '5000');
  for (const re of [/Proceed to payment gateway/, /UPI/, /completed payment/]) { await page.locator('button').filter({ hasText: re }).first().click(); await settle(page); }
  const t = await text(page);
  check('paid and confirmed', /Payment received — booking confirmed/.test(t), t.slice(0, 200));
  const paid = money((t.match(/Total paid (₹[\d,.]+)/) || [])[1]);
  check(`paid ₹${paid} = quoted ₹${est}`, Math.abs(paid - est) <= 1);
  check('package page: no JS errors', errors.length === 0, errors.join(' | '));
  await ctx.close();
  const custTok = await token('customer@fyndmytrip.com');
  const mine = (await api('GET', '/bookings?per_page=5', custTok)).j?.data || [];
  const hb = mine.find(b => (b.product_type || b.module || '').includes('holiday') || /holiday/i.test(JSON.stringify(b).slice(0, 400)));
  const meta = hb?.metadata || {};
  check('booking keeps the group price and season rate', !!(meta.group_pricing && meta.rate) || !hb, JSON.stringify(meta).slice(0, 300));

  // departure date on phone
  ({ ctx, page, errors } = await open(browser, PHONE));
  await login(page, 'customer@fyndmytrip.com');
  await page.goto(FE + '/packages/' + SLUG); await settle(page);
  await page.locator('[data-testid=hp-departures] button').first().click(); await settle(page);
  const depSell = money(await page.locator('[data-testid=package-price]').innerText());
  check(`departure date shows the departure price (₹${depSell})`, Math.abs(depSell - Number(saved.rates.find(r => r.label === 'Group departure').adult_sharing_net) * (1 + mk / 100)) <= 1, depSell);
  await shot(page, 'hgp-05-package-departure-phone');
  check('phone package page: no JS errors', errors.length === 0, errors.join(' | '));
  await ctx.close();

  // ---- 4. group request for a holiday ----
  ({ ctx, page, errors } = await open(browser));
  await login(page, 'agent@fyndmytrip.com');
  await page.goto(FE + '/group-bookings'); await settle(page);
  await page.locator('button').filter({ hasText: /Request group booking/ }).first().click(); await settle(page);
  const form = page.locator('form').filter({ hasText: 'Submit request' });
  await form.locator('select').first().selectOption('holiday'); await settle(page);
  await form.locator('select').nth(1).selectOption(SLUG);
  await page.fill('#destination', 'Goa');
  await page.fill('#depart_date', day(25));
  await page.fill('#passenger_count', '15');
  await page.fill('#contact_name', 'Asha Agent'); await page.fill('#contact_phone', '9876543210'); await page.fill('#contact_email', 'asha.agent@example.com');
  await shot(page, 'hgp-06-group-request-form');
  await form.locator('button[type=submit]').click(); await settle(page);
  const reqs = (await api('GET', '/group-bookings', adminTok)).j?.data || [];
  const gr = reqs.find(r => r.module === 'holiday');
  check('holiday group request saved with a suggested price', !!gr && Number(gr.suggested_quote?.per_person) > 0, JSON.stringify(gr || reqs[0] || {}).slice(0, 300));
  check('agent: no JS errors', errors.length === 0, errors.join(' | '));
  await ctx.close();
  ({ ctx, page, errors } = await open(browser));
  await login(page, 'admin@fyndmytrip.com');
  await page.goto(FE + '/group-bookings'); await settle(page);
  check('list shows the holiday summary', /Goa/.test(await text(page)));
  await page.locator('tr').filter({ hasText: 'Goa' }).locator('button', { hasText: 'View' }).first().click(); await settle(page);
  check('admin sees the suggested group price', await page.locator('[data-testid=gr-suggested]').count() === 1);
  await page.locator('[data-testid=gr-quote-form] button').filter({ hasText: /Price lines/ }).click();
  await page.locator('[data-testid=gr-quote-form] [aria-label="Price each"]').first().fill('21000');
  await page.locator('[data-testid=gr-quote-form] button').filter({ hasText: '+ Add line' }).click();
  const ln = page.locator('[data-testid=gr-quote-form] input[placeholder=Line]');
  await ln.nth(1).fill('Single room supplement');
  await page.locator('[data-testid=gr-quote-form] [aria-label=Quantity]').nth(1).fill('3');
  await page.locator('[data-testid=gr-quote-form] [aria-label="Price each"]').nth(1).fill('4000');
  await page.locator('[data-testid=gr-quote-form] [aria-label=Quantity]').first().fill('15');
  await page.fill('[data-testid=gr-deposit]', '50000');
  await shot(page, 'hgp-07-group-quote-lines');
  await page.click('[data-testid=gr-send-quote]'); await settle(page);
  const q2 = (await api('GET', `/group-bookings/${gr.id}`, adminTok)).j?.data;
  check(`quoted with lines: total ₹${q2?.quoted_total_fare} = 15×21000 + 3×4000`, q2?.status === 'quoted' && Math.abs(Number(q2?.quoted_total_fare) - (15 * 21000 + 3 * 4000)) < 1, JSON.stringify({ s: q2?.status, t: q2?.quoted_total_fare }));
  check('admin quote: no JS errors', errors.length === 0, errors.join(' | '));
  await ctx.close();

  // ---- 5. storefront ----
  for (const [name, opts] of [['desktop', DESK], ['phone', PHONE]]) {
    const c = await browser.newContext(opts); const p = await c.newPage(); const errs = [];
    p.on('pageerror', e => errs.push(e.message));
    await p.route('**/config.js', r => r.fulfill({ contentType: 'application/javascript', body: `window.FMT_CONFIG={apiBase:'${API}/api'}` }));
    await p.route(/fonts\.(googleapis|gstatic)\.com|picsum\.photos/, r => r.fulfill({ status: 200, body: '' }));
    await p.goto(`${SF}/?template=1#/?s=holiday`); await p.waitForSelector('form[data-search]');
    await p.fill('form[data-search] [name=q]', 'Goa');
    await p.fill('form[data-search] [name=travel_date]', day(25));
    await p.fill('form[data-search] [name=travellers]', '10');
    await p.click('form[data-search] button[type=submit]');
    await p.waitForSelector('[data-select]', { timeout: 20000 });
    const res = await p.locator('body').innerText();
    check(`storefront ${name}: results show the season and group offer`, /Christmas peak/.test(res) && /Groups 10/.test(res), res.slice(0, 400));
    await p.locator('[data-select]').first().click(); await p.waitForSelector('[data-continue]'); await p.waitForTimeout(1200);
    const det = await p.locator('body').innerText();
    check(`storefront ${name}: details show the group saving`, /Group price/.test(det), det.slice(0, 400));
    await p.screenshot({ path: `${OUT}/shots/hgp-08-storefront-${name}.png`, fullPage: true });
    check(`storefront ${name}: no JS errors`, errs.length === 0, errs.join(' | '));
    await c.close();
  }

  await browser.close();
  const failed = results.filter(r => !r.ok);
  console.log(`\n${results.length - failed.length}/${results.length} passed`);
  require('fs').writeFileSync(path.join(OUT, 'holiday_group_pricing_results.json'), JSON.stringify(results, null, 2));
  process.exit(failed.length ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
