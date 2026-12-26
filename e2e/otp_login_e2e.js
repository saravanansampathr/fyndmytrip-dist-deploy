const { chromium } = require('playwright');
const fs = require('fs');
const { execFileSync } = require('child_process');
// Login with OTP, end to end in a real browser: the portal and the website
// send a 6-digit code (read here from the API's mail log, MAIL_MAILER=log),
// and the code signs in. Covers an account with no password (moved over
// from the old portal), sign-in by mobile number, a wrong code, and the
// website's "Forgot password?" pane. Needs the API, portal and website
// started as in .github/workflows/ui-quality.yml, and a fresh DB.
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', SF = process.env.SF_URL || 'http://127.0.0.1:8030', API = process.env.API_URL || 'http://127.0.0.1:8010';
const BACKEND = process.env.BACKEND_DIR || 'backend';
const LOG = BACKEND + '/storage/logs/laravel.log';
const OUT = (process.env.RESULTS_DIR || 'e2e/results') + '/otp-login';
const results = []; const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 300) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const tinker = (php) => execFileSync('php', ['artisan', 'tinker', '--execute', php], { cwd: BACKEND, env: { ...process.env, DB_CONNECTION: 'sqlite', DB_DATABASE: process.env.E2E_DB } }).toString();
const logSize = () => (fs.existsSync(LOG) ? fs.statSync(LOG).size : 0);
// The newest sign-in code mailed since byte offset `from` (optionally to one address).
async function codeSince(from, to) {
  for (let i = 0; i < 40; i++) {
    if (fs.existsSync(LOG)) {
      const text = fs.readFileSync(LOG).subarray(from).toString();
      const mails = text.split(/local\.DEBUG: Message-ID/).filter((m) => !to || m.includes('To: ' + to));
      const m = mails.map((x) => x.match(/Subject: (\d{6}) is your .*? sign-in code/)).filter(Boolean).pop();
      if (m) return m[1];
    }
    await sleep(250);
  }
  return null;
}

async function open(browser, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 860 }, ...opts });
  const page = await ctx.newPage(); const errors = [];
  page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
  await page.route('**/config.js', (r) => r.fulfill({ contentType: 'application/javascript', body: `window.FMT_CONFIG={apiBase:'${API}/api'}` }));
  await page.route(/fonts\.(googleapis|gstatic)\.com|picsum\.photos/, (r) => r.fulfill({ status: 200, body: '' }));
  await page.route('https://api-demo.fyndmytrip.com/**', async (route) => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers['host'];
    try { const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
  });
  return { ctx, page, errors };
}

