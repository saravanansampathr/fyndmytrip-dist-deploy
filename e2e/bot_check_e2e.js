const { chromium } = require('playwright');
// The bot check switched on, end to end: the website and portal solve the
// check (a stand-in Turnstile that always passes for a browser), get a human
// pass, and search / sign in / book as usual; a script with no pass is
// refused; a broken pass is renewed by itself. Needs the API started with
// CAPTCHA_PROVIDER=turnstile, CAPTCHA_SITE_KEY, CAPTCHA_SECRET and
// CAPTCHA_VERIFY_URL pointing at e2e/fake_captcha.py (see run_bot_check.sh).
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', SF = process.env.SF_URL || 'http://127.0.0.1:8030', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = (process.env.RESULTS_DIR || 'e2e/results') + '/bot-check';
const results = []; const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 300) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
// Stand-in for Cloudflare's script: a person "solves" it after a moment.
const FAKE_TURNSTILE = `window.turnstile={render:function(el,o){var b=typeof el==='string'?document.querySelector(el):el;b.setAttribute('data-fake-turnstile','1');setTimeout(function(){o.callback('good')},150);return 'w1'},remove:function(){},reset:function(){}};`;

async function open(browser, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 }, ...opts });
  const page = await ctx.newPage(); const errors = []; const calls = [];
  page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
  page.on('request', (r) => { if (/\/api\//.test(r.url())) calls.push({ url: r.url(), method: r.method(), pass: r.headers()['x-human-pass'] || '' }); });
  await page.route(/challenges\.cloudflare\.com\/turnstile/, (r) => r.fulfill({ contentType: 'application/javascript', body: FAKE_TURNSTILE }));
  await page.route('**/config.js', (r) => r.fulfill({ contentType: 'application/javascript', body: `window.FMT_CONFIG={apiBase:'${API}/api'}` }));
  await page.route(/fonts\.(googleapis|gstatic)\.com|picsum\.photos/, (r) => r.fulfill({ status: 200, body: '' }));
  await page.route('https://api-demo.fyndmytrip.com/**', async (route) => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers['host'];
    try { const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
  });
  return { ctx, page, errors, calls };
}
const post = (p, body, headers = {}) => fetch(API + '/api' + p, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...headers }, body: JSON.stringify(body) })
  .then(async (r) => [r.status, await r.json().catch(() => null)]);

