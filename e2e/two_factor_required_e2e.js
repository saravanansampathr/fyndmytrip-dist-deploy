const { chromium } = require('playwright');
const crypto = require('crypto');
// Compulsory two-factor for admin logins (security:require-two-factor):
//   1. two-factor becomes compulsory for staff (as the server command does)
//   2. staff signs in and lands on Login security, not the back office
//   3. any other back-office page sends them back to Login security
//   4. they set up two-factor, get recovery codes, and the back office opens
//   5. the next sign-in asks for the code
//   6. on the profile page, changing the email asks for the current password;
//      a wrong one is refused and the right one saves the new email
// Screenshots: $RESULTS_DIR/shots/tf-*.png. Run after e2e/reset_db.sh.
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
require('fs').mkdirSync(OUT + '/shots', { recursive: true });
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 400) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };

function totp(secret) {
  const alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; let bits = '';
  for (const c of secret.replace(/=+$/, '').toUpperCase()) bits += alpha.indexOf(c).toString(2).padStart(5, '0');
  const key = Buffer.from(bits.match(/.{8}/g).map(b => parseInt(b, 2)));
  const msg = Buffer.alloc(8); msg.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000)));
  const h = crypto.createHmac('sha1', key).update(msg).digest(); const o = h[19] & 15;
  return String(((h.readUInt32BE(o) & 0x7fffffff) % 1e6)).padStart(6, '0');
}
async function api(token, method, path, body) {
  const r = await fetch(API + '/api' + path, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...(token ? { Authorization: 'Bearer ' + token } : {}) }, body: body ? JSON.stringify(body) : undefined });
  let j = null; try { j = await r.json(); } catch (e) {}
  return { status: r.status, json: j };
}
async function open(browser) {
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 } });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push('pageerror: ' + e.message));
  await page.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers['host'];
    try { const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
  });
  return { ctx, page, errors };
}
async function login(page, email) {
  await page.goto(FE + '/login');
  await page.fill('input[type=email]', email);
  await page.fill('input[type=password]', 'password');
  await Promise.all([page.waitForLoadState('networkidle'), page.click('button[type=submit]')]);
  await page.waitForTimeout(1200);
}
const shot = (page, n) => page.screenshot({ path: `${OUT}/shots/tf-${n}.png`, fullPage: true }).catch(() => {});

(async () => {
  const browser = await chromium.launch();
  const adminTok = (await api(null, 'POST', '/auth/login', { email: 'admin@fyndmytrip.com', password: 'password' })).json?.token;
  const set = await api(adminTok, 'PUT', '/admin/settings/security', { require_2fa_roles: ['staff'] });
  check('two-factor made compulsory for staff', set.status === 200, set.status);

  let { ctx, page, errors } = await open(browser);
  await login(page, 'staff@fyndmytrip.com');
  check('staff lands on Login security after signing in', /\/account-security/.test(page.url()), page.url());
  await page.goto(FE + '/money-approvals'); await page.waitForLoadState('networkidle'); await page.waitForTimeout(1500);
  check('another back-office page sends them back to Login security', /\/account-security/.test(page.url()), page.url());
  await shot(page, '01-setup-required');

  await page.click('text=Set up two-factor login');
  await page.waitForSelector('code.select-all');
  const secret = (await page.locator('code.select-all').textContent()).trim();
  await page.fill('input[inputmode=numeric]', totp(secret));
  await page.click('button:has-text("Turn on")');
  check('two-factor turns on and shows recovery codes', await page.waitForSelector('text=Recovery codes', { timeout: 8000 }).then(() => true, () => false));
  await shot(page, '02-recovery-codes');
  await page.goto(FE + '/money-approvals'); await page.waitForLoadState('networkidle'); await page.waitForTimeout(1200);
  check('after setup the back office opens', /\/money-approvals/.test(page.url()) && /Money approvals/.test(await page.locator('main').innerText()), page.url());
  check('no page errors', errors.length === 0, errors.join(' | '));
  await ctx.close();

  ({ ctx, page, errors } = await open(browser));
  page.on('dialog', d => d.accept(totp(secret)));
  await login(page, 'staff@fyndmytrip.com');
  check('the next sign-in asks for the code and lets them in', !page.url().includes('/login') && !/\/account-security/.test(page.url()), page.url());

  await page.goto(FE + '/profile'); await page.waitForLoadState('networkidle');
  const form = page.locator('form', { hasText: 'Save changes' });
  await form.getByLabel('Email').fill('staff.new@fyndmytrip.com');
  await form.locator('button[type=submit]').click();
  const box = page.locator('[role=dialog] input[type=password]');
  check('changing the email asks for the current password', await box.waitFor({ timeout: 8000 }).then(() => true, () => false));
  await shot(page, '03-profile-password');
  await box.fill('wrong-password'); await page.click('[role=dialog] button[type=submit]');
  check('a wrong password is refused', await page.waitForSelector('[role=dialog] [data-err]:not(.hidden)', { timeout: 8000 }).then(() => true, () => false));
  await box.fill('password'); await page.click('[role=dialog] button[type=submit]');
  const saved = await page.waitForSelector('text=Profile updated.', { timeout: 8000 }).then(() => true, () => false);
  check('the right password saves the new email', saved, 'no "Profile updated." message');
  check('no page errors on the profile page', errors.length === 0, errors.join(' | '));
  await ctx.close();

  await browser.close();
  require('fs').writeFileSync(OUT + '/two-factor-required.json', JSON.stringify(results, null, 2));
  const failed = results.filter(r => !r.ok).length;
  console.log(`\n${results.length - failed}/${results.length} passed`);
  process.exit(failed ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
