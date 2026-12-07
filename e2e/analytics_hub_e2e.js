// Analytics & operations hub, in a browser (data from e2e/analytics_hub_seed.php):
//  1. Analytics: KPIs, trend, pipeline, funnel, insights; service tabs and
//     date presets change the numbers and the URL; numbers match the API.
//  2. Bookings desk: search, status chips, page size 25/50/100 with page
//     count, booking drawer.
//  3. Group desk: group requests for every service with stage counts,
//     service tabs and search; a row opens that request's own page.
//  4. Global search (Ctrl+K) finds a booking and opens it.
//  5. Template picker: gallery Preview opens that template full screen
//     (same iframe, no reload), next template, Choose marks it unsaved.
//  6. Phone layout: every page fits a 390 px screen without sideways scroll.
// Holiday & group pricing and AI & automation have their own tests.
// Screenshots go to RESULTS_DIR/analytics-hub/. Env: API_URL, FE_URL, SF_URL.
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const API = process.env.API_URL || 'http://127.0.0.1:8010';
const FE = process.env.FE_URL || 'http://127.0.0.1:8020';
const SF = process.env.SF_URL || 'http://127.0.0.1:8030';
const OUT = path.join(process.env.RESULTS_DIR || 'e2e/results', 'analytics-hub');
fs.mkdirSync(OUT, { recursive: true });
const results = [];
const check = (name, ok, detail = '') => { results.push({ name, ok: !!ok, detail: String(detail).slice(0, 300) }); console.log((ok ? 'PASS ' : 'FAIL ') + name + (ok ? '' : '  -> ' + detail)); };
const esc = (s) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

async function context(browser, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 }, ...opts });
  await ctx.route('https://api-demo.fyndmytrip.com/**', async (route) => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    try { const r = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: r, headers: { ...r.headers(), 'access-control-allow-origin': '*' } }); } catch { await route.abort(); }
  });
  await ctx.route(new RegExp('^' + esc(FE) + '/store/'), async (route) => { const r = await route.fetch({ url: route.request().url().replace(FE + '/store/', SF + '/') }); await route.fulfill({ response: r }); });
  await ctx.route(/fonts\.(googleapis|gstatic)\.com|picsum\.photos/, (r) => r.abort());
  return ctx;
}
const settle = async (p, ms = 600) => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(ms); };
async function login(p, email = 'admin@fyndmytrip.com') {
  await p.goto(FE + '/login');
  await p.fill('input[type=email]', email); await p.fill('input[type=password]', 'password');
  await p.click('button[type=submit]'); await p.waitForURL((u) => !/\/login/.test(u.pathname), { timeout: 15000 }).catch(() => {});
  await settle(p);
}
async function api(pathname, token, opts = {}) {
  const r = await fetch(API + '/api' + pathname, { ...opts, headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: 'Bearer ' + token, ...(opts.headers || {}) } });
  return r.json();
}

