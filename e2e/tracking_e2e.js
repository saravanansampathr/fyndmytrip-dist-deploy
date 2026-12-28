const { chromium } = require('playwright');
// Analytics and ads tags (Dec 26 2026): Admin settings -> Analytics & ads saves IDs per website;
// the website shows a cookie banner and loads Google Analytics / Google Ads / Meta Pixel only
// after Accept; page views, searches, checkout and a paid booking are reported (the booking once);
// "Only essential" loads nothing. Google and Meta are stubbed: nothing leaves the test machine.
// Needs: fresh DB (reset_db.sh), API at API_URL, built site at FE_URL.
const fs = require('fs');
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
fs.mkdirSync(OUT + '/shots', { recursive: true });
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 400) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const settle = async p => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(900); };
const TAGS = { ga4_id: 'G-E2ETRACK1', google_ads_id: 'AW-123456789', google_ads_purchase_label: 'PurchLbl01', meta_pixel_id: '123456789012345', ask_consent: true };

async function call(method, path, body, token) {
  const headers = { accept: 'application/json', 'content-type': 'application/json' };
  if (token) headers.authorization = 'Bearer ' + token;
  const r = await fetch(API + '/api' + path, { method, headers, body: body ? JSON.stringify(body) : undefined });
  let j = {}; try { j = await r.json(); } catch (e) { /* empty */ }
  return { status: r.status, json: j };
}

async function session(browser, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 }, ...opts });
  const page = await ctx.newPage(); const st = { errors: [], google: [], meta: [] };
  page.on('pageerror', e => st.errors.push(e.message));
  await page.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    try { const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
  });
  // Google and Meta scripts are answered with an empty script, and recorded.
  await page.route(/https:\/\/(www\.googletagmanager\.com|connect\.facebook\.net)\/.*/, route => {
    (route.request().url().includes('facebook') ? st.meta : st.google).push(route.request().url());
    route.fulfill({ status: 200, contentType: 'application/javascript', body: '/* stub */' });
  });
  await page.route(/https:\/\/([a-z0-9-]+\.)?(google-analytics\.com|facebook\.com|doubleclick\.net|googleadservices\.com)\/.*/, route => route.fulfill({ status: 204, body: '' }));
  return { ctx, page, st };
}
// Every gtag call so far, as arrays: ['event','purchase',{...}]
const gtagCalls = page => page.evaluate(() => (window.dataLayer || []).filter(a => a && typeof a === 'object' && typeof a.length === 'number').map(a => Array.prototype.slice.call(a)));
const fbqCalls = page => page.evaluate(() => ((window.fbq && window.fbq.queue) || []).map(a => Array.prototype.slice.call(a)));

