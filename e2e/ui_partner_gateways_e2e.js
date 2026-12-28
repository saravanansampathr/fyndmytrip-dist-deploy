const { chromium } = require('playwright');
// Browser run of the Payment & SMS gateways page: staff open a white-label,
// set its terms; the white-label's admin switches payments to its own
// (already tested) Razorpay keys, opens the SMS keys form, and both see
// Collections & settlements. Needs e2e/partner_gateways_seed.php loaded.
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
const results = []; const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 300) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
async function open(browser, viewport) {
  const ctx = await browser.newContext({ viewport: viewport || { width: 1366, height: 1000 }, deviceScaleFactor: 2 });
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
// visible only: the account filter list (a hidden <option>) also carries every partner name
const seenOnPage = (page, text) => page.waitForSelector(`text=${text} >> visible=true`, { timeout: 8000 }).then(() => true, () => false);
const shot = (page, name) => page.screenshot({ path: `${OUT}/shots/${name}.png` });
(async () => {
  require('fs').mkdirSync(OUT + '/shots', { recursive: true });
  const browser = await chromium.launch();
  let { ctx, page, errors } = await open(browser);
  await login(page, 'admin@fyndmytrip.com');
  await page.goto(FE + '/partner-gateways'); await page.waitForLoadState('networkidle');
  check('menu has Payment & SMS gateways', await page.locator('a:has-text("Payment & SMS gateways")').count() > 0);
  check('partner list', await seen(page, 'Partner accounts') && await seenOnPage(page, 'Acme'));
  await page.waitForTimeout(400); await shot(page, 'pg-01-staff-partner-list');
  await page.fill('input[placeholder="Search accounts"]', 'acme');
  await page.locator('tr:has-text("White label") button:has-text("Open")').first().click();
  check('opened the white-label', await seen(page, 'White label'));
  check('editor opens with four services', await seen(page, 'Online payments') && await seen(page, 'WhatsApp'));
  check('staff terms visible', await seen(page, 'FyndMyTrip terms for'));
  const fee = page.locator('label:has-text("Fee when using our payment gateway") + input');
  await fee.fill('1.5'); await page.click('button:has-text("Save terms")');
  check('terms saved', await seen(page, 'Saved.'));
  await page.waitForTimeout(400); await shot(page, 'pg-02-staff-partner-editor');
  await page.click('button:has-text("Collections & settlements")');
  check('staff collections with a due amount', await seen(page, 'Mark paid') && await seen(page, 'Partner owes us'));
  await page.waitForTimeout(400); await shot(page, 'pg-03-staff-collections');
  check('no page errors (staff)', errors.length === 0, errors.join(' | '));
  await ctx.close();

  ({ ctx, page, errors } = await open(browser));
  await login(page, 'admin@acmetravel.fyndmytrip.com');
  await page.goto(FE + '/partner-gateways'); await page.waitForLoadState('networkidle');
  check('partner sees My gateways', await seen(page, 'My gateways') && await seen(page, 'Use my own'));
  check('partner does not see staff terms', await page.locator('text=FyndMyTrip terms for').count() === 0);
  check('fee shown to partner', await seen(page, 'Collection fee: 1.5%'));
  await page.locator('#pg-payment button:has-text("Use my own")').click();
  check('switched payments to own Razorpay', await seen(page, 'Now using your own payment gateway'));
  check('wallet note shown', await seen(page, 'Wallet available'));
  await page.locator('#pg-payment button:has-text("Manage own keys")').click();
  check('saved keys masked, never shown', await page.locator('input[placeholder="Saved. Leave blank to keep"]').count() > 0 && !(await page.content()).includes('rzp_test_ACME00004321'));
  check('webhook address to copy', (await page.content()).includes('/api/payments/webhooks/razorpay'));
  await page.waitForTimeout(400); await shot(page, 'pg-04-partner-own-payment');
  await page.locator('#pg-sms button:has-text("Add own keys")').click();
  check('sms provider form', await seen(page, 'Your own SMS gateway') && await page.locator('#pg-sms label:has-text("Auth key")').count() > 0);
  check('own SMS locked until tested', await page.locator('#pg-sms button:has-text("Use my own")').isDisabled());
  await page.locator('#pg-sms').scrollIntoViewIfNeeded(); await page.waitForTimeout(300); await shot(page, 'pg-05-partner-sms-form');
  await page.click('button:has-text("Collections & settlements")');
  check('partner collections', await seen(page, 'You owe FyndMyTrip') && await page.locator('button:has-text("Mark paid")').count() === 0);
  await page.waitForTimeout(400); await shot(page, 'pg-06-partner-collections');
  check('no page errors (partner)', errors.length === 0, errors.join(' | '));
  await ctx.close();

  ({ ctx, page, errors } = await open(browser, { width: 390, height: 844 }));
  await login(page, 'admin@acmetravel.fyndmytrip.com');
  await page.goto(FE + '/partner-gateways'); await page.waitForLoadState('networkidle'); await seen(page, 'Online payments');
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  check('phone: no sideways scroll', overflow <= 2, 'overflow ' + overflow);
  await page.waitForTimeout(400); await shot(page, 'pg-07-partner-phone');
  check('no page errors (phone)', errors.length === 0, errors.join(' | '));
  await ctx.close(); await browser.close();
  require('fs').writeFileSync(`${OUT}/ui_partner_gateways_results.json`, JSON.stringify(results, null, 2));
  const failed = results.filter(r => !r.ok); console.log(`${results.length - failed.length}/${results.length} passed`); process.exit(failed.length ? 1 : 0);
})();