(async () => {
  const browser = await chromium.launch();
  const errors = [];
  const tok = (await fetch(API + '/api/auth/login', { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json' }, body: JSON.stringify({ email: 'admin@fyndmytrip.com', password: 'password' }) }).then((r) => r.json())).token;

  const ctx = await context(browser); const p = await ctx.newPage();
  p.on('pageerror', (e) => errors.push(e.message));
  p.on('dialog', (d) => d.accept());
  await login(p);

  // ------------------------------------------------------------ 1. analytics
  {
    await p.goto(FE + '/analytics'); await settle(p, 1200);
    check('analytics page renders', await p.getByTestId('fa-analytics').isVisible());
    const ov = (await api('/analytics/overview?range=last_30', tok)).data;
    const kpiText = await p.getByTestId('fa-kpi-bookings').innerText().catch(() => '');
    check('paid bookings KPI matches the API', kpiText.replace(/,/g, '').includes(String(ov.kpis.find((k) => k.key === 'bookings').value)), `${kpiText} vs ${ov.kpis.find((k) => k.key === 'bookings').value}`);
    for (const id of ['fa-trend', 'fa-pipeline', 'fa-funnel', 'fa-insights']) check(`analytics shows ${id}`, await p.getByTestId(id).count() > 0);
    check('analytics draws the world map', await p.locator('.fa-map svg path').count() > 50, await p.locator('.fa-map svg path').count());
    await p.screenshot({ path: path.join(OUT, 'analytics-desktop.png'), fullPage: true });
    await p.getByRole('tab', { name: /^Flights/ }).first().click(); await settle(p, 900);
    check('service tab puts module in the URL', /module=flight/.test(p.url()), p.url());
    const fl = (await api('/analytics/overview?range=last_30&module=flight', tok)).data;
    const k2 = await p.getByTestId('fa-kpi-bookings').innerText().catch(() => '');
    check('flight tab KPI matches the API', k2.replace(/,/g, '').includes(String(fl.kpis.find((k) => k.key === 'bookings').value)), `${k2} vs ${fl.kpis.find((k) => k.key === 'bookings').value}`);
    await p.getByRole('radio', { name: '1 year' }).first().click(); await settle(p, 900);
    check('1 year preset in the URL', /range=last_365|range=year/.test(p.url()), p.url());
  }

  // -------------------------------------------------------- 2. bookings desk
  {
    await p.goto(FE + '/bookings-desk?range=last_365'); await settle(p, 1200);
    check('bookings desk renders', await p.getByTestId('fa-bookings-desk').isVisible());
    const pager = await p.locator('.fa-pager').innerText();
    check('pager shows page count', /Page 1 of \d+/.test(pager), pager);
    const rows25 = await p.locator('.fa-t tbody tr').count();
    await p.locator('.fa-pager select').selectOption('50'); await settle(p, 900);
    const rows50 = await p.locator('.fa-t tbody tr').count();
    check('page size 25 then 50', rows25 === 25 && rows50 === 50, `${rows25} / ${rows50}`);
    await p.locator('.fa-pager select').selectOption('100'); await settle(p, 900);
    check('page size 100', await p.locator('.fa-t tbody tr').count() === 100);
    await p.getByRole('button', { name: /^Failed \d+/ }).click(); await settle(p, 900);
    const st = await p.locator('.fa-t tbody tr').allInnerTexts();
    check('status chip filters to failed', st.length > 0 && st.every((t) => /failed/i.test(t)), st.slice(0, 3).join(' | '));
    const code = (await p.locator('.fa-t tbody tr td').first().innerText()).trim();
    await p.getByTestId('fa-bk-search').fill(code.slice(-6)); await settle(p, 1200);
    check('search finds the booking', (await p.locator('.fa-t tbody tr').count()) >= 1 && (await p.locator('.fa-t tbody').innerText()).includes(code), code);
    await p.locator('.fa-t tbody tr').first().click(); await settle(p, 900);
    await p.getByTestId('fa-bk-drawer').waitFor({ timeout: 10000 }).catch(() => {});
    check('booking drawer opens with details', await p.getByTestId('fa-bk-drawer').isVisible() && await p.getByText('Booking ' + code).isVisible());
    await p.screenshot({ path: path.join(OUT, 'bookings-desk-drawer.png') });
    await p.keyboard.press('Escape'); await p.waitForTimeout(300);
  }

  // ----------------------------------------------------------- 3. group desk
  {
    await p.goto(FE + '/group-desk'); await settle(p, 1000);
    check('group desk renders', await p.getByTestId('fa-group-desk').isVisible());
    const rows = await p.locator('.fa-t tbody tr').allInnerTexts();
    check('group desk lists requests for several services', rows.length === 6 && ['Visa', 'Buses', 'Cruises', 'Flights'].every((m) => rows.some((r) => r.includes(m))), rows.join(' | ').slice(0, 300));
    const stages = await p.locator('.fa-stages').innerText();
    check('stage counts: 3 new, 1 quoted, 1 accepted, 1 confirmed', /New\s*3/.test(stages) && /Quoted\s*1/.test(stages) && /Accepted\s*1/.test(stages) && /Confirmed\s*1/.test(stages), stages.replace(/\n/g, ' '));
    await p.getByRole('tab', { name: /^Visa/ }).click(); await settle(p, 800);
    check('service tab filters to visa', await p.locator('.fa-t tbody tr').count() === 1 && (await p.locator('.fa-t tbody').innerText()).includes('UAE 30-day tourist visa'));
    await p.getByRole('tab', { name: /^All services/ }).click(); await settle(p, 600);
    await p.getByPlaceholder('Search reference, destination, contact or account').fill('Madurai'); await settle(p, 1000);
    check('search finds the bus group', await p.locator('.fa-t tbody tr').count() === 1);
    await p.screenshot({ path: path.join(OUT, 'group-desk.png') });
    await p.locator('.fa-t tbody tr').first().click(); await settle(p, 1000);
    await p.locator('.fixed.inset-0').first().waitFor({ timeout: 8000 }).catch(() => {});
    check('a row opens the request page', /\/group-bookings\?open=\d+/.test(p.url()) && await p.locator('.fixed.inset-0').count() > 0, p.url());
    await p.goto(FE + '/group-desk'); await settle(p, 800);
    await p.getByTestId('fa-group-new').click(); await settle(p, 800);
    check('New group request opens the request form', /\/group-bookings$/.test(p.url()), p.url());
  }

  // ------------------------------------------------------- 4. global search
  {
    await p.goto(FE + '/dashboard'); await settle(p, 800);
    const one = (await api('/reports/bookings?per_page=1&range=last_365', tok)).data[0];
    await p.keyboard.press('Control+k'); await p.waitForTimeout(300);
    check('Ctrl+K opens global search', await p.getByTestId('fa-gs').isVisible());
    await p.keyboard.type(one.booking_code); await settle(p, 1200);
    check('global search finds the booking', (await p.getByTestId('fa-gs').innerText()).includes(one.booking_code));
    await p.screenshot({ path: path.join(OUT, 'global-search.png') });
    await p.keyboard.press('Enter'); await settle(p, 1200);
    await p.getByTestId('fa-bk-drawer').waitFor({ timeout: 10000 }).catch(() => {});
    check('Enter opens it in the bookings desk', /bookings-desk/.test(p.url()) && await p.getByTestId('fa-bk-drawer').isVisible(), p.url());
  }

  // --------------------------------------------------- 5. template preview
  {
    await p.goto(FE + '/platform-settings'); await settle(p, 1500);
    const picker = p.getByTestId('fmt-studio-picker');
    await picker.scrollIntoViewIfNeeded();
    check('template gallery lists templates', await picker.locator('.fmt-tpl-card').count() >= 50, await picker.locator('.fmt-tpl-card').count());
    const frame = p.frameLocator('[data-testid=fmt-studio-picker] iframe');
    await frame.locator('.st-item').first().waitFor({ timeout: 15000 }).catch(() => {});
    const iframeBefore = await picker.locator('iframe').elementHandle();
    await picker.getByTestId('fmt-tpl-preview-2').click(); await p.waitForTimeout(1000);
    const box = await p.locator('.fmt-studio-frame.full').boundingBox().catch(() => null);
    check('Preview opens full screen over the whole window', box && box.width >= 1400 && box.height >= 960, JSON.stringify(box));
    check('studio shows that template, full-screen layout, same iframe', (await frame.locator('.st-meta h2').textContent()).includes('Sunrise Coral') && await frame.locator('html.st-focus').count() === 1 && await iframeBefore.evaluate((el) => el.isConnected));
    await p.screenshot({ path: path.join(OUT, 'template-fullscreen.png') });
    await frame.locator('#st-next').click(); await p.waitForTimeout(600);
    check('Next template moves on', (await frame.locator('.st-meta h2').textContent()).includes('Emerald Business'));
    await p.keyboard.press('Escape'); await p.waitForTimeout(500);
    check('Esc closes full screen', await p.locator('.fmt-studio-frame.full').count() === 0);
    await picker.locator('.fmt-tpl-card', { hasText: 'Emerald Business' }).getByRole('button', { name: 'Choose' }).click(); await p.waitForTimeout(400);
    check('Choose marks it selected and not yet saved', (await picker.locator('.fmt-tpl-card.on').innerText()).includes('Emerald Business') && /Chosen, not saved yet/.test(await picker.locator('.fmt-studio-bar').innerText()));
  }
  await ctx.close();

  // ------------------------------------------------------------ 6. phone
  {
    const pc = await context(browser, { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
    const pp = await pc.newPage(); pp.on('pageerror', (e) => errors.push('phone: ' + e.message));
    await login(pp);
    for (const route of ['/analytics', '/bookings-desk', '/group-desk', '/platform-settings']) {
      await pp.goto(FE + route); await settle(pp, 1200);
      const over = await pp.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      check(`phone ${route}: no sideways scroll`, over <= 1, `${over}px wider`);
      await pp.screenshot({ path: path.join(OUT, `phone${route.replace('/', '-')}.png`) });
    }
    await pp.getByTestId('fa-gs-open').click(); await pp.waitForTimeout(300);
    check('phone: search button opens global search', await pp.getByTestId('fa-gs').isVisible());
    await pc.close();
  }

  check('no page errors', errors.length === 0, errors.join(' | '));
  await browser.close();
  fs.writeFileSync(path.join(OUT, 'results.json'), JSON.stringify(results, null, 2));
  const failed = results.filter((r) => !r.ok);
  console.log(`analytics hub: ${results.length - failed.length}/${results.length} passed`);
  process.exit(failed.length ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
