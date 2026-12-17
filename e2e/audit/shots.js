// Screenshots of given portal pages for one user (visual check of list tools).
const { chromium } = require('playwright');
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
(async () => {
  const email = process.env.EMAIL || 'admin@fyndmytrip.com', out = process.env.OUT || __dirname + '/out/kit';
  require('fs').mkdirSync(out, { recursive: true });
  const login = await (await fetch(API + '/api/auth/login', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ email, password: 'password' }) })).json();
  const browser = await chromium.launch(); const ctx = await browser.newContext({ viewport: { width: +(process.env.W || 1440), height: +(process.env.H || 900) } });
  await ctx.route(/https:\/\/api(-demo)?\.fyndmytrip\.(com|in)\//, async route => { const req = route.request(); const url = req.url().replace(/https:\/\/api(-demo)?\.fyndmytrip\.(com|in)/, API); const h = { ...req.headers() }; delete h.host; try { const r = await route.fetch({ url, headers: h }); await route.fulfill({ response: r, headers: { ...r.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); } });
  await ctx.addInitScript(([t, u]) => { localStorage.setItem('fyndmytrip_token', t); localStorage.setItem('fyndmytrip_user', u); }, [login.token, JSON.stringify(login.user)]);
  const page = await ctx.newPage(); const errs = [];
  page.on('pageerror', e => errs.push(e.message));
  for (const p of (process.env.PATHS || '/tenants').split(',')) {
    await page.goto(FE + p); await page.waitForLoadState('networkidle').catch(() => {}); await page.waitForTimeout(1200);
    const info = await page.evaluate(() => [...document.querySelectorAll('table.lk-table')].map(t => t.dataset.lkMode + ' rows=' + t.tBodies[0]?.rows.length + ' foot=' + (t.closest('main').querySelector('.lk-foot')?.innerText || '').replace(/\s+/g, ' ').slice(0, 120)));
    console.log(p, JSON.stringify(info));
    await page.screenshot({ path: `${out}/${email.split('@')[0]}${p.replace(/[^a-z0-9]+/gi, '_')}.png`, fullPage: !!process.env.FULL });
  }
  console.log('errors', errs);
  await browser.close();
})();
