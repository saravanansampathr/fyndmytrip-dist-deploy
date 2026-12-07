const { chromium } = require('playwright');
// Agent quotations: an agent builds a quote from live flight and hotel fares,
// adds markup, gets the client link; the client page shows only selling
// prices, the client picks options and accepts; the agent sees "accepted".
// Also checks the list (stats, filters, per page) and the phone layout. Run via e2e/run.sh.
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
const seen = (page, text) => page.waitForSelector(`text=${text}`, { timeout: 10000 }).then(() => true, () => false);
const money = s => Number(String(s).replace(/[^0-9]/g, ''));
(async () => {
  require('fs').mkdirSync(OUT + '/shots', { recursive: true });
  const browser = await chromium.launch();
  let { ctx, page, errors } = await open(browser);
  await login(page, 'agent@fyndmytrip.com');

  // Menu entry and empty list.
  await page.goto(FE + '/quotes'); await page.waitForLoadState('networkidle');
  check('quotes page loads', await seen(page, 'No quotations yet'));
  check('Quotations in menu', await page.locator('a[href="/quotes"]').count() > 0);
  await page.click('[data-testid=qt-new]'); await page.waitForLoadState('networkidle');
  check('builder opens', await page.waitForSelector('[data-testid=quote-builder]', { timeout: 8000 }).then(() => true, () => false));

  // Client details.
  const fill = async (id, v) => { const el = page.locator(`[data-testid=${id}]`); const tag = await el.evaluate(e => e.tagName); await (tag === 'INPUT' ? el : el.locator('input')).fill(v); };
  await fill('qt-title', 'Mumbai weekend for 2');
  await fill('qt-cname', 'Priya Shah'); await fill('qt-cemail', 'priya@example.com'); await fill('qt-cphone', '9876543210');

  // Flight search, 2 travellers.
  await page.locator('[data-testid=qt-search]').locator('xpath=ancestor::form').locator('input[type=number]').first().fill('2');
  await page.click('[data-testid=qt-search]');
  await page.waitForSelector('[data-testid=qt-results] li', { timeout: 15000 }).catch(() => {});
  const nFlights = await page.locator('[data-testid=qt-results] li').count();
  check('flight fares listed', nFlights > 0, nFlights);
  await page.locator('[data-testid=qt-add]').first().click();
  await page.locator('[data-testid=qt-add]').nth(1).click();
  check('two flights added', await page.locator('[data-testid=qt-items] > li').count() === 2);

  // Hotel.
  await page.click('[data-testid=qt-tab-hotel]');
  await page.click('[data-testid=qt-search]');
  await page.waitForSelector('[data-testid=qt-results] li', { timeout: 15000 }).catch(() => {});
  check('hotel fares listed', await page.locator('[data-testid=qt-results] li').count() > 0);
  await page.locator('[data-testid=qt-add]').first().click();

  // Custom visa line.
  await page.click('[data-testid=qt-tab-custom]');
  await fill('qt-custom-title', 'Travel insurance');
  await page.locator('[data-testid=qt-custom-add]').locator('xpath=ancestor::form').locator('input[type=number]').first().fill('500');
  await page.click('[data-testid=qt-custom-add]');
  check('four items in quote', await page.locator('[data-testid=qt-items] > li').count() === 4);

  // Options and markup.
  const opt = page.locator('[data-testid=qt-items] input[placeholder="Option A"]');
  await opt.nth(0).fill('Option A'); await opt.nth(1).fill('Option B');
  const firstSellBefore = money(await page.locator('[data-testid=qt-sell]').first().textContent());
  await page.locator('[data-testid=qt-markup]').first().fill('20');
  const firstSellAfter = money(await page.locator('[data-testid=qt-sell]').first().textContent());
  check('markup raises client price live', firstSellAfter > firstSellBefore, `${firstSellBefore} -> ${firstSellAfter}`);
  const totals = await page.locator('[data-testid=qt-totals]').textContent();
  check('totals show cost, markup, client total', /Your cost/.test(totals) && /Your markup/.test(totals) && /Client total/.test(totals), totals);
  await page.screenshot({ path: OUT + '/shots/quote_builder.png', fullPage: true });

  // Save and get the link.
  await page.click('[data-testid=qt-link]');
  await page.waitForSelector('[data-testid=qt-share-url]', { timeout: 10000 }).catch(() => {});
  const url = (await page.locator('[data-testid=qt-share-url] code').textContent().catch(() => '')).trim();
  check('share link created', /\/quote\/[A-Za-z0-9]{32}$/.test(url), url);
  check('url moved to /quotes/:id', /\/quotes\/\d+$/.test(page.url()), page.url());
  check('status is sent', await seen(page, 'Not opened yet'));
  const quoteUrl = page.url();
  const token = url.split('/quote/')[1];

  // Client opens the link (signed out, phone).
  const client = await open(browser, { width: 390, height: 844 });
  await client.page.goto(FE + '/quote/' + token); await client.page.waitForLoadState('networkidle');
  check('client page loads', await client.page.locator('[data-testid=public-quote]').count() === 1);
  const html = await client.page.content();
  // Supplier codes are upper case (MOCKAIR); the airline 'MockAir Express' may show.
  const pubText = await client.page.locator('[data-testid=public-quote]').innerText();
  check('client page hides cost and markup', !/Your cost|markup|You earn/i.test(pubText) && !/\bMOCK[A-Z0-9]*\b/.test(pubText), pubText.match(/.{0,30}(Your cost|markup|You earn|MOCK[A-Z0-9]*).{0,30}/gi));
  check('client sees 4 items', await client.page.locator('[data-testid=pq-item]').count() === 4);
  const noScroll = await client.page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
  check('client page fits phone width', noScroll);
  await client.page.screenshot({ path: OUT + '/shots/quote_client_phone.png', fullPage: true });
  // Untick Option B flight.
  const totalAll = money(await client.page.locator('[data-testid=pq-total]').textContent());
  await client.page.locator('[data-testid=pq-item] input[type=checkbox]').nth(1).uncheck();
  const totalPicked = money(await client.page.locator('[data-testid=pq-total]').textContent());
  check('unticking an option lowers total', totalPicked < totalAll, `${totalAll} -> ${totalPicked}`);
  await client.page.fill('#pq-msg', 'Please book the morning flight');
  await client.page.click('[data-testid=pq-accept]');
  check('client sees thank-you', await client.page.waitForSelector('[data-testid=pq-done]', { timeout: 8000 }).then(() => true, () => false));
  await client.page.screenshot({ path: OUT + '/shots/quote_client_accepted.png', fullPage: true });
  check('client page no errors', client.errors.length === 0, client.errors.join(' | '));
  await client.ctx.close();

  // Agent sees accepted.
  await page.goto(quoteUrl); await page.waitForLoadState('networkidle');
  check('agent sees accepted with 3 options', await page.locator('[data-testid=qt-accepted]').textContent().then(t => /accepted 3 options/.test(t) && /morning flight/.test(t), () => false));
  check('accepted quote is locked', await page.locator('[data-testid=qt-save]').count() === 0);
  await page.screenshot({ path: OUT + '/shots/quote_agent_accepted.png', fullPage: true });

  // List with stats and filter.
  await page.goto(FE + '/quotes'); await page.waitForLoadState('networkidle');
  check('list shows the quote', await page.locator('[data-testid=qt-table] tbody tr').count() === 1);
  check('conversion stat', await seen(page, '100% conversion'));
  await page.click('button:has-text("Declined")'); await page.waitForTimeout(600);
  check('status filter works', await seen(page, 'No quotations yet'));
  await page.click('button:has-text("All")'); await page.waitForTimeout(600);
  await page.screenshot({ path: OUT + '/shots/quotes_list.png', fullPage: true });
  check('agent pages no errors', errors.length === 0, errors.join(' | '));
  await ctx.close();

  // Customers do not get the menu.
  ({ ctx, page, errors } = await open(browser));
  await login(page, 'customer@fyndmytrip.com');
  check('customer has no Quotations menu', await page.locator('a[href="/quotes"]').count() === 0);
  await ctx.close();

  // Phone builder layout.
  ({ ctx, page, errors } = await open(browser, { width: 390, height: 844 }));
  await login(page, 'agent@fyndmytrip.com');
  await page.goto(quoteUrl); await page.waitForLoadState('networkidle');
  check('builder fits phone width', await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1));
  await page.screenshot({ path: OUT + '/shots/quote_builder_phone.png', fullPage: true });
  await ctx.close();

  await browser.close();
  const fails = results.filter(r => !r.ok);
  require('fs').writeFileSync(OUT + '/ui_quotes_e2e.json', JSON.stringify(results, null, 2));
  console.log(`\n${results.length - fails.length}/${results.length} passed`);
  process.exit(fails.length ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
