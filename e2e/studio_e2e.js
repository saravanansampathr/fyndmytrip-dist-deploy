// Theme studio + OTA kit + admin command center, in a browser:
//  1. Theme studio (storefront/studio.html): every template is listed, the
//     search and dark filter work, and all six journey pages render in both
//     the desktop and the phone frame from sample data, with nothing booked.
//  2. OTA kit on the real storefront: offers, routes board, destinations,
//     From/To swap, results filters (non-stop, airline), quick sort, badges.
//  3. Portal: the dashboard command center for admins, the Theme studio page,
//     and choosing a template for a white-label partner from the embedded
//     studio, saved through the real settings form.
// Env: API_URL, FE_URL, SF_URL, RESULTS_DIR. Run via e2e/run.sh.
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const API = process.env.API_URL || 'http://127.0.0.1:8010';
const FE = process.env.FE_URL || 'http://127.0.0.1:8020';
const SF = process.env.SF_URL || 'http://127.0.0.1:8030';
const OUT = process.env.RESULTS_DIR || 'e2e/results';
fs.mkdirSync(OUT, { recursive: true });
const results = [];
const check = (name, ok, detail = '') => { results.push({ name, ok: !!ok, detail: String(detail).slice(0, 300) }); console.log((ok ? 'PASS ' : 'FAIL ') + name + (ok ? '' : '  -> ' + detail)); };

async function context(browser, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 }, ...opts });
  await ctx.route('https://api-demo.fyndmytrip.com/**', async (route) => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    try { const r = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: r, headers: { ...r.headers(), 'access-control-allow-origin': '*' } }); } catch { await route.abort(); }
  });
  // The portal embeds the storefront from /store/ on the same host (as on demo).
  const feStore = new RegExp('^' + FE.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '/store/');
  await ctx.route(feStore, async (route) => { const r = await route.fetch({ url: route.request().url().replace(FE + '/store/', SF + '/') }); await route.fulfill({ response: r }); });
  await ctx.route(/fonts\.(googleapis|gstatic)\.com|picsum\.photos/, (r) => r.abort());
  return ctx;
}
const settle = async (p, ms = 500) => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(ms); };

async function frameReady(frame, sel) {
  try { await frame.waitForSelector(sel, { timeout: 15000 }); return true; } catch { return false; }
}

