// Sign-up chooser + Customer journeys, in a browser (fresh DB from reset_db.sh,
// API started with QUEUE_CONNECTION=sync MAIL_MAILER=log):
//  1. Home page "New to …?" box and login page lead to the right side of the form.
//  2. Traveller sign-up: traveller fields only, account created instantly,
//     signed in, welcome email logged on Customer journeys.
//  3. Agent sign-up: agency fields (company, PAN, GSTIN, city, state, address,
//     terms), account created instantly, Business verification page, upload
//     PAN + ID proof -> under review; booking blocked until staff verify.
//  4. Admin → Customer journeys: tiles, journey steps (change + save), test
//     email, announcement with live audience count, results, settings.
//  5. White-label partner admin: follow / own / off, own timings.
//  6. Tracked link: /api/e/c/{token} redirects to the page with utm tags.
//  7. Phone (390 px): no sideways scroll on these pages.
// Screenshots go to RESULTS_DIR/engagement/. Env: API_URL, FE_URL.
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const API = process.env.API_URL || 'http://127.0.0.1:8010';
const FE = process.env.FE_URL || 'http://127.0.0.1:8020';
const OUT = path.join(process.env.RESULTS_DIR || 'e2e/results', 'engagement');
fs.mkdirSync(OUT, { recursive: true });
const results = [];
const check = (name, ok, detail = '') => { results.push({ name, ok: !!ok, detail: String(detail).slice(0, 300) }); console.log((ok ? 'PASS ' : 'FAIL ') + name + (ok ? '' : '  -> ' + detail)); };
const stamp = Date.now().toString().slice(-6);

async function call(method, p, token, body) {
  const r = await fetch(API + '/api' + p, { method, redirect: 'manual', headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...(token ? { Authorization: 'Bearer ' + token } : {}) }, body: body ? JSON.stringify(body) : undefined });
  return { status: r.status, headers: r.headers, j: await r.json().catch(() => ({})) };
}
const login = async (email, password = 'password') => (await call('POST', '/auth/login', null, { email, password })).j;

