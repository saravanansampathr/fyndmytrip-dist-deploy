const { chromium } = require('playwright');
// Two-step money approval in the browser (Admin → Money approvals):
//   1. super admin turns money approval on, ticks an accountant as a checker
//      and gives them a ₹10,000 limit on the same page
//   2. an agent reports a bank transfer; a staff login presses Approve on
//      Offline payments: the portal says it was sent for approval, the
//      deposit stays pending and the wallet does not move
//   3. the accountant (limit ₹10,000) marks the ₹25,000 request as checked:
//      above their limit, so it waits for a super admin
//      (the staff member who asked sees no Mark as checked button)
//   4. the super admin approves it: the wallet goes up once, and the row
//      shows who asked, who checked and who approved
// Screenshots: $RESULTS_DIR/shots/ma-*.png. Run after e2e/reset_db.sh with
// the API and portal started as in e2e/run.sh.
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
require('fs').mkdirSync(OUT + '/shots', { recursive: true });
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 400) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const AGENT = 'agent@acmetravel.fyndmytrip.com', ADMIN = 'admin@fyndmytrip.com', STAFF = 'staff@fyndmytrip.com';

async function api(token, method, path, body) {
  const r = await fetch(API + '/api' + path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...(token ? { Authorization: 'Bearer ' + token } : {}) }, body: body ? JSON.stringify(body) : undefined });
  let j = null; try { j = await r.json(); } catch (e) {}
  return { status: r.status, json: j };
}
const login = async (email, password = 'password') => (await api(null, 'POST', '/auth/login', { email, password })).json?.token;

async function session(browser, email, password = 'password') {
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 } });
  const page = await ctx.newPage();
  const st = { errors: [] };
  page.on('pageerror', e => st.errors.push('pageerror: ' + e.message));
  page.on('dialog', d => d.accept(d.type() === 'prompt' ? 'E2E check' : undefined));
  await page.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers['host'];
    try { const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
  });
  await page.goto(FE + '/login');
  await page.fill('input[type=email]', email);
  await page.fill('input[type=password]', password);
  await Promise.all([page.waitForLoadState('networkidle'), page.click('button[type=submit]')]);
  await page.waitForTimeout(700);
  return { ctx, page, st };
}
async function go(page, path) { await page.goto(FE + path); await page.waitForLoadState('networkidle'); await page.waitForTimeout(900); }
const shot = (page, n) => page.screenshot({ path: `${OUT}/shots/ma-${n}.png`, fullPage: true }).catch(() => {});
const walletBalance = async tok => parseFloat((await api(tok, 'GET', '/wallet')).json?.data?.balance ?? 'NaN');