(async () => {
  const { TEMPLATES } = await import(path.resolve(__dirname, '../storefront/js/templates.js'));
  const browser = await chromium.launch();
  const errors = [];

  // ---------------------------------------------------------------- 1. studio
  {
    const ctx = await context(browser); const p = await ctx.newPage();
    p.on('pageerror', (e) => errors.push('studio: ' + e.message));
    await p.goto(SF + '/studio.html'); await settle(p);
    check(`studio lists all ${TEMPLATES.length} templates`, await p.locator('.st-item').count() === TEMPLATES.length, await p.locator('.st-item').count());
    await p.fill('#st-q', 'luxury'); await p.waitForTimeout(200);
    const lux = await p.locator('.st-item').allTextContents();
    check('studio search filters by audience', lux.length > 0 && lux.length < TEMPLATES.length && lux.every((t) => /luxury/i.test(t)), lux.join('|'));
    await p.fill('#st-q', ''); await p.click('[data-scheme=dark]'); await p.waitForTimeout(200);
    check('studio dark filter shows only dark templates', await p.locator('.st-item').count() === TEMPLATES.filter((t) => t.dark).length);
    await p.click('[data-scheme=""]');

    const PAGES = { home: '.k-hero form[data-search]', results: '[data-select]', details: '[data-continue]', travellers: 'form[data-trav]', payment: '[data-pay], [data-pay-now]', done: '.ota-done' };
    const pick = [TEMPLATES[0], TEMPLATES[14], TEMPLATES[39]];
    for (const t of pick) {
      await p.click(`.st-item[data-id="${t.id}"]`); await settle(p, 300);
      check(`studio T${t.id}: heading shows ${t.name}`, (await p.locator('.st-meta h2').textContent()).includes(t.name));
      for (const [page, sel] of Object.entries(PAGES)) {
        await p.click(`[data-page=${page}]`);
        const desk = p.frameLocator('#st-desk'); const ph = p.frameLocator('#st-ph');
        const okD = await desk.locator(sel).first().waitFor({ timeout: 15000 }).then(() => true).catch(() => false);
        const okP = await ph.locator(sel).first().waitFor({ timeout: 15000 }).then(() => true).catch(() => false);
        const tpl = await p.frame({ url: /index\.html/ })?.evaluate(() => document.documentElement.dataset.template).catch(() => null);
        check(`studio T${t.id} ${page}: desktop and phone frames render`, okD && okP, `desktop ${okD} phone ${okP} template ${tpl}`);
      }
    }
    // The frames really use the chosen template.
    const deskFrame = p.frames().find((f) => /index\.html\?template=40/.test(f.url()));
    check('studio frame applies the chosen template', deskFrame && await deskFrame.evaluate(() => document.documentElement.dataset.template) === TEMPLATES[39].slug, deskFrame?.url());
    // Preview never books or pays, and never touches a real session.
    await p.click('[data-page=payment]');
    const desk = p.frameLocator('#st-desk');
    const btn = desk.locator('[data-pm]').first();
    await desk.locator('[data-pay], [data-pay-now]').first().waitFor({ timeout: 15000 }).catch(() => {});
    if (await btn.count()) await btn.click();
    else if (await desk.locator('input[name=pm]').count()) await desk.locator('input[name=pm]').first().check();
    else await desk.locator('[data-pm-select]').selectOption({ index: 1 });
    const pay = desk.locator('[data-pay]');
    if (await pay.count() && await pay.isEnabled()) await pay.click();
    const toast = await desk.locator('.toast').first().textContent({ timeout: 5000 }).catch(() => '');
    check('preview refuses to take a payment', /theme preview/i.test(toast), toast);
    const keys = deskFrame ? await deskFrame.evaluate(() => Object.keys(sessionStorage)) : [];
    check('preview keeps its sample data apart from a real session', keys.length > 0 && keys.every((k) => k.startsWith('fmtpv:')), keys.join());
    // Device switch.
    await p.click('[data-device=phone]'); await p.waitForTimeout(200);
    check('phone-only view hides the desktop frame', !(await p.locator('.st-desk').isVisible()) && await p.locator('.st-phone').isVisible());
    await p.screenshot({ path: path.join(OUT, 'studio.png') });
    // Studio itself at phone width: no sideways scroll.
    await p.setViewportSize({ width: 390, height: 844 }); await p.waitForTimeout(300);
    const over = await p.evaluate(() => document.documentElement.scrollWidth - innerWidth);
    check('studio fits a phone screen (no horizontal scroll)', over <= 1, over);
    await ctx.close();
  }

  // ---------------------------------------------------------------- 2. OTA kit
  {
    const ctx = await context(browser); const p = await ctx.newPage();
    p.on('pageerror', (e) => errors.push('storefront: ' + e.message));
    await p.goto(SF + '/?template=1#/'); await settle(p, 800);
    check('home: hero horizon illustration', await p.locator('.k-hero .k-scene svg').count() === 1);
    check('home: promise strip', await p.locator('.k-promise li').count() === 4);
    check('home: offer tickets from active coupons', await p.locator('.k-coupon').count() >= 1);
    // Since the Dec 3 home page: flights show "Popular flights / hotels / holiday packages" sections,
    // and the departures board shows for the other services.
    const heads = await p.locator('section h2').allTextContents();
    check('home: popular flights, hotels and holiday sections', ['Popular flights', 'Popular hotels', 'Popular holiday packages'].every((h) => heads.includes(h)), heads.join(' | '));
    await p.goto(SF + '/?template=1#/?s=bus'); await settle(p, 800);
    check('home: departures board of popular bus routes', await p.locator('.k-route').count() === 4);
    await p.goto(SF + '/?template=1#/'); await p.reload(); await settle(p, 800);
    check('footer: payment marks', await p.locator('.k-pay img').count() === 5);
    await p.click('.k-swap');
    check('From/To swap', await p.inputValue('[name=origin]') === 'BOM' && await p.inputValue('[name=destination]') === 'DEL');
    await p.click('.k-swap');
    await p.locator('.hero-card form [type=submit]').first().click(); await settle(p, 800);
    check('search box runs a search', /#\/results\/flight\?/.test(p.url()) && await p.locator('[data-select]').count() > 0, p.url());
    check('results: search summary', /DEL\s*→\s*BOM/.test(await p.locator('.k-summary').textContent()));
    const total = await p.locator('[data-select]').count();
    await p.click('[data-fstops="0"]'); await p.waitForTimeout(200);
    const facts = await p.locator('.res-body .facts').allTextContents();
    check('results: non-stop filter keeps only non-stop flights', facts.length > 0 && facts.length < total && facts.every((f) => /Non-stop/.test(f)), `${facts.length}/${total}`);
    await p.click('[data-fstops="0"]'); await p.waitForTimeout(200);
    const airline = await p.locator('[data-fcar]').first().getAttribute('data-fcar');
    await p.click(`[data-fcar="${airline}"]`); await p.waitForTimeout(200);
    const titles = await p.locator('.res-body h3').allTextContents();
    check('results: airline filter', titles.length > 0 && titles.every((t) => t.startsWith(airline)), titles.join('|'));
    await p.click('[data-freset]'); await p.waitForTimeout(200);
    check('results: clear filters restores every flight', await p.locator('[data-select]').count() === total);
    check('results: cheapest badge', await p.locator('.k-badge-cheapest').count() === 1);
    await p.click('[data-qsort=fast]'); await p.waitForTimeout(200);
    const durs = (await p.locator('.res-body .track small').allTextContents()).map((s) => { const m = s.match(/(\d+)h (\d+)m/); return m ? +m[1] * 60 + +m[2] : 0; });
    check('results: "Fastest" sorts by duration', durs.length > 1 && durs.every((d, i) => !i || d >= durs[i - 1]), durs.join());
    // Phone: no sideways scroll on the new home and results.
    const ph = await context(browser, { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true }); const q = await ph.newPage();
    for (const t of [1, 4, 15, 30]) {
      await q.goto(`${SF}/?template=${t}#/`); await settle(q, 600);
      const o = await q.evaluate(() => document.documentElement.scrollWidth - innerWidth);
      check(`phone T${t} home: no horizontal scroll`, o <= 1, o);
    }
    await ph.close(); await ctx.close();
  }

  // ---------------------------------------------------------------- 3. portal
  {
    const ctx = await context(browser); const p = await ctx.newPage();
    p.on('pageerror', (e) => errors.push('portal: ' + e.message));
    await p.goto(FE + '/login');
    await p.fill('input[type=email]', 'admin@fyndmytrip.com'); await p.fill('input[type=password]', 'password');
    await Promise.all([p.waitForLoadState('networkidle'), p.click('button[type=submit]')]); await p.waitForTimeout(800);
    await p.goto(FE + '/dashboard'); await settle(p, 1200);
    const cc = p.getByTestId('fmt-command-center');
    check('dashboard: command center for admins', await cc.isVisible());
    const bookings = await p.getByTestId('fmt-kpi-bookings').locator('b').textContent();
    const tok = await p.evaluate(() => { for (const k of Object.keys(localStorage)) { const v = localStorage.getItem(k); if (/token/i.test(k) && v && v.length > 20) return v.replace(/^"|"$/g, ''); } return null; });
    const month = new Date(); const from = `${month.getFullYear()}-${String(month.getMonth() + 1).padStart(2, '0')}-01`;
    const sum = tok ? await fetch(`${API}/api/reports/summary?from=${from}&to=${new Date().toISOString().slice(0, 10)}`, { headers: { Accept: 'application/json', Authorization: 'Bearer ' + tok } }).then((r) => r.json()).catch(() => null) : null;
    check('dashboard: bookings KPI matches the reports API', /^\d+$/.test(bookings.trim()) && (!sum || +bookings === sum.data.totals.bookings_count), `${bookings} vs ${sum && sum.data.totals.bookings_count}`);
    check('dashboard: sales by service (bar, or a prompt when there are no sales)', await p.locator('.fmt-mix-bar i').count() > 0 || await p.locator('.fmt-mix .fmt-muted').count() > 0);
    await p.click('.fmt-seg [role=radio]:has-text("Today")'); await settle(p, 600);
    check('dashboard: period switch', (await p.locator('.fmt-seg [aria-checked=true]').textContent()) === 'Today');
    await p.screenshot({ path: path.join(OUT, 'command-center.png'), fullPage: false });
    await p.locator('.fmt-act:has-text("Theme studio")').click(); await settle(p, 1000);
    check('Theme studio page in the portal', p.url().endsWith('/theme-studio') && await p.frameLocator('[data-testid=fmt-studio-frame]').locator('.st-item').count() === TEMPLATES.length, p.url());
    check('Theme studio in the admin menu', await p.locator('nav a[href="/theme-studio"], aside a[href="/theme-studio"]').count() > 0);

    // Choose a template for the white-label demo partner from the embedded studio.
    const login = await fetch(API + '/api/auth/login', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ email: 'admin@fyndmytrip.com', password: 'password' }) }).then((r) => r.json());
    const tenants = await fetch(API + '/api/tenants?per_page=50', { headers: { Accept: 'application/json', Authorization: 'Bearer ' + login.token } }).then((r) => r.json());
    const wl = (tenants.data || []).find((t) => /white-label/i.test(t.name) && t.type !== 'master') || (tenants.data || [])[1];
    await p.goto(`${FE}/tenants/${wl.id}/whitelabel`); await settle(p, 1500);
    const frame = p.frameLocator('[data-testid=fmt-studio-picker] iframe');
    check('white-label settings: embedded Theme studio', await frame.locator('.st-item').count() === TEMPLATES.length);
    check('white-label settings: preview shows the partner\'s name', await frame.locator('#st-url').textContent().then((t) => !/127\.0\.0\.1/.test(t)).catch(() => false));
    const before = await fetch(`${API}/api/tenants/${wl.id}/whitelabel`, { headers: { Accept: 'application/json', Authorization: 'Bearer ' + login.token } }).then((r) => r.json()).catch(() => ({}));
    const target = TEMPLATES.find((t) => t.id !== (before.data || before).template_id && t.id > 1);
    await frame.locator(`.st-item[data-id="${target.id}"]`).click();
    // Full-screen preview before choosing: overlay + the studio's own full-screen layout, same iframe (no reload).
    const iframeBefore = await p.locator('[data-testid=fmt-studio-picker] iframe').elementHandle();
    await p.getByTestId('fmt-studio-full').click(); await p.waitForTimeout(800);
    const fullOn = await p.locator('.fmt-studio-frame.full').count() === 1;
    const studioFocus = await frame.locator('html.st-focus').count() === 1 && !(await frame.locator('.st-side').isVisible().catch(() => false));
    const sameFrame = await iframeBefore.evaluate((el) => el.isConnected);
    check('Preview full screen: overlay, studio in full-screen layout, no reload', fullOn && studioFocus && sameFrame, JSON.stringify({ fullOn, studioFocus, sameFrame }));
    await frame.locator('[data-device=phone]').click(); await frame.locator('[data-page=payment]').click(); await p.waitForTimeout(600);
    check('full screen: phone payment page shown', await frame.locator('#st-ph').isVisible() && await frame.locator('#st-ph').evaluate((f) => /#\/payment\//.test(f.contentWindow.location.href)));
    await frame.locator('#st-focus').click(); await p.waitForTimeout(600);
    check('Exit full screen closes the overlay', await p.locator('.fmt-studio-frame.full').count() === 0 && await frame.locator('html.st-focus').count() === 0);
    await frame.locator('#st-use').click(); await p.waitForTimeout(500);
    check('"Use this template" picks it in the settings form', /Current: /.test(await p.locator('.fmt-studio-bar b').textContent()) && (await p.locator('.fmt-studio-bar b').textContent()).includes(target.name), await p.locator('.fmt-studio-bar b').textContent());
    const save = p.locator('button[type=submit], button:has-text("Save")').filter({ visible: true }).last();
    await save.click(); await settle(p, 1200);
    const prof = await fetch(`${API}/api/tenants/${wl.id}/whitelabel`, { headers: { Accept: 'application/json', Authorization: 'Bearer ' + login.token } }).then((r) => r.json()).catch(() => ({}));
    const saved = (prof.data || prof).template_id;
    check('saved template reaches the API', saved === target.id, JSON.stringify(prof).slice(0, 200));
    await ctx.close();
  }

  check('no page errors', errors.length === 0, errors.join(' | '));
  await browser.close();
  fs.writeFileSync(path.join(OUT, 'studio_results.json'), JSON.stringify(results, null, 1));
  const failed = results.filter((r) => !r.ok).length;
  console.log(`${results.length - failed}/${results.length} studio checks passed`);
  process.exit(failed ? 1 : 0);
})();