(async () => {
  fs.mkdirSync(OUT, { recursive: true });
  // A customer moved over from the old portal without a password, and an agent with a mobile number.
  tinker(`App\\Models\\User::where('email','customer@fyndmytrip.com')->update(['password_hash'=>'']); App\\Models\\User::where('email','agent@fyndmytrip.com')->update(['phone'=>'9876501234']); App\\Models\\User::firstOrCreate(['email'=>'otp-web@fyndmytrip.com'],['tenant_id'=>App\\Domains\\Tenancy\\Models\\Tenant::where('type','master')->value('id'),'name'=>'Website Traveller','password_hash'=>'','role'=>'customer','status'=>'active']); echo "ok";`);
  const browser = await chromium.launch();

  // 1. Portal: customer with no password signs in with an emailed code.
  {
    const { ctx, page, errors } = await open(browser);
    await page.goto(FE + '/login');
    await page.fill('#email', 'customer@fyndmytrip.com'); await page.fill('#password', 'password');
    await page.click('button[type=submit]');
    await page.waitForSelector('text=/do not match our records/i', { timeout: 10000 }).catch(() => null);
    check('portal: old account has no password here', /\/login/.test(page.url()));
    await page.click('[data-otp-open]');
    await page.screenshot({ path: OUT + '/portal-1-otp-form.png' });
    const from = logSize();
    await page.fill('#otp-login', 'customer@fyndmytrip.com');
    await page.click('[data-otp-form] button[type=submit]');
    await page.waitForSelector('#otp-code', { timeout: 10000 });
    check('portal: resend waits', await page.isDisabled('text=/Send a new code in \\d+s/'));
    await sleep(2200);
    const left = await page.textContent('text=/Send a new code in \\d+s/');
    check('portal: resend countdown ticks', Number((left.match(/(\d+)s/) || [])[1]) <= 58, left);
    const code = await codeSince(from, 'customer@fyndmytrip.com');
    check('portal: code emailed', code, 'no code in mail log');
    // A wrong code first.
    await page.fill('#otp-code', code === '000000' ? '111111' : '000000');
    await page.click('[data-otp-form] button[type=submit]');
    await page.waitForSelector('text=/not valid or has expired/i', { timeout: 10000 }).catch(() => null);
    check('portal: wrong code refused', await page.isVisible('text=/not valid or has expired/i'));
    await page.fill('#otp-code', code || '');
    await page.screenshot({ path: OUT + '/portal-2-code.png' });
    await page.click('[data-otp-form] button[type=submit]');
    await page.waitForURL((u) => !/\/login/.test(u.pathname), { timeout: 15000 }).catch(() => null);
    const token = await page.evaluate(() => JSON.stringify(localStorage));
    check('portal: signed in with the code', !/\/login/.test(page.url()) && /token/i.test(token), page.url());
    await page.screenshot({ path: OUT + '/portal-3-signed-in.png' });
    check('portal: no page errors', !errors.length, errors.join(' | '));
    await ctx.close();
  }

  // 2. Portal: agent signs in by mobile number (no SMS provider: the code also goes to the email).
  {
    const { ctx, page, errors } = await open(browser);
    await page.goto(FE + '/login?redirect=%2F');
    await page.click('[data-otp-open]');
    const from = logSize();
    await page.fill('#otp-login', '+91 98765 01234');
    await page.click('[data-otp-form] button[type=submit]');
    await page.waitForSelector('#otp-code', { timeout: 10000 });
    const code = await codeSince(from, 'agent@fyndmytrip.com');
    check('portal: code for the mobile number reached the email', code);
    await page.fill('#otp-code', code || '');
    await page.click('[data-otp-form] button[type=submit]');
    await page.waitForURL((u) => !/\/login/.test(u.pathname), { timeout: 15000 }).catch(() => null);
    check('portal: agent signed in by mobile', !/\/login/.test(page.url()), page.url());
    await page.screenshot({ path: OUT + '/portal-4-agent.png' });
    check('portal (agent): no page errors', !errors.length, errors.join(' | '));
    await ctx.close();
  }

  // 3. Website: OTP pane, then sign in; and the Forgot password pane.
  {
    const { ctx, page, errors } = await open(browser, { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true });
    await page.goto(SF + '/#/login');
    await page.waitForSelector('[data-pane=password]');
    check('website: OTP and reset panes hidden at first', !(await page.isVisible('[data-pane=otp]')) && !(await page.isVisible('[data-pane=forgot]')));
    await page.click('[data-go=forgot]');
    check('website: forgot password pane opens', await page.isVisible('[data-pane=forgot]') && !(await page.isVisible('[data-pane=password]')));
    await page.click('[data-pane=forgot] [data-go=password]');
    await page.click('[data-go=otp]');
    await page.screenshot({ path: OUT + '/website-1-otp.png' });
    const from = logSize();
    // Admin and staff logins never sign in by code alone (AuthController), so a traveller.
    await page.fill('[data-pane=otp] [name=login]', 'otp-web@fyndmytrip.com');
    await page.click('[data-otp-btn]');
    await page.waitForSelector('[data-pane=otp] [name=code]:visible', { timeout: 10000 });
    await sleep(2200);
    const left = await page.textContent('[data-resend]');
    check('website: resend countdown ticks', Number((left.match(/(\d+)s/) || [])[1]) <= 58 && await page.isDisabled('[data-resend]'), left);
    const code = await codeSince(from, 'otp-web@fyndmytrip.com');
    check('website: code emailed', code);
    await page.fill('[data-pane=otp] [name=code]', code || '');
    await page.screenshot({ path: OUT + '/website-2-code.png' });
    await page.click('[data-otp-btn]');
    let ok = false;
    for (let i = 0; i < 40 && !ok; i++) { ok = await page.evaluate(() => Object.keys(sessionStorage).some((k) => /token$/.test(k) && JSON.parse(sessionStorage.getItem(k) || 'null'))); if (!ok) await sleep(250); }
    check('website: signed in with the code', ok);
    await page.screenshot({ path: OUT + '/website-3-signed-in.png' });
    check('website: no page errors', !errors.length, errors.join(' | '));
    await ctx.close();
  }

  await browser.close();
  fs.writeFileSync(OUT + '/results.json', JSON.stringify(results, null, 2));
  const failed = results.filter((r) => !r.ok);
  console.log(`\n${results.length - failed.length}/${results.length} checks passed`);
  process.exit(failed.length ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