(async () => {
  const browser = await chromium.launch();
  const admin = (await call('POST', '/auth/login', { email: 'admin@fyndmytrip.com', password: 'password' })).json.token;
  check('admin signs in', !!admin);

  // ---- 1. no IDs yet: no banner, nothing loads
  let s = await session(browser);
  await s.page.goto(FE + '/'); await settle(s.page);
  check('without IDs there is no cookie banner', await s.page.locator('[data-testid=cookie-banner]').count() === 0);
  check('without IDs nothing loads from Google or Meta', s.st.google.length === 0 && s.st.meta.length === 0, JSON.stringify(s.st));
  await s.ctx.close();

  // ---- 2. Admin settings -> Analytics & ads
  s = await session(browser);
  await s.page.goto(FE + '/login');
  await s.page.fill('input[type=email]', 'admin@fyndmytrip.com');
  await s.page.fill('input[type=password]', 'password');
  await Promise.all([s.page.waitForLoadState('networkidle'), s.page.click('button[type=submit]')]);
  await s.page.waitForTimeout(800);
  await s.page.goto(FE + '/admin-settings'); await settle(s.page);
  await s.page.click('button:has-text("Analytics & ads")');
  check('Analytics & ads screen says nothing is live yet', await s.page.waitForSelector('[data-testid=tags-live]:has-text("No tags are live")', { timeout: 8000 }).then(() => true, () => false));
  check('screen has the website picker, enquiry label and consent switch',
    await s.page.locator('select').count() > 0 && await s.page.locator('text=Google Ads enquiry conversion label').count() > 0 && await s.page.locator('text=Ask visitors first').count() > 0);
  check('the consent switch starts on', await s.page.locator('label:has-text("Ask visitors first") input[type=checkbox]').isChecked());
  const fill = async (label, v) => { await s.page.locator(`label:text-is("${label}") + *`).fill(v); };
  await fill('Google Analytics 4 ID', TAGS.ga4_id);
  await fill('Meta (Facebook) Pixel ID', TAGS.meta_pixel_id);
  await fill('Google Ads ID', TAGS.google_ads_id);
  await fill('Google Ads purchase conversion label', TAGS.google_ads_purchase_label);
  await s.page.click('button:has-text("Save tags")'); await settle(s.page);
  check('saved, and the screen lists what is live', await s.page.locator('[data-testid=tags-live]:has-text("Google Analytics, Google Ads, Meta Pixel")').count() > 0,
    await s.page.locator('[data-testid=tags-live]').textContent().catch(() => ''));
  await s.page.screenshot({ path: OUT + '/shots/tracking-1-admin.png', fullPage: true });
  check('staff see no cookie banner and load no tags', await s.page.locator('[data-testid=cookie-banner]').count() === 0 && s.st.google.length === 0, JSON.stringify(s.st.google));
  await s.ctx.close();
  const saved = (await call('GET', '/whitelabel/current')).json.data?.tracking || {};
  check('the website reads the IDs with consent on', saved.ga4_id === TAGS.ga4_id && saved.ask_consent === true, JSON.stringify(saved));

  // ---- 3. a visitor: banner first, nothing loads until Accept
  for (const [name, opts] of [['desktop', {}], ['phone', { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true }]]) {
    s = await session(browser, opts);
    await s.page.goto(FE + '/'); await settle(s.page);
    check(`${name}: cookie banner shows`, await s.page.locator('[data-testid=cookie-banner]').isVisible());
    check(`${name}: nothing loads before Accept`, s.st.google.length === 0 && s.st.meta.length === 0, JSON.stringify(s.st));
    if (name === 'phone') {
      const box = await s.page.locator('[data-testid=cookie-banner]').boundingBox();
      check('phone: banner fits the screen width', box && box.x >= 0 && box.x + box.width <= 390, JSON.stringify(box));
    }
    await s.page.screenshot({ path: `${OUT}/shots/tracking-2-banner-${name}.png` });
    await s.page.click('[data-testid=cookie-accept]'); await s.page.waitForTimeout(1200);
    check(`${name}: Accept loads Google and Meta`, s.st.google.some(u => u.includes('id=G-E2ETRACK1')) && s.st.meta.length > 0, JSON.stringify(s.st));
    let g = await gtagCalls(s.page);
    check(`${name}: page view sent`, g.some(a => a[0] === 'event' && a[1] === 'page_view'), JSON.stringify(g).slice(0, 300));
    check(`${name}: Meta page view sent`, (await fbqCalls(s.page)).some(a => a[0] === 'track' && a[1] === 'PageView'));
    await s.ctx.close();
  }

  // ---- 4. events: search, checkout, a paid booking once
  s = await session(browser);
  await s.page.goto(FE + '/'); await settle(s.page);
  await s.page.click('[data-testid=cookie-accept]'); await s.page.waitForTimeout(800);
  await s.page.evaluate(() => { history.pushState({}, '', '/flights?origin=DEL&destination=BOM'); });
  await s.page.waitForTimeout(900);
  let g = await gtagCalls(s.page);
  check('search reported on a flights search', g.some(a => a[0] === 'event' && a[1] === 'search' && a[2].search_term === 'flights'), JSON.stringify(g.filter(a => a[0] === 'event')).slice(0, 300));
  await s.page.evaluate(() => { history.pushState({}, '', '/flights/checkout'); });
  await s.page.waitForTimeout(900);
  g = await gtagCalls(s.page);
  check('checkout reported', g.some(a => a[0] === 'event' && a[1] === 'begin_checkout'));
  // The booking pages show this heading once paid.
  const confirm = () => s.page.evaluate(() => { const d = document.createElement('section'); d.className = 'rounded-xl'; d.innerHTML = '<h2>Booking confirmed</h2><p>Booking ID FMTFL26122699</p>'; document.body.appendChild(d); });
  await confirm(); await s.page.waitForTimeout(900);
  g = await gtagCalls(s.page);
  const purchases = g.filter(a => a[0] === 'event' && a[1] === 'purchase');
  check('a paid booking is reported as a purchase with its booking ID', purchases.length === 1 && purchases[0][2].transaction_id === 'FMTFL26122699', JSON.stringify(purchases));
  check('Google Ads purchase conversion sent', g.some(a => a[0] === 'event' && a[1] === 'conversion' && a[2].send_to === 'AW-123456789/PurchLbl01'));
  check('Meta Purchase sent', (await fbqCalls(s.page)).some(a => a[0] === 'track' && a[1] === 'Purchase'));
  await confirm(); await s.page.waitForTimeout(900);
  await s.page.reload(); await settle(s.page);
  await confirm(); await s.page.waitForTimeout(900);
  g = await gtagCalls(s.page);
  check('the same booking is not reported twice (also after a reload)', !g.some(a => a[0] === 'event' && a[1] === 'purchase'), JSON.stringify(g.filter(a => a[1] === 'purchase')));
  check('footer has Cookie settings', await s.page.locator('[data-testid=cookie-settings]').count() > 0);
  check('no page errors', s.st.errors.length === 0, s.st.errors.join(' | '));
  await s.ctx.close();

  // ---- 5. Only essential: nothing loads, and the choice is kept
  s = await session(browser);
  await s.page.goto(FE + '/'); await settle(s.page);
  await s.page.click('[data-testid=cookie-essential]'); await s.page.waitForTimeout(500);
  await s.page.goto(FE + '/flights'); await settle(s.page);
  check('Only essential: no banner again and nothing loads', await s.page.locator('[data-testid=cookie-banner]').count() === 0 && s.st.google.length === 0 && s.st.meta.length === 0, JSON.stringify(s.st));
  await s.ctx.close();

  await browser.close();
  fs.writeFileSync(OUT + '/tracking_results.json', JSON.stringify(results, null, 1));
  const failed = results.filter(r => !r.ok).length;
  console.log(`\ntracking: ${results.length - failed} passed, ${failed} failed`);
  process.exit(failed ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
