// Browser check for the audit page fixes: ask-before-delete, no marketing kit
// for customers, Indian money format, corporate travel for partners, no 403s
// on the tickets screen. Needs the local API (8010) and portal (8020).
const { chromium } = require('playwright');
const API = process.env.API_URL || 'http://127.0.0.1:8010';
const FE = process.env.FE_URL || 'http://127.0.0.1:8020';
let pass = 0, fail = 0;
const ok = (c, m) => { c ? pass++ : fail++; console.log((c ? 'PASS ' : 'FAIL ') + m); };
async function session(browser, email) {
  const r = await fetch(API + '/api/auth/login', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ email, password: 'password' }) });
  const login = await r.json();
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 860 } });
  await ctx.route(/https:\/\/api(-demo)?\.fyndmytrip\.(com|in)\//, async (route) => {
    const q = route.request(); const h = { ...q.headers() }; delete h.host;
    try { const x = await route.fetch({ url: q.url().replace(/https:\/\/api(-demo)?\.fyndmytrip\.(com|in)/, API), headers: h }); await route.fulfill({ response: x, headers: { ...x.headers(), 'access-control-allow-origin': '*' } }); } catch { await route.abort(); }
  });
  await ctx.route(/fonts\.(googleapis|gstatic)\.com|picsum\.photos/, (r) => r.abort());
  await ctx.addInitScript(([t, u]) => { localStorage.setItem('fyndmytrip_token', t); localStorage.setItem('fyndmytrip_user', u); }, [login.token || login.access_token, JSON.stringify(login.user)]);
  const page = await ctx.newPage();
  const bad = [];
  page.on('response', (x) => { if (x.status() >= 400 && /\/api\//.test(x.url())) bad.push(x.status() + ' ' + x.url().replace(/^https?:\/\/[^/]+/, '')); });
  return { ctx, page, bad };
}
const open = async (p, path) => { await p.goto(FE + path); await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(1200); };

(async () => {
  const browser = await chromium.launch();
  // Admin: delete asks first and is cancellable.
  let s = await session(browser, 'admin@fyndmytrip.com');
  for (const path of ['/cashback-rules', '/cancellation-policies', '/payment-method-routes']) {
    await open(s.page, path);
    const btn = s.page.getByRole('button', { name: /^Delete$/ }).first();
    if (!(await btn.count())) { ok(true, `${path}: no rows to delete (skipped)`); continue; }
    const rowsBefore = await s.page.locator('tbody tr').count();
    let asked = '';
    s.page.once('dialog', (d) => { asked = d.message(); d.dismiss(); });
    await btn.click(); await s.page.waitForTimeout(800);
    ok(/cannot be undone/.test(asked), `${path}: Delete asks first ("${asked}")`);
    ok((await s.page.locator('tbody tr').count()) === rowsBefore, `${path}: Cancel keeps the row`);
  }
  await open(s.page, '/credit-management');
  const body = await s.page.locator('main').innerText();
  ok(!/₹\d{5,}\.\d\d/.test(body), 'credit management: no raw amounts like ₹500000.00');
  ok(/₹\d{1,2}(,\d\d)*,\d{3}\.\d\d/.test(body), 'credit management: Indian grouping (₹5,00,000.00)');
  await s.ctx.close();

  // Customer: no marketing kit button, tickets screen without 403s.
  s = await session(browser, 'customer@fyndmytrip.com');
  await open(s.page, '/dashboard');
  ok((await s.page.locator('a[href="/marketing-kit"]').count()) === 0, 'customer: no "Boost your brand" marketing kit link');
  s.bad.length = 0;
  await open(s.page, '/support-tickets');
  ok(s.bad.length === 0, 'customer: support tickets loads with no API errors ' + s.bad.join(', '));
  await s.ctx.close();

  // Agent: tickets without 403s; marketing kit still there.
  s = await session(browser, 'agent@acmetravel.fyndmytrip.com');
  await open(s.page, '/dashboard');
  ok((await s.page.locator('a[href="/marketing-kit"]').count()) > 0, 'agent: marketing kit link still shown');
  s.bad.length = 0;
  await open(s.page, '/support-tickets');
  ok(s.bad.length === 0, 'agent: support tickets loads with no API errors ' + s.bad.join(', '));
  await s.ctx.close();

  // Partner admin: corporate travel lists its agents' requests.
  s = await session(browser, 'admin@acmetravel.fyndmytrip.com');
  s.bad.length = 0;
  await open(s.page, '/corporate');
  ok(s.bad.filter((b) => /corporate\/trip-requests/.test(b)).length === 0, 'partner: corporate travel loads its trip requests ' + s.bad.join(', '));
  await s.ctx.close();

  await browser.close();
  console.log(`page fixes: ${pass}/${pass + fail} passed`);
  process.exit(fail ? 1 : 0);
})();
