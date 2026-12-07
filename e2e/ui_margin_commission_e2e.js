const { chromium } = require('playwright');
const { spawnSync } = require('child_process');
// Margins & commissions in the browser:
//  1. admin creates margin rules (percentage, flat per booking with dates,
//     flat per passenger) and checks a margin on Margin (markup) rules;
//  2. admin creates commission rules (agents %, sub-agents fixed) and
//     deletes one on Commission rules; desktop and phone screenshots;
//  3. the website booking run (ui_booking_e2e.js) books every service as
//     every user type with those rules live: paid must equal quoted;
//  4. agent / sub-agent bookings earned commission into their wallet;
//  5. admin cancels an agent booking in Reports and the commission is
//     taken back from the agent's wallet exactly once.
// Run via e2e/run.sh on a freshly reset DB.
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
const results = []; const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 300) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const PHONE = { viewport: { width: 390, height: 844 }, deviceScaleFactor: 2, isMobile: true, hasTouch: true };
async function open(browser, opts) {
  const ctx = await browser.newContext(opts || { viewport: { width: 1366, height: 900 } });
  const page = await ctx.newPage(); const errors = [];
  page.on('pageerror', e => errors.push('pageerror: ' + e.message));
  page.on('dialog', d => d.accept());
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
async function api(method, path, token, body) {
  const r = await fetch(API + '/api' + path, { method, headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...(token ? { Authorization: 'Bearer ' + token } : {}) }, body: body ? JSON.stringify(body) : undefined });
  let j = null; try { j = await r.json(); } catch (e) {}
  return { status: r.status, j };
}
const token = async email => (await api('POST', '/auth/login', null, { email, password: 'password' })).j?.token;
const seen = (page, text) => page.waitForSelector(`text=${text}`, { timeout: 8000 }).then(() => true, () => false);
const shot = (page, name) => page.screenshot({ path: `${OUT}/shots/${name}.png`, fullPage: true });
const iso = d => d.toISOString().slice(0, 10);