(async () => {
  require('fs').mkdirSync(OUT, { recursive: true });
  const date = new Date(Date.now() + 20 * 864e5).toISOString().slice(0, 10);

  // 1. Scripts without a pass are refused everywhere that matters.
  const cfg = await fetch(API + '/api/bot-check').then((r) => r.json());
  check('API says the check is on (site key only, no secret)', cfg.enabled && cfg.site_key && !JSON.stringify(cfg).includes('e2e-secret'), JSON.stringify(cfg));
  for (const [p, body] of [['/flights/search', { origin: 'DEL', destination: 'BOM', departure_date: date, adults: 1 }], ['/auth/login', { email: 'customer@fyndmytrip.com', password: 'password' }],
    ['/auth/register', { name: 'Bot', email: 'bot@example.test', password: 'Password123!' }], ['/newsletter/subscribe', { email: 'bot@example.test' }], ['/bus/search', { from: 'Chennai', to: 'Bengaluru', date }]]) {
    const [st, j] = await post(p, body);
    check(`bot script refused: POST ${p}`, st === 422 && j && j.bot_check, `${st} ${JSON.stringify(j).slice(0, 120)}`);
  }
  const [bad] = await post('/bot-check', { captcha_token: 'robot' });
  check('a wrong check answer gets no pass', bad === 422, bad);
  const [okSt, okJ] = await post('/bot-check', { captcha_token: 'good' });
  check('a solved check gets a pass', okSt === 200 && okJ.pass, JSON.stringify(okJ));
  const [st2] = await post('/flights/search', { origin: 'DEL', destination: 'BOM', departure_date: date, adults: 1 }, { 'X-Human-Pass': okJ.pass });
  check('the pass opens search', st2 === 200, st2);

  const browser = await chromium.launch();

  // 2. Website: a visitor searches without noticing anything.
  let { ctx, page, errors, calls } = await open(browser);
  await page.goto(`${SF}/#/?s=flight`); await page.waitForSelector('form[data-search]');
  await page.click('form[data-search] button[type=submit]');
  const shown = await page.waitForSelector('[data-select]', { timeout: 25000 }).then(() => true, () => false);
  check('website: flight search shows results with the check on', shown);
  const s = calls.filter((c) => /flights\/search/.test(c.url) && c.method === 'POST');
  check('website: the search carried a human pass', s.some((c) => c.pass), JSON.stringify(s));
  await page.screenshot({ path: OUT + '/website-results.png' });

  // A pass that went bad (e.g. server key changed) is renewed by itself.
  await page.evaluate(() => sessionStorage.setItem('fmt:human-pass', JSON.stringify({ pass: 'broken.pass', expires_at: Math.floor(Date.now() / 1000) + 900 })));
  calls.length = 0;
  await page.goto(`${SF}/#/?s=bus`); await page.waitForSelector('form[data-search]');
  await page.click('form[data-search] button[type=submit]');
  const again = await page.waitForSelector('[data-select]', { timeout: 25000 }).then(() => true, () => false);
  const busCalls = calls.filter((c) => /bus\/search/.test(c.url));
  check('website: a broken pass is renewed and the search still works', again && busCalls.length >= 2 && busCalls[0].pass === 'broken.pass' && busCalls[busCalls.length - 1].pass && busCalls[busCalls.length - 1].pass !== 'broken.pass', JSON.stringify(busCalls));
  check('website: no page errors', errors.length === 0, errors.join(' | '));
  await ctx.close();

  // 3. Portal: signing in needs the check and works for a person.
  ({ ctx, page, errors, calls } = await open(browser));
  await page.goto(FE + '/login'); await page.fill('input[type=email]', 'customer@fyndmytrip.com'); await page.fill('input[type=password]', 'password');
  await Promise.all([page.waitForLoadState('networkidle'), page.click('button[type=submit]')]); await page.waitForTimeout(1500);
  check('portal: a person signs in with the check on', !/\/login/.test(page.url()), page.url());
  const l = calls.filter((c) => /auth\/login/.test(c.url));
  check('portal: sign-in carried a human pass', l.some((c) => c.pass), JSON.stringify(l));
  await page.goto(FE + '/my-bookings'); await page.waitForLoadState('networkidle');
  check('portal: signed-in pages work', (await page.locator('text=/My Trips|My bookings|Upcoming/i').count()) > 0);
  check('portal: no page errors', errors.length === 0, errors.join(' | '));
  await page.screenshot({ path: OUT + '/portal-signed-in.png' });
  await ctx.close();

  // 4. Phone-width website (same code path as the app's web build).
  ({ ctx, page, errors, calls } = await open(browser, { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true }));
  await page.goto(`${SF}/#/?s=hotel`); await page.waitForSelector('form[data-search]');
  await page.click('form[data-search] button[type=submit]');
  check('phone: hotel search works with the check on', await page.waitForSelector('[data-select]', { timeout: 25000 }).then(() => true, () => false));
  check('phone: no page errors', errors.length === 0, errors.join(' | '));
  await ctx.close();

  // 5. The app's check page.
  const w = await fetch(API + '/api/bot-check/widget');
  const html = await w.text();
  check('app check page is served with its own policy', w.ok && html.includes('ReactNativeWebView') && /challenges\.cloudflare\.com/.test(w.headers.get('content-security-policy') || ''), w.headers.get('content-security-policy'));

  await browser.close();
  const failed = results.filter((r) => !r.ok);
  require('fs').writeFileSync(OUT + '/results.json', JSON.stringify(results, null, 1));
  console.log(`\nbot check: ${results.length - failed.length}/${results.length} passed`);
  process.exit(failed.length ? 1 : 0);
})();