(async () => {
  const browser = await chromium.launch();
  const adminTok = await login(ADMIN), agentTok = await login(AGENT), staffTok = await login(STAFF);
  check('admin, staff and agent can sign in', !!adminTok && !!agentTok && !!staffTok);

  // ---- 1. an accountant login, ticked as checker; two approvals on ----
  const me = (await api(adminTok, 'GET', '/auth/me')).json;
  const masterId = me?.data?.tenant_id ?? me?.tenant_id ?? me?.user?.tenant_id;
  const made = await api(adminTok, 'POST', `/tenants/${masterId}/users`, { name: 'E2E Accountant', email: 'accounts-e2e@fyndmytrip.com', role: 'staff' });
  check('admin adds an accountant (staff login)', made.status === 201, made.status + ' ' + JSON.stringify(made.json).slice(0, 200));
  const acctPass = made.json?.temporary_password;

  const ad = await session(browser, ADMIN);
  await go(ad.page, '/money-approvals');
  check('Money approvals is in the admin menu', await ad.page.locator('a[href="/money-approvals"]').count() > 0);
  check('page says money approval is off', /Money approval is\s*off/.test(await ad.page.locator('main').innerText()));
  await ad.page.locator('[data-ma-toggle="1"]').click();
  await ad.page.waitForTimeout(1200);
  check('super admin turns money approval on', /Money approval is\s*on/.test(await ad.page.locator('main').innerText()));
  const person = ad.page.locator('[data-ma-person]', { hasText: 'accounts-e2e@fyndmytrip.com' });
  await person.waitFor({ timeout: 8000 }).catch(() => {});
  await person.locator('[data-f="can_check"]').check();
  await person.locator('[data-f="amount_limit"]').fill('10000');
  await person.locator('[data-ma-save]').click(); await ad.page.waitForTimeout(1200);
  const checkers = (await api(adminTok, 'GET', '/money-approvals/checkers')).json?.data || [];
  check('accountant ticked as a checker with a ₹10,000 limit', checkers.some(c => c.email === 'accounts-e2e@fyndmytrip.com' && c.can_check && c.amount_limit === 10000), JSON.stringify(checkers));
  await shot(ad.page, '01-admin-turned-on');

  // ---- 2. agent reports a transfer; staff presses Approve ----
  const b0 = await walletBalance(agentTok);
  const ref = 'UTR' + Date.now();
  const dep = await api(agentTok, 'POST', '/offline-payments', { payment_mode: 'neft', amount: 25000, transaction_date: new Date().toISOString().slice(0, 10), transaction_ref_number: ref });
  check('agent reports a ₹25,000 transfer', dep.status === 201 || dep.status === 200, dep.status);

  const sf = await session(browser, STAFF);
  await go(sf.page, '/offline-payments');
  const row = sf.page.locator('tbody tr', { hasText: ref });
  await row.getByRole('button', { name: /Approve/ }).click();
  await sf.page.waitForTimeout(1200);
  const notice = await sf.page.locator('#fmt-ma-notice').innerText().catch(() => '');
  check('staff sees "sent for approval", not "approved"', /Sent for approval/i.test(notice), notice);
  await shot(sf.page, '02-staff-sent-for-approval');
  await go(sf.page, '/offline-payments');
  check('deposit still pending', /pending/i.test(await sf.page.locator('tbody tr', { hasText: ref }).innerText()));
  check('agent wallet has not moved', (await walletBalance(agentTok)) === b0);
  await go(sf.page, '/money-approvals');
  check('staff sees their request waiting for a check', /Waiting for a check/.test(await sf.page.locator('main').innerText()));
  check('staff cannot check their own request', await sf.page.locator('[data-ma="check"]').count() === 0);

  // ---- 3. accountant checks ----
  const ac = await session(browser, 'accounts-e2e@fyndmytrip.com', acctPass);
  await go(ac.page, '/money-approvals');
  check('accountant sees the request with the amount', /₹25,000/.test(await ac.page.locator('main').innerText()));
  await ac.page.locator('[data-ma="check"]').first().click();
  await ac.page.waitForTimeout(1200);
  check('above the accountant\'s ₹10,000 limit, it waits for a super admin', /Waiting for super admin/.test(await ac.page.locator('main').innerText()));
  check('accountant has no Approve button', await ac.page.locator('[data-ma="approve"]').count() === 0);
  await shot(ac.page, '03-accountant-checked');
  check('agent wallet still has not moved', (await walletBalance(agentTok)) === b0);

  // ---- 4. super admin approves ----
  await go(ad.page, '/money-approvals');
  await ad.page.locator('[data-ma="approve"]').first().click();
  await ad.page.waitForTimeout(1500);
  await ad.page.locator('[data-ma-filter="approved"]').click(); await ad.page.waitForTimeout(1000);
  const done = await ad.page.locator('main').innerText();
  check('super admin approves: row reads Approved and done', /Approved and done/.test(done), done.slice(0, 300));
  check('row shows who asked, checked and approved', /Asked by/.test(done) && /Checked by E2E Accountant/.test(done) && /Approved by/.test(done));
  await shot(ad.page, '04-admin-approved');
  const b1 = await walletBalance(agentTok);
  check(`agent wallet goes up by ₹25,000 once (${b0} → ${b1})`, Math.abs(b1 - (b0 + 25000)) < 0.01, b1);

  // Leave the switch as it was for the next suite.
  await api(adminTok, 'PUT', '/admin/settings/security', { two_step_money_approval: false });

  const errs = [...ad.st.errors, ...sf.st.errors, ...ac.st.errors];
  check('no script errors on the pages', errs.length === 0, errs.join(' | '));
  await browser.close();
  require('fs').writeFileSync(OUT + '/money-approvals.json', JSON.stringify(results, null, 2));
  const failed = results.filter(r => !r.ok).length;
  console.log(`\n${results.length - failed}/${results.length} passed`);
  process.exit(failed ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