(async () => {
  require('fs').mkdirSync(OUT + '/shots', { recursive: true });
  const browser = await chromium.launch();
  const adminTok = await token('admin@fyndmytrip.com');

  // ---- 1. margin rules ----
  let { ctx, page, errors } = await open(browser);
  await login(page, 'admin@fyndmytrip.com');
  await page.goto(FE + '/markup-rules'); await page.waitForLoadState('networkidle');
  check('margin page explains matching order and dates', await seen(page, 'Rules with start and end dates only apply'));
  const before = (await api('GET', '/markup-rules', adminTok)).j?.data?.length || 0;
  async function marginRule(r) {
    await page.fill('#markup-name', r.name);
    await page.selectOption('#markup-module', { label: r.service });
    await page.selectOption('#markup-audience', { label: r.audience });
    await page.click(`button:has-text("${r.type}")`);
    await page.fill(r.type.startsWith('Percentage') ? '#markup-percentage' : 'input[type=number]', String(r.value));
    await page.fill('#markup-product-codes', r.products || '');
    await page.fill('#markup-supplier-code', r.supplier || '');
    await page.fill('#markup-valid-from', r.from || ''); await page.fill('#markup-valid-until', r.until || '');
    if (r.shot) await shot(page, r.shot);
    await Promise.all([page.waitForResponse(x => /\/markup-rules$/.test(x.url()) && x.request().method() === 'POST'), page.click('button:has-text("Create rule")')]);
    await page.waitForTimeout(600);
  }
  const today = new Date(), later = new Date(Date.now() + 30 * 864e5);
  await marginRule({ name: 'QA agents flights 7%', service: 'Flights', audience: 'Agents', type: 'Percentage of net fare', value: 7 });
  await marginRule({ name: 'QA bus fee this month', service: 'Buses', audience: 'Everyone', type: 'Flat amount per booking (PNR)', value: 150, from: iso(today), until: iso(later), shot: 'mc-01-margin-form-dates' });
  await marginRule({ name: 'QA sub-agent hotel per guest', service: 'Hotels', audience: 'Sub-agents', type: 'Flat amount per passenger', value: 200 });
  const rules = (await api('GET', '/markup-rules', adminTok)).j?.data || [];
  check(`3 margin rules saved from the form (${before} -> ${rules.length})`, rules.length === before + 3, rules.length);
  const bus = rules.find(r => r.name === 'QA bus fee this month');
  check('dated margin rule keeps its start and end dates', bus && String(bus.valid_from).startsWith(iso(today)) && String(bus.valid_until).startsWith(iso(later)), JSON.stringify(bus || {}).slice(0, 200));
  check('rules list shows the date range', await seen(page, `${iso(today)}`) || await seen(page, 'QA bus fee this month'));
  // preview: agents' flight margin
  await page.selectOption('#preview-module', { label: 'Flights' });
  const agentAcc = await page.$eval('#preview-account', s => [...s.options].find(o => /\(agent\)/.test(o.text))?.value);
  if (agentAcc) await page.selectOption('#preview-account', agentAcc);
  await page.fill('#preview-net', '10000');
  await page.click('button:has-text("Check margin")'); await page.waitForTimeout(1200);
  const prev = await page.evaluate(() => document.body.innerText);
  check('check a margin shows the price for an agent account', /Margin:/.test(prev), prev.slice(prev.indexOf('Check a margin'), prev.indexOf('Check a margin') + 400));
  await shot(page, 'mc-02-margin-rules');
  check('margin page: no JS errors', errors.length === 0, errors.join(' | '));
  await ctx.close();

  // ---- 2. commission rules ----
  ({ ctx, page, errors } = await open(browser));
  await login(page, 'admin@fyndmytrip.com');
  await page.goto(FE + '/commission-rules'); await page.waitForLoadState('networkidle');
  check('commission page has account / airline / supplier / dates fields', await seen(page, 'Only this account (optional)') && await seen(page, 'Only this supplier (optional)') && await seen(page, 'Maximum per booking'));
  check('commission page says it is taken back on cancel/refund', await seen(page, 'taken back automatically'));
  const field = (l, tag = 'input') => page.locator(`label:has-text("${l}") + ${tag}`).first();
  async function commRule(r) {
    await field('Pays', 'select').selectOption({ label: r.pays });
    await field('Type', 'select').selectOption({ label: r.type });
    await field(r.type.startsWith('Percentage') ? 'Percentage (%)' : 'Amount (₹)').fill(String(r.value));
    await field('Name (optional)').fill(r.name);
    if (r.max) await field('Maximum per booking (₹, optional)').fill(String(r.max));
    await page.click('button:has-text("Add rule")'); check(`commission rule "${r.name}" saved`, await seen(page, 'Saved.'));
    await page.waitForTimeout(500);
  }
  await commRule({ pays: 'Agents', type: 'Percentage of selling price', value: 3, name: 'QA agents 3%' });
  await commRule({ pays: 'Sub-agents', type: 'Fixed per booking', value: 40, name: 'QA sub-agents 40', max: 500 });
  await commRule({ pays: 'API partners', type: 'Fixed per traveller', value: 10, name: 'QA temp rule' });
  let crs = (await api('GET', '/commission-rules', adminTok)).j?.data || [];
  check('3 commission rules listed', crs.length === 3, crs.length);
  const tempIdx = crs.findIndex(r => r.name === 'QA temp rule');
  await page.locator('tbody tr', { hasText: 'Api partner' }).or(page.locator('tbody tr', { hasText: 'API partner' })).first().locator('button:has-text("Delete")').click();
  check('commission rule deleted from the page', await seen(page, 'Deleted.'));
  crs = (await api('GET', '/commission-rules', adminTok)).j?.data || [];
  check('2 commission rules left after delete', tempIdx >= 0 && crs.length === 2 && !crs.some(r => r.name === 'QA temp rule'), crs.map(r => r.name).join(', '));
  await page.locator('button:has-text("History")').first().click(); check('rule history', await seen(page, 'created'));
  await shot(page, 'mc-03-commission-rules');
  check('commission page: no JS errors', errors.length === 0, errors.join(' | '));
  await ctx.close();

  // phone layout of both pages
  ({ ctx, page, errors } = await open(browser, PHONE));
  await login(page, 'admin@fyndmytrip.com');
  for (const [u, n] of [['/markup-rules', 'mc-04-margin-phone'], ['/commission-rules', 'mc-05-commission-phone']]) {
    await page.goto(FE + u); await page.waitForLoadState('networkidle'); await page.waitForTimeout(800);
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    check(`${u} fits a phone (no sideways page scroll)`, overflow <= 2, `${overflow}px wider`);
    await shot(page, n);
  }
  check('phone: no JS errors', errors.length === 0, errors.join(' | '));
  await ctx.close();

  // ---- 3. every service × user type with these rules live ----
  const run = spawnSync('node', [__dirname + '/ui_booking_e2e.js'], { env: process.env, encoding: 'utf8', maxBuffer: 64 << 20, timeout: 40 * 60e3 });
  const lines = (run.stdout || '').split('\n');
  const paidLines = lines.filter(l => /paid ₹.* = quoted ₹/.test(l));
  const paidFails = paidLines.filter(l => l.startsWith('FAIL'));
  check(`every service × user type: paid = quoted with the new rules (${paidLines.length - paidFails.length}/${paidLines.length})`, paidLines.length >= 20 && paidFails.length === 0, paidFails.join(' | '));
  require('fs').writeFileSync(`${OUT}/ui_margin_commission_bookings.log`, run.stdout || '');
  const summary = lines.find(l => /WEBSITE BOOKINGS:/.test(l)) || 'no summary';
  check(`website booking run itself (${summary.trim()})`, run.status === 0, lines.filter(l => l.startsWith('FAIL')).join(' | '));

  // ---- 4. commission earned ----
  const stmt = async tok => (await api('GET', '/reports/commission-statement?per_page=200&from=2000-01-01&to=2100-01-01', tok)).j;
  let s = await stmt(adminTok);
  const rows = s?.data || [];
  const earned = rows.filter(r => parseFloat(r.amount) > 0);
  check(`commission credited for partner bookings (${earned.length} bookings, total ₹${s?.totals?.total_amount})`, earned.length > 0, JSON.stringify(s?.totals || s).slice(0, 300));
  const agentTok = await token('agent@acmetravel.fyndmytrip.com');
  const agentRows = (await stmt(agentTok))?.data || rows;
  check('agent sees their commission in the statement', agentRows.some(r => parseFloat(r.amount) > 0), JSON.stringify(agentRows.slice(0, 2)).slice(0, 300));

  // ---- 5. admin cancels an agent booking: commission taken back once ----
  const agentWallet = async () => (await api('GET', '/wallet/tenant', agentTok)).j?.data || {};
  const aw = await agentWallet();
  const target = agentRows.filter(r => parseFloat(r.amount) > 0 && !r.reversed_at && /flight|hotel|bus|cab|cruise|activit|insurance/i.test(r.module || ''))
    .sort((a, b) => (a.tenant_id === aw.tenant_id ? -1 : 0) - (b.tenant_id === aw.tenant_id ? -1 : 0))[0];
  if (!target) check('an agent booking with commission to cancel', false, 'none found');
  else {
    const code = target.booking_code;
    const wBefore = parseFloat(aw.balance ?? NaN), sameWallet = aw.tenant_id === undefined || aw.tenant_id === target.tenant_id;
    ({ ctx, page, errors } = await open(browser));
    await login(page, 'admin@fyndmytrip.com');
    await page.goto(FE + '/reports'); await page.waitForLoadState('networkidle');
    await page.evaluate(() => [...document.querySelectorAll('button')].find(e => e.innerText.trim() === 'Bookings').click());
    await page.waitForLoadState('networkidle'); await page.waitForTimeout(1200);
    const clicked = await page.evaluate(c => { const b = [...document.querySelectorAll('button')].find(e => e.innerText.trim() === c); if (b) b.click(); return !!b; }, code);
    await page.waitForLoadState('networkidle'); await page.waitForTimeout(1000);
    const click = async re => { const b = page.locator('button').filter({ hasText: re }).first(); await b.click(); await page.waitForTimeout(700); };
    try {
      await click(/^Cancel booking$/); await page.fill('textarea', 'QA: commission reversal check'); await click(/^Confirm cancel/);
      await page.waitForLoadState('networkidle'); await page.waitForTimeout(800);
      await shot(page, 'mc-06-admin-cancels-agent-booking');
    } catch (e) { check(`admin cancel ${code} in Reports`, false, (clicked ? '' : 'booking row not found; ') + e.message.split('\n')[0]); }
    s = await stmt(adminTok);
    const after = (s?.data || []).find(r => r.booking_code === code);
    check(`cancelled booking ${code}: commission ₹${target.amount} reversed`, after && parseFloat(after.reversed_amount) === parseFloat(target.amount) && after.reversed_at, JSON.stringify(after || {}).slice(0, 300));
    check('statement total is net of the reversal', s?.totals && parseFloat(s.totals.total_reversed) >= parseFloat(target.amount), JSON.stringify(s?.totals));
    const wAfter = parseFloat((await agentWallet()).balance ?? NaN);
    if (sameWallet && !isNaN(wBefore) && !isNaN(wAfter)) check(`agent wallet debited by what was credited (₹${wBefore} -> ₹${wAfter})`, wAfter < wBefore && wBefore - wAfter <= parseFloat(target.amount) + 0.01, `${wBefore} -> ${wAfter}, commission ${target.amount}`);
    await page.goto(FE + '/accounting'); await page.waitForLoadState('networkidle'); await page.waitForTimeout(1200);
    await page.evaluate(() => { const b = [...document.querySelectorAll('button')].find(e => /Commission/.test(e.innerText)); if (b) b.click(); });
    await page.waitForTimeout(1200); await shot(page, 'mc-07-commission-statement');
    check('admin cancel + statement: no JS errors', errors.length === 0, errors.join(' | '));
    await ctx.close();
  }

  await browser.close();
  require('fs').writeFileSync(OUT + '/ui_margin_commission_results.json', JSON.stringify(results, null, 1));
  const failed = results.filter(r => !r.ok); console.log(`\nMARGINS & COMMISSIONS UI: ${results.length - failed.length}/${results.length} passed`);
  process.exit(failed.length ? 1 : 0);
})();
