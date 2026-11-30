// Analytics & operations hub, in a browser (data from e2e/analytics_hub_seed.php):
//  1. Analytics: KPIs, trend, pipeline, funnel, insights; service tabs and
//     date presets change the numbers and the URL; numbers match the API.
//  2. Bookings desk: search, status chips, page size 25/50/100 with page
//     count, booking drawer.
//  3. Group desk: a new bus group request, quoted and accepted.
//  4. Holiday pricing: seasonal month price changes the 12-month calendar
//     and the price a customer is quoted.
//  5. Automations: add a ready-made rule, preview it, run now.
//  6. Global search (Ctrl+K) finds a booking and opens it.
//  7. Template picker: full-screen preview, next template, choose.
//  8. Phone layout: every page fits a 390 px screen without sideways scroll.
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
  await ctx.route('https://api-demo.fyndmytrip.in/**', async (route) => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    try { const r = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.in', API), headers }); await route.fulfill({ response: r, headers: { ...r.headers(), 'access-control-allow-origin': '*' } }); } catch { await route.abort(); }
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
    await p.getByTestId('fa-group-new').click();
    const form = p.locator('.fa-form').first();
    await form.locator('label:has-text("From") input').fill('Coimbatore');
    await form.locator('label:has-text("To / destination") input').fill('Ooty');
    await form.locator('label:has-text("Travel date") input').fill(new Date(Date.now() + 30 * 864e5).toISOString().slice(0, 10));
    await form.locator('label:has-text("Adults") input').fill('25');
    await p.getByTestId('fa-group-submit').click(); await settle(p, 1000);
    const row = p.locator('.fa-t tbody tr', { hasText: 'Ooty' }).first();
    check('new bus group request is listed', await row.count() === 1);
    await row.click(); await settle(p, 800);
    const dr = p.getByTestId('fa-group-drawer');
    await dr.locator('label:has-text("Price per person") input').fill('1500');
    await dr.locator('label:has-text("Valid until") input').fill(new Date(Date.now() + 7 * 864e5).toISOString().slice(0, 10));
    await dr.getByRole('button', { name: 'Send quote' }).click(); await settle(p, 800);
    check('quote total is per person × travellers', (await dr.innerText()).includes('37,500'), (await dr.innerText()).slice(0, 300));
    await dr.getByRole('button', { name: 'Accept quote' }).click(); await settle(p, 800);
    check('quote accepted', /Accepted/i.test(await dr.innerText()));
    await p.screenshot({ path: path.join(OUT, 'group-desk.png') });
    await p.keyboard.press('Escape');
  }

  // ------------------------------------------------------- 4. holiday pricing
  {
    await p.goto(FE + '/holiday-pricing'); await settle(p, 1200);
    check('holiday pricing renders', await p.getByTestId('fa-holiday-pricing').isVisible());
    const before = await p.getByTestId('fa-price-cal').innerText();
    await p.getByRole('button', { name: '+ Month price' }).click();
    const rate = p.getByTestId('fa-rate').first();
    await rate.getByRole('button', { name: 'Dec', exact: true }).click();
    await rate.getByLabel('Percent').fill('25');
    await p.getByTestId('fa-rates-save').click(); await settle(p, 1200);
    const after = await p.getByTestId('fa-price-cal').innerText();
    check('December price rises in the calendar', before !== after && /Prices saved/.test(await p.locator('.fa-msg').last().innerText()), `${before.slice(0, 40)} / ${after.slice(0, 40)}`);
    const name = (await p.locator('[data-testid=fa-holiday-pricing] .fa-card-h h2').first().innerText()).trim();
    const pkg = ((await api('/holiday-packages?per_page=100', tok)).data || []).find((x) => x.name === name);
    check('edited package found', !!pkg, name);
    if (pkg) {
      const cal = (await api(`/packages/${pkg.slug}/price-calendar`, tok)).data || {};
      const dec = (cal.months || []).find((m) => /-12$/.test(m.month));
      const other = (cal.months || []).find((m) => !/-12$/.test(m.month));
      check('public price calendar: December costs more', dec && other && Number(dec.sell_price) > Number(other.sell_price), JSON.stringify([dec, other]));
    }
    await p.screenshot({ path: path.join(OUT, 'holiday-pricing.png') });
  }

  // ---------------------------------------------------------- 5. automations
  {
    await p.goto(FE + '/automations'); await settle(p, 1000);
    check('automations renders', await p.getByTestId('fa-automations').isVisible());
    const tpl = p.locator('.fa-tpl').filter({ hasText: /high-risk/i });
    if (await tpl.getByRole('button', { name: 'Add' }).count()) { await tpl.getByRole('button', { name: 'Add' }).click(); await settle(p, 900); }
    check('ready-made rule added', await p.getByTestId('fa-rule').count() >= 1 && /Added/.test(await tpl.innerText()));
    await p.getByTestId('fa-rule').first().getByRole('button', { name: 'Preview' }).click(); await settle(p, 900);
    check('rule preview lists what it would act on', await p.getByTestId('fa-auto-preview').isVisible());
    await p.screenshot({ path: path.join(OUT, 'automations-preview.png') });
    await p.getByTestId('fa-auto-run').click(); await settle(p, 1500);
    check('run now completes', !/error/i.test(await p.locator('.fa-msg').last().innerText().catch(() => '')));
    await p.screenshot({ path: path.join(OUT, 'automations.png') });
  }

  // ------------------------------------------------------- 6. global search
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

  // --------------------------------------------------- 7. template preview
  {
    await p.goto(FE + '/platform-settings'); await settle(p, 1500);
    const picker = p.getByTestId('fmt-studio-picker');
    await picker.scrollIntoViewIfNeeded();
    check('template gallery lists templates', await picker.locator('.fmt-tpl-card').count() >= 50, await picker.locator('.fmt-tpl-card').count());
    await picker.getByTestId('fmt-tpl-preview-2').click(); await p.waitForTimeout(800);
    const full = p.getByTestId('fmt-studio-fullscreen');
    check('Preview opens full screen', await full.isVisible() && (await full.locator('.fmt-studio-top').innerText()).includes('Sunrise Coral'));
    const box = await full.boundingBox();
    check('full screen covers the window', box && box.width >= 1400 && box.height >= 960, JSON.stringify(box));
    const fr = p.frameLocator('[data-testid=fmt-studio-fullscreen] iframe');
    check('studio loads inside full screen', await fr.locator('.st-item').first().waitFor({ timeout: 15000 }).then(() => true).catch(() => false));
    await p.screenshot({ path: path.join(OUT, 'template-fullscreen.png') });
    await full.getByRole('button', { name: 'Next template' }).click(); await p.waitForTimeout(600);
    check('Next template moves on', (await full.locator('.fmt-studio-top').innerText()).includes('Emerald Business'));
    await full.getByRole('button', { name: 'Choose this template' }).click(); await p.waitForTimeout(500);
    check('Choose closes full screen and marks it selected', !(await full.isVisible().catch(() => false)) && (await picker.locator('.fmt-tpl-card.on').innerText()).includes('Emerald Business'));
  }
  await ctx.close();

  // ------------------------------------------------------------ 8. phone
  {
    const pc = await context(browser, { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
    const pp = await pc.newPage(); pp.on('pageerror', (e) => errors.push('phone: ' + e.message));
    await login(pp);
    for (const route of ['/analytics', '/bookings-desk', '/group-desk', '/holiday-pricing', '/automations']) {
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