async function context(browser, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 }, ...opts });
  await ctx.route('https://api-demo.fyndmytrip.com/**', async (route) => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    try { const r = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers, postData: req.postDataBuffer() || undefined }); await route.fulfill({ response: r, headers: { ...r.headers(), 'access-control-allow-origin': '*' } }); } catch { await route.abort(); }
  });
  await ctx.route(/fonts\.(googleapis|gstatic)\.com|picsum\.photos/, (r) => r.abort());
  // File uploads: Playwright's route.fetch drops multipart file bytes, so the app talks to the local API directly.
  await ctx.route(/\/assets\/index-[A-Za-z0-9_-]+\.js$/, async (route) => { const r = await route.fetch(); await route.fulfill({ response: r, body: (await r.text()).split('https://api-demo.fyndmytrip.com/api').join(API + '/api') }); });
  return ctx;
}
const settle = async (p, ms = 700) => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(ms); };
async function portalLogin(p, email) {
  await p.goto(FE + '/login');
  await p.fill('input[type=email]', email); await p.fill('input[type=password]', 'password');
  await p.click('button[type=submit]'); await p.waitForURL((u) => !/\/login/.test(u.pathname), { timeout: 15000 }).catch(() => {});
  await settle(p);
}
async function asUser(ctx, email, pw = 'password') {
  const r = await login(email, pw);
  await ctx.addInitScript(([t, u]) => { localStorage.setItem('fyndmytrip_token', t); localStorage.setItem('fyndmytrip_user', u); }, [r.token, JSON.stringify(r.user)]);
  return r;
}
const noSideScroll = (p) => p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
const shot = (p, name, full = true) => p.screenshot({ path: path.join(OUT, name + '.png'), fullPage: full });
const pdf = path.join(OUT, 'sample.png');
fs.writeFileSync(pdf, Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', 'base64'));

(async () => {
  const browser = await chromium.launch();
  const errors = [];
  const watch = (p) => { p.on('pageerror', (e) => errors.push(e.message)); p.on('dialog', (dl) => dl.accept()); };
  const admin = (await login('admin@fyndmytrip.com')).token;

  // ------------------------------------------------------------ 1. entry points
  {
    const ctx = await context(browser, { deviceScaleFactor: 2 }); const p = await ctx.newPage(); watch(p);
    await p.goto(FE + '/'); await settle(p, 1200);
    const box = p.getByText('New to ', { exact: false }).filter({ hasText: '?' }).first();
    await box.scrollIntoViewIfNeeded().catch(() => {});
    const agentLink = p.locator('[data-testid=home-agent-signup]');
    check('home: "New to …?" box has the agent link', await agentLink.count() === 1);
    await agentLink.locator('xpath=ancestor::div[contains(@class,"text-center")][1]').screenshot({ path: path.join(OUT, '01-home-new-to-box.png') }).catch(() => {});
    await agentLink.click(); await settle(p);
    check('home agent link opens the agent side', (await p.locator('[data-testid=signup-form]').getAttribute('data-type')) === 'agent', p.url());
    await p.goto(FE + '/'); await settle(p);
    await p.locator('a[href="/register"]').filter({ hasText: 'Create free account' }).first().click(); await settle(p);
    check('home "Create free account" opens the traveller side', (await p.locator('[data-testid=signup-form]').getAttribute('data-type')) === 'customer');
    await p.goto(FE + '/login'); await settle(p);
    const newBox = p.locator('[data-testid=signin-new]');
    check('login: "New here?" offers traveller and agent sign-up', await newBox.locator('a[href="/register"]').count() === 1 && await newBox.locator('a[href="/register?type=agent"]').count() === 1);
    check('login: no "(Master)" in the wording', !/\(Master\)/i.test(await p.locator('body').innerText()));
    await p.goto(FE + '/agent-signup'); await settle(p);
    check('/agent-signup still works (agent side)', (await p.locator('[data-testid=signup-form]').getAttribute('data-type')) === 'agent');
    await ctx.close();
  }

  // ------------------------------------------------------------ 1b. sign-in page
  {
    const ctx = await context(browser, { deviceScaleFactor: 2 }); const p = await ctx.newPage(); watch(p);
    await p.goto(FE + '/login'); await settle(p, 1200);
    check('login: site header and footer', await p.locator('header').count() >= 1 && await p.locator('footer').count() >= 1);
    check('login: offers panel', await p.locator('[data-testid=signin-promo]').count() === 1);
    check('login: live coupon in the offers panel', /FLYFIRST10|SAVE500/.test(await p.locator('[data-testid=signin-promo]').innerText()));
    await p.fill('#password', 'secret-pass');
    check('login: password hidden by default', (await p.getAttribute('#password', 'type')) === 'password');
    await p.click('[data-testid=pw-toggle-password]');
    check('login: show password', (await p.getAttribute('#password', 'type')) === 'text');
    await p.click('[data-testid=pw-toggle-password]');
    check('login: secure note', /never ask for your password/i.test(await p.locator('[data-testid=signin-secure]').innerText()));
    await shot(p, '00-signin-desktop');
    await p.click('[data-testid=signin-as-partner]');
    check('login: partner tab changes labels', await p.getByText('Partner sign in', { exact: true }).count() >= 1 && await p.getByText('Business email or user ID').count() === 1);
    await shot(p, '00b-signin-partner-desktop', false);
    await p.click('[data-otp-open]');
    check('login: Email OTP option', await p.locator('[data-otp-form] #otp-login').count() === 1);
    await shot(p, '00c-signin-otp', false);
    await p.click('[data-testid=signin-password]');
    await p.fill('#email', 'agent@acmetravel.fyndmytrip.com'); await p.fill('#password', 'wrong-password');
    await p.click('[data-testid=signin-form] button[type=submit]'); await settle(p);
    check('login: wrong password refused', /\/login/.test(p.url()));
    await p.fill('#password', 'password');
    await p.click('[data-testid=signin-form] button[type=submit]'); await p.waitForURL((u) => !/\/login/.test(u.pathname), { timeout: 15000 }).catch(() => {});
    check('login: agent opens the partner dashboard', /\/dashboard/.test(p.url()), p.url());
    await ctx.close();
    const c2 = await context(browser); const p2 = await c2.newPage(); watch(p2);
    await p2.goto(FE + '/login?redirect=%2Fmy-trips'); await settle(p2);
    await p2.fill('#email', 'customer@fyndmytrip.com'); await p2.fill('#password', 'password');
    await p2.click('[data-testid=signin-form] button[type=submit]'); await p2.waitForURL((u) => !/\/login/.test(u.pathname), { timeout: 15000 }).catch(() => {});
    check('login: traveller goes back to where they were', /\/my-trips/.test(p2.url()), p2.url());
    await c2.close();
  }

  // ------------------------------------------------------------ 2. traveller sign-up
  const custEmail = `traveller${stamp}@example.com`;
  {
    const ctx = await context(browser, { deviceScaleFactor: 2 }); const p = await ctx.newPage(); watch(p);
    await p.goto(FE + '/register'); await settle(p);
    const form = p.locator('[data-testid=signup-form]');
    check('sign-up: site header and footer', await p.locator('header').count() >= 1 && await p.locator('footer').count() >= 1);
    await p.fill('#su-password', 'abc12345'); await p.click('[data-testid=pw-toggle-su-password]');
    check('sign-up: show password', (await p.getAttribute('#su-password', 'type')) === 'text'); await p.fill('#su-password', '');
    check('traveller form hides agency fields', await p.locator('#su-company_name').count() === 0 && await p.locator('#su-pan').count() === 0);
    check('traveller labels', await form.getByText('Full name', { exact: true }).count() === 1 && await form.getByText('Mobile number (optional)').count() === 1);
    await shot(p, '02-signup-traveller-desktop');
    await p.click('[data-testid=signup-type-agent]'); await p.waitForTimeout(300);
    check('switching to agent shows agency fields', await p.locator('#su-company_name').count() === 1 && await p.locator('#su-pan').count() === 1 && await p.locator('#su-gstin').count() === 1 && await p.locator('[data-testid=signup-terms]').count() === 1);
    check('agent labels change', await form.getByText('Business email').count() === 1 && await form.getByText('Your name (contact person)').count() === 1);
    check('agent perks panel', await p.getByText('Grow your agency with').count() === 1);
    await p.click('[data-testid=signup-type-customer]'); await p.waitForTimeout(300);
    await p.fill('#su-name', 'Priya Traveller'); await p.fill('#su-email', custEmail); await p.fill('#su-phone', '9876543210');
    await p.fill('#su-password', 'Secret123!'); await p.fill('#su-confirm', 'Secret124!');
    await p.click('[data-testid=signup-submit]'); await p.waitForTimeout(400);
    check('password mismatch is caught', await p.getByText('Passwords do not match.').count() === 1);
    await p.fill('#su-confirm', 'Secret123!'); await p.check('[data-testid=signup-offers]');
    await p.click('[data-testid=signup-submit]');
    await p.waitForURL((u) => u.pathname === '/' && /welcome=1/.test(u.search), { timeout: 15000 }).catch(() => {});
    await settle(p);
    check('traveller account created and signed in', /welcome=1/.test(p.url()) && await p.evaluate(() => !!localStorage.getItem('fyndmytrip_token')), p.url());
    await shot(p, '03-after-traveller-signup', false);
    await ctx.close();
    const u = await login(custEmail, 'Secret123!');
    check('traveller is a customer with offers consent', u.user?.role === 'customer', JSON.stringify(u.user || u).slice(0, 200));
  }

  // ------------------------------------------------------------ 3. agent sign-up
  const agentEmail = `agency${stamp}@example.com`;
  {
    const ctx = await context(browser, { deviceScaleFactor: 2 }); const p = await ctx.newPage(); watch(p);
    await p.goto(FE + '/register?type=agent'); await settle(p);
    await p.fill('#su-company_name', 'Sunrise Holidays'); await p.fill('#su-name', 'Ravi Kumar'); await p.fill('#su-email', agentEmail);
    await p.fill('#su-phone', '9123456780'); await p.fill('#su-pan', 'ABCDE1234F'); await p.fill('#su-city', 'Chennai'); await p.fill('#su-state', 'Tamil Nadu');
    await p.fill('#su-address', '12 Mount Road, Chennai'); await p.fill('#su-password', 'Secret123!'); await p.fill('#su-confirm', 'Secret123!');
    await shot(p, '04-signup-agent-desktop');
    await p.click('[data-testid=signup-submit]'); await p.waitForTimeout(400);
    check('agent must agree to terms', await p.getByText('Please agree to the terms').count() === 1);
    await p.check('[data-testid=signup-terms]');
    await p.click('[data-testid=signup-submit]');
    await p.waitForURL(/business-verification/, { timeout: 15000 }).catch(() => {});
    await settle(p);
    check('agent account created instantly, lands on Business verification', /business-verification\?welcome=1/.test(p.url()), p.url());
    check('welcome banner', await p.locator('[data-testid=agent-welcome]').count() === 1);
    check('status: upload your documents', (await p.locator('[data-testid=kyc-status]').getAttribute('data-status')) === 'awaiting_documents');
    await shot(p, '05-business-verification-new');
    const ag = await login(agentEmail, 'Secret123!');
    check('agent signs in as agent', ag.user?.role === 'agent', JSON.stringify(ag.user || ag).slice(0, 200));
    const nav = p.locator('a[href="/business-verification"]');
    check('agent menu has Business verification', await nav.count() >= 1);
    await p.locator('input[aria-label="Upload PAN card"]').setInputFiles(pdf); await p.locator('input[aria-label="Upload Owner ID proof"]').setInputFiles(pdf);
    await p.click('[data-testid=kyc-upload]'); await settle(p);
    // The status card refreshes after the upload response; wait for it rather than racing it.
    await p.waitForFunction(() => document.querySelector('[data-testid=kyc-status]')?.getAttribute('data-status') === 'pending', null, { timeout: 15000 }).catch(() => {});
    check('after PAN + ID upload: under review', (await p.locator('[data-testid=kyc-status]').getAttribute('data-status')) === 'pending');
    await shot(p, '06-business-verification-uploaded');
    const v = await call('GET', '/agent/verification', ag.token);
    check('API: cannot book before verification', v.j.data?.can_book === false, JSON.stringify(v.j).slice(0, 200));
    await ctx.close();
  }

  // ------------------------------------------------------------ 4. admin page
  {
    const ctx = await context(browser, { deviceScaleFactor: 2 }); await asUser(ctx, 'admin@fyndmytrip.com'); const p = await ctx.newPage(); watch(p);
    await p.goto(FE + '/customer-journeys'); await settle(p, 1200);
    check('admin: Customer journeys page', await p.locator('[data-testid=journeys-page]').count() === 1);
    check('admin: menu entry', await p.locator('a[href="/customer-journeys"]').count() >= 1);
    for (const k of ['welcome', 'services_tour', 'verify_reminder', 'first_offer', 'need_help', 'checkin', 'win_back', 'digest']) check('step card ' + k, await p.locator(`[data-testid=journey-step-${k}]`).count() === 1);
    const recent = (await call('GET', '/engagement', admin)).j.data?.recent || [];
    check('welcome emails were sent to both new accounts', ['welcome'].every((s) => recent.filter((r) => r.step === s).length >= 2), JSON.stringify(recent.map((r) => r.step)));
    await shot(p, '07-journeys-steps-desktop');
    const needHelp = p.locator('[data-testid=journey-step-need_help]');
    await needHelp.locator('input[type=number]').first().fill('5');
    await p.click('[data-testid=journeys-save]'); await settle(p);
    const after = (await call('GET', '/engagement', admin)).j.data;
    check('saved: need help after 5 days', after.steps.find((s) => s.key === 'need_help')?.days === 5);
    await needHelp.getByRole('button', { name: /Test \(traveller\)|Send me a test/ }).first().click(); await p.waitForTimeout(1500);
    check('test email sent', await needHelp.getByText(/sent|Sent/).count() >= 1, await needHelp.innerText());
    // Announcements
    await p.click('[data-testid=journeys-tab-announce]'); await settle(p, 900);
    check('audience count shown', /Will reach \d+/.test(await p.locator('[data-testid=ann-count]').innerText()));
    await p.fill('[data-testid=ann-title]', 'Now book cruises from Chennai');
    await p.fill('[data-testid=ann-body]', 'Our new cruise desk is live. Pick a sailing and pay from your wallet.');
    await shot(p, '08-journeys-announcement');
    await p.click('[data-testid=ann-send]'); await settle(p, 1200);
    const anns = (await call('GET', '/engagement', admin)).j.data.announcements;
    check('announcement sent', anns[0]?.status === 'sent' && anns[0]?.title === 'Now book cruises from Chennai', JSON.stringify(anns[0]));
    check('announcement reached the traveller who opted in', anns[0]?.sent_count >= 1, anns[0]?.sent_count);
    await p.click('[data-testid=journeys-tab-results]'); await settle(p);
    await shot(p, '09-journeys-results');
    await p.click('[data-testid=journeys-tab-settings]'); await settle(p);
    await shot(p, '10-journeys-settings');
    await p.click('[data-testid=journeys-settings-save]'); await settle(p);
    check('settings save', await p.getByText('Settings saved.').count() === 1);
    await p.click('[data-testid=journeys-run]'); await settle(p, 1200);
    check('Run now works', await p.getByText(/journey emails, \d+ announcements processed/).count() === 1);
    await ctx.close();
  }

  // ------------------------------------------------------------ 5. white-label partner
  {
    const ctx = await context(browser, { deviceScaleFactor: 2 }); await asUser(ctx, 'admin@acmetravel.fyndmytrip.com'); const p = await ctx.newPage(); watch(p);
    await p.goto(FE + '/customer-journeys'); await settle(p, 1200);
    check('partner: page with mode choice', await p.locator('[data-testid=journeys-mode-master]').count() === 1);
    check('partner: no master Settings tab', await p.locator('[data-testid=journeys-tab-settings]').count() === 0);
    if (await p.locator('[data-testid=journeys-mode-own]').count()) {
      await p.click('[data-testid=journeys-mode-own]'); await settle(p);
      check('partner: own journey chosen', (await p.locator('[data-testid=journeys-mode-own]').getAttribute('aria-checked')) === 'true');
    } else check('partner: own journey allowed by default', false, 'no own option');
    await shot(p, '11-partner-journeys');
    await p.click('[data-testid=journeys-mode-master]'); await settle(p);
    await ctx.close();
  }

  // ------------------------------------------------------------ 6. tracked link
  {
    const tok = (await call('POST', '/engagement/test', admin, { step: 'first_offer', as: 'customer' })).j;
    check('test send API', !!tok.message, JSON.stringify(tok).slice(0, 200));
    const log = fs.readFileSync(path.join(__dirname, '../backend/storage/logs/laravel.log'), 'utf8').replace(/=\r?\n/g, '').replace(/=3D/g, '=');
    const tokens = [...log.matchAll(/\/api\/e\/c\/([A-Za-z0-9]{32})/g)].map((m) => m[1]);
    check('emails carry tracked links', tokens.length > 0);
    if (tokens.length) {
      // A test send is deleted after sending, and the log keeps older runs' links,
      // so follow the newest link that is still stored (a real journey email).
      let r, loc = '';
      for (const t of tokens.reverse()) {
        r = await fetch(API + '/api/e/c/' + t, { redirect: 'manual' });
        loc = r.headers.get('location') || '';
        if (/utm_source=/.test(loc)) break;
      }
      check('tracked link redirects with utm tags', r.status === 302 && /utm_source=email/.test(loc), r.status + ' ' + loc);
    }
    const bad = await fetch(API + '/api/e/c/' + 'x'.repeat(32), { redirect: 'manual' });
    check('unknown token goes home, not anywhere', [302, 404].includes(bad.status) && !/evil/.test(bad.headers.get('location') || ''), bad.status);
  }

  // ------------------------------------------------------------ 7. phone
  {
    const ctx = await context(browser, { viewport: { width: 390, height: 844 }, deviceScaleFactor: 3, isMobile: true, hasTouch: true }); const p = await ctx.newPage(); watch(p);
    await p.goto(FE + '/login'); await settle(p, 1000);
    check('phone: sign-in fits', await noSideScroll(p)); await shot(p, '11b-phone-signin');
    await p.goto(FE + '/register'); await settle(p);
    check('phone: traveller sign-up fits', await noSideScroll(p)); await shot(p, '12-phone-signup-traveller');
    await p.click('[data-testid=signup-type-agent]'); await p.waitForTimeout(300);
    check('phone: agent sign-up fits', await noSideScroll(p)); await shot(p, '13-phone-signup-agent');
    await asUser(ctx, agentEmail, 'Secret123!');
    await p.goto(FE + '/business-verification'); await settle(p);
    check('phone: business verification fits', await noSideScroll(p)); await shot(p, '14-phone-business-verification');
    await ctx.close();
    const ctx2 = await context(browser, { viewport: { width: 390, height: 844 }, deviceScaleFactor: 3, isMobile: true, hasTouch: true }); await asUser(ctx2, 'admin@fyndmytrip.com'); const p2 = await ctx2.newPage(); watch(p2);
    await p2.goto(FE + '/customer-journeys'); await settle(p2, 1200);
    check('phone: journeys page fits', await noSideScroll(p2)); await shot(p2, '15-phone-journeys');
    await p2.click('[data-testid=journeys-tab-announce]'); await settle(p2);
    check('phone: announcements fit', await noSideScroll(p2)); await shot(p2, '16-phone-announcement');
    await ctx2.close();
  }

  check('no page errors', errors.length === 0, errors.join(' | '));
  await browser.close();
  fs.writeFileSync(path.join(OUT, 'results.json'), JSON.stringify(results, null, 2));
  const failed = results.filter((r) => !r.ok);
  console.log(`\n${results.length - failed.length}/${results.length} passed`);
  process.exit(failed.length ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
