const { chromium } = require('playwright');
// Legal pages (Dec 2026): company details entered once in Admin settings →
// Website pages, the visual editor, publishing, the new cookie and grievance
// pages at their own addresses, the footer links, and a phone view.
// Needs the site patched with tools/legal-pages and `php artisan cms:publish-legal --apply`.
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
const results = []; const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 300) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };

async function open(browser, viewport = { width: 1366, height: 900 }) {
  const ctx = await browser.newContext({ viewport });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push('pageerror: ' + e.message));
  await page.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request();
    const headers = { ...req.headers() }; delete headers['host'];
    try {
      const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers });
      await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } });
    } catch (e) { await route.abort(); }
  });
  return { ctx, page, errors };
}

(async () => {
  const browser = await chromium.launch();
  let { ctx, page, errors } = await open(browser);
  await page.goto(FE + '/login');
  await page.fill('input[type=email]', 'admin@fyndmytrip.com');
  await page.fill('input[type=password]', 'password');
  await Promise.all([page.waitForLoadState('networkidle'), page.click('button[type=submit]')]);
  await page.waitForTimeout(800);
  await page.goto(FE + '/admin-settings'); await page.waitForLoadState('networkidle');
  await page.click('button:has-text("Website pages")');
  check('Pages screen lists the new pages', await page.waitForSelector('button:has-text("Grievance Redressal Policy")', { timeout: 8000 }).then(() => true, () => false));
  check('Company details shows what is still to fill', await page.locator('button:has-text("Company details") >> text=/to fill/').count() > 0);
  await page.screenshot({ path: OUT + '/shots/legal-1-pages-list.png' });

  // Company details
  await page.click('button:has-text("Company details")');
  const fill = async (label, v) => { await page.locator(`label:text-is("${label}") + *`).fill(v); };
  await fill('Company legal name', 'Afynd Private Limited');
  await fill('CIN', 'U00000TN2020PTC000000');
  await fill('Registered office address', 'No. 1, Example Street, Chennai, Tamil Nadu 600001');
  await fill('GSTIN', '33AAAAA0000A1Z5');
  await fill('Support email', 'support@example.test');
  await fill('Support phone', '+91 44 0000 0000');
  await fill('Grievance officer name', 'Test Officer');
  await fill('Grievance officer designation', 'Grievance Officer');
  await page.screenshot({ path: OUT + '/shots/legal-2-company-details.png', fullPage: true });
  await page.click('button:has-text("Save details")');
  check('company details save', await page.waitForSelector('text=Every legal page now shows these details', { timeout: 8000 }).then(() => true, () => false));
  check('nothing left to fill', await page.locator('button:has-text("Company details") >> text=Complete').count() > 0);

  // Visual editor
  await page.locator('button:has-text("Disclaimer")').first().click();
  const ed = page.locator('[contenteditable=true]');
  check('visual editor opens with the page text', (await ed.textContent()).includes('Supplier information'));
  check('preview fills company details', await page.locator('text=Preview with company details').count() > 0 && (await page.locator('.fmt-cms').last().textContent()).includes('Afynd Private Limited'));
  await ed.click();
  await page.keyboard.press('Control+End');
  await page.keyboard.press('Enter');
  await page.keyboard.type('E2E added line from the visual editor.');
  await page.screenshot({ path: OUT + '/shots/legal-3-visual-editor.png', fullPage: true });
  await page.click('button:text-is("Publish")');
  check('edited page publishes', await page.waitForSelector('text=Visitors now see this page', { timeout: 8000 }).then(() => true, () => false));
  check('"Use original text" offered after an edit', await page.locator('button:has-text("Use original text")').count() > 0);
  await page.click('button:has-text("Edit HTML")');
  check('HTML view shows the same text', (await page.locator('textarea').first().inputValue()).includes('E2E added line'));
  // Signed in as admin, a public page with a table (cookie policy) must not get the list page Export bar.
  await page.goto(FE + '/cookie-policy'); await page.waitForSelector('.fmt-cms', { timeout: 8000 }).catch(() => {});
  await page.waitForTimeout(800);
  check('admin sees no Export button on the cookie page', await page.locator('[data-testid=fmt-dt-export]').count() === 0);
  check('no page errors (admin)', errors.length === 0, errors.join(' | '));
  await ctx.close();

  // Website
  ({ ctx, page, errors } = await open(browser));
  for (const [path, text] of [['/terms-and-conditions', 'No copying, scraping'], ['/privacy-policy', 'Digital Personal Data Protection Act'], ['/cancellation-policy', 'Rules by product'], ['/refund-policy', 'When the money comes back'], ['/cookie-policy', 'What we use'], ['/disclaimer', 'E2E added line'], ['/grievance-redressal', 'Test Officer']]) {
    await page.goto(FE + path); await page.waitForLoadState('networkidle'); await page.waitForTimeout(300);
    const body = await page.locator('main, #root').first().textContent();
    check(`${path} shows the new page`, new URL(page.url()).pathname === path && body.includes(text), page.url() + ' ' + body.slice(0, 120));
    check(`${path} has company details and brand line`, body.includes('Afynd Private Limited') && !body.includes('{{'), body.slice(0, 200));
    await page.screenshot({ path: OUT + `/shots/legal-site${path.replace(/\//g, '-')}.png`, fullPage: false });
  }
  await page.goto(FE + '/no-such-page'); await page.waitForLoadState('networkidle'); await page.waitForTimeout(500);
  check('an unknown address still goes to the home page', new URL(page.url()).pathname === '/', page.url());
  for (const [href, label] of [['/cookie-policy', 'Cookie policy'], ['/grievance-redressal', 'Grievance redressal'], ['/terms-and-conditions', 'Terms of use']]) {
    check(`footer links ${label}`, await page.locator(`footer a[href="${href}"]:has-text("${label}")`).count() > 0);
  }
  await page.locator('footer').scrollIntoViewIfNeeded();
  await page.screenshot({ path: OUT + '/shots/legal-site-footer.png' });
  await page.locator('footer a[href="/cookie-policy"]').first().click(); await page.waitForTimeout(800);
  check('footer link opens the cookie page', new URL(page.url()).pathname === '/cookie-policy' && (await page.locator('h1').first().textContent()).includes('Cookie'));
  check('no page errors (website)', errors.length === 0, errors.join(' | '));
  await ctx.close();

  // Phone
  ({ ctx, page, errors } = await open(browser, { width: 390, height: 844 }));
  await page.goto(FE + '/grievance-redressal'); await page.waitForLoadState('networkidle'); await page.waitForTimeout(300);
  const sideways = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
  check('phone: grievance page fits the screen', !sideways);
  await page.screenshot({ path: OUT + '/shots/legal-phone-grievance.png', fullPage: false });
  await page.goto(FE + '/cancellation-policy'); await page.waitForLoadState('networkidle'); await page.waitForTimeout(300);
  await page.screenshot({ path: OUT + '/shots/legal-phone-cancellation.png', fullPage: false });
  check('no page errors (phone)', errors.length === 0, errors.join(' | '));
  await ctx.close();

  await browser.close();
  require('fs').writeFileSync(OUT + '/legal_pages_results.json', JSON.stringify(results, null, 1));
  const failed = results.filter(r => !r.ok).length;
  console.log(`${results.length - failed}/${results.length} passed`);
  process.exit(failed ? 1 : 0);
})();
