const { chromium } = require('playwright');
// Supplier holiday import + fixed departures on the website: imported packages
// at supplier price + 10%, travel-date / month search, next departures on the
// result cards, booking window, departure chips with "Book by" on the package
// page, closed dates refused, and a guest quote equal to the shown price.
// Needs: fresh DB (reset_db.sh) then
//   php artisan holiday:import e2e/holiday-import/sample_feed.json --supplier=journeymeister --share-on-platform-site --commit
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 400) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const day = n => { const t = new Date(); t.setDate(t.getDate() + n); return t.toISOString().slice(0, 10); };
const inr = v => '₹' + Math.round(v).toLocaleString('en-IN');

async function session(browser, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 }, ...opts });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  await page.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    try { const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
  });
  await page.route(/fonts\.(googleapis|gstatic)\.com|picsum\.photos/, r => r.fulfill({ status: 200, body: '' }));
  return { ctx, page, errors };
}
const settle = async p => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(700); };
const names = p => p.locator('[data-testid=fsp-package-card] .fsp-pc-name').allInnerTexts();

(async () => {
  const browser = await chromium.launch();
  for (const [label, opts] of [['desktop', {}], ['phone', { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true }]]) {
    const { ctx, page, errors } = await session(browser, opts);
    await page.goto(FE + '/packages'); await settle(page);
    let list = await names(page);
    check(`${label}: imported packages listed`, list.includes('Kuala Lumpur & Genting Fixed Departure') && list.includes('Bali Beach Escape'), list.join(' | '));
    check(`${label}: package whose booking closed is not listed`, !list.includes('Old Sale Closed'), list.join(' | '));
    const kl = page.locator('[data-testid=fsp-package-card]').filter({ hasText: 'Kuala Lumpur & Genting' });
    const klText = await kl.innerText();
    check(`${label}: card shows our price (supplier 42,900 + 10%)`, klText.includes('₹47,190'), klText);
    const chips = await kl.locator('.fsp-hd-chip').count();
    check(`${label}: card shows next departures (day-10 closed by 15-day cut-off)`, chips === 4 && klText.includes('3 left'), `${chips} chips; ${klText}`);
    check(`${label}: dates bar shown`, await page.locator('[data-testid=fsp-holiday-dates]').isVisible());
    check(`${label}: no sideways scroll`, await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1));
    await page.screenshot({ path: `${OUT}/hd-${label}-list.png`, fullPage: label === 'desktop' });

    // Month chip of the day-40 departure: KL yes; Bali (travel from day 60) only if that month reaches it.
    const m40 = new Date(day(40) + 'T00:00:00').toLocaleDateString('en-IN', { month: 'short', year: '2-digit' });
    await page.locator('.fsp-hd-m', { hasText: m40 }).first().click(); await settle(page);
    list = await names(page);
    check(`${label}: month chip filters to packages travelling that month`, list.includes('Kuala Lumpur & Genting Fixed Departure'), list.join(' | '));
    await page.locator('.fsp-hd-m', { hasText: m40 }).first().click(); await settle(page);

    await page.fill('[data-testid=hd-travel-from]', day(100)); await page.fill('[data-testid=hd-travel-to]', day(110)); await settle(page);
    list = await names(page);
    check(`${label}: travel dates with no departure: fixed departure hidden, open-dated Bali shown`, !list.includes('Kuala Lumpur & Genting Fixed Departure') && list.includes('Bali Beach Escape'), list.join(' | '));
    await page.locator('.fsp-hd-m.is-fd').click(); await settle(page);
    list = await names(page);
    check(`${label}: fixed departures toggle + dates → no match`, list.length === 0, list.join(' | '));
    await page.locator('.fsp-hd-clear').click(); await settle(page);
    list = await names(page);
    check(`${label}: fixed departures only`, list.length >= 1 && list.every(n => !/Bali/.test(n)) && list.includes('Kuala Lumpur & Genting Fixed Departure'), list.join(' | '));
    await page.screenshot({ path: `${OUT}/hd-${label}-fixed.png` });

    // Package page.
    await kl.locator('a', { hasText: 'View details' }).first().click(); await settle(page);
    const body = await page.locator('body').innerText();
    check(`${label}: package page shows next departure + book-ahead`, /Next departure/i.test(body) && /At least 15 days before travel/.test(body), body.slice(0, 600));
    const dep = page.locator('[data-testid=hp-departures] button');
    const depN = await dep.count();
    check(`${label}: departure chips on package page`, depN === 5, depN);
    const firstTxt = depN ? await dep.nth(0).innerText() : '';
    check(`${label}: day-10 departure shows booking closed and is disabled`, /Booking closed/.test(firstTxt) && await dep.nth(0).isDisabled(), firstTxt);
    const secondTxt = depN > 1 ? await dep.nth(1).innerText() : '';
    check(`${label}: open departure shows price, seats, book-by and return`, secondTxt.includes(inr(47190)) && /3 seats/.test(secondTxt) && /Book by/.test(secondTxt) && /Back/.test(secondTxt), secondTxt);
    await page.screenshot({ path: `${OUT}/hd-${label}-package.png`, fullPage: label === 'desktop' });
    check(`${label}: no page errors`, errors.length === 0, errors.join(' | '));
    await ctx.close();
  }

  // API: quotes on open/closed departures, price = shown price.
  const slug = (await (await fetch(`${API}/api/packages?q=Genting`)).json()).data[0].slug;
  const quote = async date => (await (await fetch(`${API}/api/packages/${slug}/quote`, { method: 'POST', headers: { 'content-type': 'application/json', accept: 'application/json' }, body: JSON.stringify({ travel_date: date, travelers: [{ occupancy_type: 'adult_sharing' }, { occupancy_type: 'adult_sharing' }] }) })).json()).data;
  const q40 = await quote(day(40)), q10 = await quote(day(10)), q50 = await quote(day(50));
  check('quote: open departure = 2 × 47,190', q40 && q40.available && Math.abs(parseFloat(q40.total_amount) - parseFloat(q40.tcs_amount) - 94380) < 0.01, JSON.stringify(q40));
  check('quote: departure inside cut-off refused', q10 && !q10.available && /15 days/.test(q10.unavailable_reason), JSON.stringify(q10));
  check('quote: non-departure date refused', q50 && !q50.available && /fixed departure dates only/.test(q50.unavailable_reason), JSON.stringify(q50));
  const det = (await (await fetch(`${API}/api/packages/${slug}`)).json()).data;
  check('public API hides supplier price, page and code', !('source_price' in det) && !('source_url' in det) && !('supplier_package_ref' in det) && !('net_price' in det), Object.keys(det).join(','));

  await browser.close();
  require('fs').writeFileSync(`${OUT}/holiday_departures_results.json`, JSON.stringify(results, null, 1));
  const bad = results.filter(r => !r.ok);
  console.log(`${results.length - bad.length}/${results.length} passed`);
  process.exit(bad.length ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
