// UI/UX audit screenshots: every public page plus one full guest flight
// booking (search → results → traveller details → seats → review → payment
// → confirmation), on desktop and phone. Usage:
//   OUT=dir FE_URL=.. API_URL=.. SF_URL=.. node e2e/ux/screens.js
const { chromium, devices } = require('playwright');
const fs = require('fs');
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const SF = process.env.SF_URL || 'http://127.0.0.1:8030';
const OUT = process.env.OUT || 'ux-shots'; fs.mkdirSync(OUT, { recursive: true });
const ONLY = process.env.ONLY ? new RegExp(process.env.ONLY) : null;

async function ctxFor(browser, kind) {
  const opts = kind === 'mobile' ? { ...devices['iPhone 13'] } : { viewport: { width: 1440, height: 900 } };
  const ctx = await browser.newContext({ ...opts, locale: 'en-IN', timezoneId: 'Asia/Kolkata' });
  await ctx.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request(); const url = req.url().replace('https://api-demo.fyndmytrip.com', API);
    const headers = { ...req.headers() }; delete headers.host;
    try { const r = await route.fetch({ url, headers }); await route.fulfill({ response: r, headers: { ...r.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
  });
  return ctx;
}
const settle = async p => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(800); };
const shot = async (p, kind, name) => { if (ONLY && !ONLY.test(name)) return; await p.screenshot({ path: `${OUT}/${kind}-${name}.png`, fullPage: true }); };
const click = async (p, re, scope = 'button') => { await p.locator(scope).filter({ hasText: re }).filter({ visible: true }).first().click(); await settle(p); };

(async () => {
  const browser = await chromium.launch();
  for (const kind of (process.env.KINDS || 'desktop,mobile').split(',')) {
    const ctx = await ctxFor(browser, kind); const p = await ctx.newPage();
    for (const [name, path] of [['home', '/'], ['flights', '/flights'], ['hotels', '/hotels'], ['buses', '/buses'], ['holidays', '/holidays'], ['visa', '/visa'],
      ['seo-route', '/flights/maa-to-del-flights'], ['partners', '/partners'], ['login', '/login'], ['register', '/register'], ['agent-signup', '/agent-signup']]) {
      try { await p.goto(FE + path); await settle(p); await shot(p, kind, name); } catch (e) { console.log('skip', name, e.message); }
    }
    // Guest flight booking, every step.
    try {
      await p.goto(FE + '/flights'); await settle(p);
      await click(p, /^Search flights$/); await shot(p, kind, 'f1-results');
      await click(p, /^Book$/); await shot(p, kind, 'f2-travellers');
      await p.fill('#guest_name', 'Guest Traveller').catch(() => {});
      await p.fill('#contact_email', `g${Date.now()}@example.com`); await p.fill('#contact_phone', '9' + String(Date.now()).slice(-9));
      await p.fill('#first-name-0', 'Asha'); await p.fill('#last-name-0', 'Rao');
      await click(p, /Continue to seats/); await shot(p, kind, 'f3-seats');
      await click(p, /Continue to review/); await shot(p, kind, 'f4-review');
      await click(p, /^(Pay|Proceed to payment gateway)/); await shot(p, kind, 'f5-payment');
      if (await p.getByText('Choose a payment method').count()) { await click(p, /UPI/); await click(p, /completed payment/); }
      await p.getByText(/Booking confirmed/).first().waitFor({ timeout: 15000 }).catch(() => {}); await settle(p);
      await shot(p, kind, 'f6-confirmation');
      await p.goto(FE + '/'); await settle(p); await shot(p, kind, 'home-recent');
    } catch (e) { console.log('flight flow stopped:', e.message.split('\n')[0]); await shot(p, kind, 'f-error'); }
    // Signed-in customer and admin pages.
    for (const [who, pages] of [['customer@fyndmytrip.com', [['my-trips', '/my-trips'], ['my-account', '/my-account'], ['dashboard', '/dashboard']]],
      ['admin@fyndmytrip.com', [['admin-dashboard', '/dashboard'], ['admin-settings', '/admin-settings']]]]) {
      const c2 = await ctxFor(browser, kind); const q = await c2.newPage();
      try {
        await q.goto(FE + '/login'); await q.fill('input[type=email]', who); await q.fill('input[type=password]', 'password');
        await Promise.all([q.waitForLoadState('networkidle'), q.click('button[type=submit]')]); await q.waitForTimeout(800);
        for (const [n, path] of pages) { await q.goto(FE + path); await settle(q); await shot(q, kind, (who.startsWith('admin') ? 'admin-' : 'cust-') + n); }
      } catch (e) { console.log('login pages', who, e.message.split('\n')[0]); }
      await c2.close();
    }
    // Storefront (white-label) default template.
    try {
      const c3 = await ctxFor(browser, kind); const s = await c3.newPage();
      await s.goto(SF + '/?template=1'); await settle(s); await shot(s, kind, 'sf-home');
      await s.locator('form[data-search] button[type=submit]').first().click(); await s.waitForSelector('[data-testid=sf-date-strip]', { timeout: 15000 }).catch(() => {}); await settle(s); await shot(s, kind, 'sf-results');
      await s.goto(SF + '/?template=1#/'); await settle(s); await shot(s, kind, 'sf-home-recent');
      await c3.close();
    } catch (e) { console.log('storefront', e.message.split('\n')[0]); }
    await ctx.close();
  }
  await browser.close();
})();
