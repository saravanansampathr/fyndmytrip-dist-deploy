const { chromium } = require('playwright');
const { execSync } = require('child_process');
// Reviews and wishlist: a customer saves a package (heart), sees it in the
// wishlist, rates two finished trips (seeded by e2e/reviews_seed.php), an admin
// approves one with a reply and rejects the other, the package page shows the
// rating and the review; a price drop shows in the wishlist. Run via e2e/run.sh.
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
const results = []; const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 300) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
async function open(browser, viewport) {
  const ctx = await browser.newContext({ viewport: viewport || { width: 1440, height: 900 }, deviceScaleFactor: viewport ? 2 : 1 });
  const page = await ctx.newPage(); const errors = [];
  page.on('pageerror', e => errors.push('pageerror: ' + e.message));
  await page.route('https://api-demo.fyndmytrip.in/**', async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers['host'];
    try { const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.in', API), headers }); await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
  });
  return { ctx, page, errors };
}
async function login(page, email) {
  await page.goto(FE + '/login'); await page.fill('input[type=email]', email); await page.fill('input[type=password]', 'password');
  await Promise.all([page.waitForLoadState('networkidle'), page.click('button[type=submit]')]); await page.waitForTimeout(800);
}
const seen = (page, sel) => page.waitForSelector(sel, { timeout: 10000 }).then(() => true, () => false);
const artisan = (cmd) => execSync(`php artisan ${cmd}`, { cwd: process.env.BACKEND_DIR, env: { ...process.env, DB_CONNECTION: 'sqlite', DB_DATABASE: process.env.E2E_DB, CACHE_STORE: 'file' } }).toString();
const fitsWidth = page => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
(async () => {
  require('fs').mkdirSync(OUT + '/shots', { recursive: true });
  const slug = process.env.PKG_SLUG;
  const browser = await chromium.launch();
  let { ctx, page, errors } = await open(browser);
  await login(page, 'customer@fyndmytrip.com');

  // Package page: strip + heart + empty reviews.
  await page.goto(FE + '/packages/' + slug); await page.waitForLoadState('networkidle');
  check('package page still renders', await page.locator('h1').count() > 0);
  check('save heart on package page', await seen(page, '[data-testid=wish-heart]'));
  check('reviews block shows empty state', await seen(page, 'text=No reviews yet'));
  await page.click('[data-testid=wish-heart]');
  check('heart turns to Saved', await page.waitForSelector('[data-testid=wish-heart][aria-pressed=true]', { timeout: 8000 }).then(() => true, () => false));

  // Wishlist.
  await page.goto(FE + '/wishlist'); await page.waitForLoadState('networkidle');
  check('wishlist lists the package', await page.locator('[data-testid=wish-item]').count() === 1);
  await page.locator('header button:has-text("Demo Customer")').first().click().catch(() => {});
  check('wishlist and reviews in account menu', await seen(page, 'a[href="/wishlist"]') && await page.locator('a[href="/my-reviews"]').count() > 0);
  await page.keyboard.press('Escape');

  // Price drops 10%; daily check runs.
  artisan(`tinker --execute="\\$p=App\\\\Domains\\\\Holiday\\\\Models\\\\HolidayPackage::where('slug','${slug}')->first(); \\$p->forceFill(['sell_price'=>round(\\$p->sell_price*0.9)])->save(); App\\\\Domains\\\\Reviews\\\\Models\\\\WishlistItem::query()->update(['last_checked_at'=>null]);"`);
  const out = artisan('wishlist:check-prices');
  check('price check emails the drop', /Sent 1 /.test(out), out);
  await page.reload(); await page.waitForLoadState('networkidle');
  check('wishlist shows the price drop', await seen(page, 'text=since you saved'));
  await page.screenshot({ path: OUT + '/shots/wishlist.png', fullPage: true });

  // My reviews: two finished trips.
  await page.goto(FE + '/my-reviews'); await page.waitForLoadState('networkidle');
  check('two trips waiting for a review', await page.locator('[data-testid=rv-todo]').count() === 2);
  await page.locator('[data-testid=rv-todo]').filter({ hasText: 'Kashmir' }).locator('[data-testid=rv-open]').click().catch(async () => { await page.locator('[data-testid=rv-open]').first().click(); });
  const form = page.locator('[data-testid=rv-form]');
  await form.locator('[data-testid=rv-stars] button[aria-label="5 stars"]').click();
  await form.locator('button[aria-label="Itinerary 5"]').click().catch(() => {});
  await form.locator('button[aria-label="Value for money 4"]').click().catch(() => {});
  await form.locator('button:has-text("Family")').click();
  await form.locator('[data-testid=rv-title]').fill('Snow, shikaras and great hotels');
  await form.locator('[data-testid=rv-body]').fill('Every transfer was on time and the houseboat night was the highlight.');
  await page.screenshot({ path: OUT + '/shots/review_form.png', fullPage: true });
  await form.locator('[data-testid=rv-submit]').click();
  check('review submitted for checking', await seen(page, 'text=will appear once it is checked'));
  await page.locator('[data-testid=rv-open]').first().click();
  await page.locator('[data-testid=rv-form] [data-testid=rv-stars] button[aria-label="2 stars"]').click();
  await page.locator('[data-testid=rv-form] [data-testid=rv-body]').fill('Room was not ready on time.');
  await page.locator('[data-testid=rv-form] [data-testid=rv-submit]').click();
  await page.waitForTimeout(800);
  check('both reviews listed as being checked', await page.locator('[data-testid=rv-mine]:has-text("Being checked")').count() === 2);
  check('nothing left to review', await page.locator('[data-testid=rv-todo]').count() === 0);
  check('customer pages no errors', errors.length === 0, errors.join(' | '));
  check('customer has no moderation menu', await page.locator('a[href="/reviews-moderation"]').count() === 0);
  await ctx.close();

  // Admin moderates.
  ({ ctx, page, errors } = await open(browser));
  await login(page, 'admin@fyndmytrip.com');
  await page.goto(FE + '/reviews-moderation'); await page.waitForLoadState('networkidle');
  check('moderation lists 2 waiting', await page.locator('[data-testid=rva-item]').count() === 2);
  const pkgItem = page.locator('[data-testid=rva-item]').filter({ hasText: 'Snow, shikaras' });
  await pkgItem.locator('[data-testid=rva-reply]').fill('Thank you for travelling with us!');
  await pkgItem.locator('button:has-text("Reply")').click(); await page.waitForTimeout(600);
  await page.locator('[data-testid=rva-item]').filter({ hasText: 'Snow, shikaras' }).locator('[data-testid=rva-approve]').click(); await page.waitForTimeout(800);
  await page.locator('[data-testid=rva-item]').filter({ hasText: 'Room was not ready' }).locator('[data-testid=rva-reject]').click(); await page.waitForTimeout(800);
  check('waiting queue empty', await seen(page, 'text=No reviews match these filters'));
  await page.click('[data-testid=rva-status-all]'); await page.waitForTimeout(800);
  check('all filter shows both', await page.locator('[data-testid=rva-item]').count() === 2);
  await page.locator('select').filter({ hasText: 'Any time' }).selectOption('7d'); await page.waitForTimeout(600);
  check('period filter keeps recent reviews', await page.locator('[data-testid=rva-item]').count() === 2);
  await page.screenshot({ path: OUT + '/shots/reviews_moderation.png', fullPage: true });
  check('admin pages no errors', errors.length === 0, errors.join(' | '));
  await ctx.close();

  // Guest sees the live review on the package page (desktop + phone).
  ({ ctx, page, errors } = await open(browser));
  await page.goto(FE + '/packages/' + slug); await page.waitForLoadState('networkidle');
  check('rating strip shows 5.0 · 1 review', await page.locator('[data-testid=pkg-rating]').textContent().then(t => /5\.0/.test(t) && /1 review/.test(t), () => false));
  check('review and reply shown', await seen(page, 'text=Snow, shikaras and great hotels') && await seen(page, 'text=Thank you for travelling with us!'));
  check('rejected review hidden', await page.locator('text=Room was not ready').count() === 0);
  await page.locator('[data-testid=rv-block]').scrollIntoViewIfNeeded();
  await page.locator('[data-testid=rv-block]').screenshot({ path: OUT + '/shots/package_reviews.png' });
  await page.click('[data-testid=wish-heart]'); await page.waitForTimeout(600);
  check('guest heart goes to login', /\/login/.test(page.url()), page.url());
  check('guest page no errors', errors.length === 0, errors.join(' | '));
  await ctx.close();

  ({ ctx, page, errors } = await open(browser, { width: 390, height: 844 }));
  await page.goto(FE + '/packages/' + slug); await page.waitForLoadState('networkidle');
  check('save strip and reviews fit phone width', await page.evaluate(() => ['pkg-strip', 'rv-block'].every(id => { const r = document.querySelector(`[data-testid=${id}]`).getBoundingClientRect(); return r.left >= 0 && r.right <= window.innerWidth + 1; })));
  await page.locator('[data-testid=rv-block]').scrollIntoViewIfNeeded();
  await page.screenshot({ path: OUT + '/shots/package_reviews_phone.png' });
  await ctx.close();
  ({ ctx, page, errors } = await open(browser, { width: 390, height: 844 }));
  await login(page, 'customer@fyndmytrip.com');
  for (const p of ['/wishlist', '/my-reviews']) { await page.goto(FE + p); await page.waitForLoadState('networkidle'); check(`${p} fits phone width`, await fitsWidth(page)); }
  await page.screenshot({ path: OUT + '/shots/my_reviews_phone.png', fullPage: true });
  await ctx.close();

  await browser.close();
  const fails = results.filter(r => !r.ok);
  require('fs').writeFileSync(OUT + '/ui_reviews_e2e.json', JSON.stringify(results, null, 2));
  console.log(`\n${results.length - fails.length}/${results.length} passed`);
  process.exit(fails.length ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
