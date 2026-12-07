const { chromium } = require('playwright');
// Browser run of the Partner finance page: admin creates a white-label with
// an API key, sees supplier and wallet balances, reconciliation, the booking
// queue and commission rules; an agent sets their own markup and opens the
// customer and partner invoices. Needs e2e/partner_finance_seed.php loaded.
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
const results = []; const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 300) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
async function open(browser, viewport) {
  const ctx = await browser.newContext({ viewport: viewport || { width: 1366, height: 900 } });
  const page = await ctx.newPage(); const errors = [];
  page.on('pageerror', e => errors.push('pageerror: ' + e.message));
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
const seen = (page, text) => page.waitForSelector(`text=${text}`, { timeout: 8000 }).then(() => true, () => false);
const shot = (page, name) => page.screenshot({ path: `${OUT}/shots/${name}.png`, fullPage: true });
(async () => {
  require('fs').mkdirSync(OUT + '/shots', { recursive: true });
  const browser = await chromium.launch();
  let { ctx, page, errors } = await open(browser);
  await login(page, 'admin@fyndmytrip.com');
  await page.goto(FE + '/partner-finance'); await page.waitForLoadState('networkidle');
  check('menu has Partner finance', await page.locator('a:has-text("Partner finance")').count() > 0);
  check('create partner form', await seen(page, 'Create a partner account'));
  const field = l => page.locator(`label:has-text("${l}") + input`).first();
  await field('Business name').fill('Sun Holidays'); await field('Sub-domain').fill('sunholidays');
  await field("Admin's name").fill('Sun Admin'); await field("Admin's email").fill('admin@sunholidays.in');
  await field('Credit limit').fill('50000'); await page.check('text=Create an API key now');
  await field('Domain the API will be called from').fill('sunholidays.in');
  await shot(page, 'pf-01-create-partner');
  await page.click('button:has-text("Create account")');
  check('partner created with password and API secret', await seen(page, 'Sun Holidays is ready.') && await seen(page, 'Secret:'));
  await shot(page, 'pf-02-partner-created');
  await page.click('button:has-text("Balances")');
  check('supplier balance shown', await seen(page, '5,00,000.00'));
  check('wallets listed with a low one', await seen(page, '1 low'));
  await page.waitForTimeout(500); await shot(page, 'pf-03-balances');
  await page.click('button:has-text("Reconciliation")');
  check('reconciliation matches', await seen(page, 'Matches'));
  await page.waitForTimeout(500); await shot(page, 'pf-04-reconciliation');
  await page.click('button:has-text("Pending, failed & refunds")');
  check('queue counts', await seen(page, 'Pending payment (1)') && await seen(page, 'Refund pending (1)'));
  await shot(page, 'pf-05-queue');
  await page.click('button:has-text("Commission rules")');
  check('commission rules with airline + account', await seen(page, 'IndiGo bonus') || await seen(page, '6E, IndiGo'));
  await page.locator('button:has-text("History")').first().click(); check('rule history', await seen(page, 'created'));
  await shot(page, 'pf-06-commission');
  check('no page errors (admin)', errors.length === 0, errors.join(' | '));
  await ctx.close();

  ({ ctx, page, errors } = await open(browser));
  await login(page, 'agent@fyndmytrip.com');
  await page.goto(FE + '/partner-finance#own'); await page.waitForLoadState('networkidle');
  check('agent sees my markup', await seen(page, 'My markup to my customers'));
  await page.locator('label:has-text("Airlines / operators / hotels") + input').fill('6E');
  await page.locator('label:has-text("Percentage (%)") + input').fill('5');
  await page.click('button:has-text("Add markup")'); check('markup saved', await seen(page, 'Saved.'));
  await page.fill('input[placeholder="Booking number (id)"]', '1'); await page.click('button:has-text("Look up")');
  check('customer price shown', await seen(page, 'customer pays'));
  await page.waitForTimeout(400); await shot(page, 'pf-07-agent-markup');
  for (const copy of ['customer', 'partner']) {
    const [resp] = await Promise.all([
      page.waitForResponse(r => r.url().includes('/invoice.pdf?copy=' + copy), { timeout: 15000 }),
      page.click(`button:has-text("${copy === 'customer' ? 'Customer invoice' : 'Partner invoice'}")`),
    ]);
    const body = await resp.body();
    check(`${copy} invoice PDF`, resp.status() === 200 && body.slice(0, 4).toString() === '%PDF', resp.status());
    require('fs').writeFileSync(`${OUT}/shots/pf-${copy}-invoice.pdf`, body);
  }
  check('no page errors (agent)', errors.length === 0, errors.join(' | '));
  await ctx.close();

  ({ ctx, page, errors } = await open(browser, { width: 390, height: 844 }));
  await login(page, 'agent@fyndmytrip.com');
  await page.goto(FE + '/partner-finance#own'); await page.waitForLoadState('networkidle'); await page.waitForTimeout(600);
  // The portal shell keeps its sidebar open on phones on every page (fixed in the UI/UX branch); just record it.
  await shot(page, 'pf-08-phone');
  await ctx.close();
  await browser.close();
  require('fs').writeFileSync(OUT + '/ui_partner_finance_results.json', JSON.stringify(results, null, 1));
  const failed = results.filter(r => !r.ok); console.log(`\npartner finance UI: ${results.length - failed.length}/${results.length} passed`);
  process.exit(failed.length ? 1 : 0);
})();
