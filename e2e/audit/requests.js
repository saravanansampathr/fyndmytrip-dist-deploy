// Lists the GET API calls each portal page makes (to find lists fetched without paging).
const { chromium } = require('playwright');
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
(async () => {
  const email = process.env.EMAIL || 'admin@fyndmytrip.com';
  const login = await (await fetch(API + '/api/auth/login', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ email, password: 'password' }) })).json();
  const browser = await chromium.launch(); const ctx = await browser.newContext();
  await ctx.route(/https:\/\/api(-demo)?\.fyndmytrip\.(com|in)\//, async route => { const req = route.request(); const url = req.url().replace(/https:\/\/api(-demo)?\.fyndmytrip\.(com|in)/, API); const h = { ...req.headers() }; delete h.host; try { const r = await route.fetch({ url, headers: h }); await route.fulfill({ response: r, headers: { ...r.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); } });
  await ctx.addInitScript(([t, u]) => { localStorage.setItem('fyndmytrip_token', t); localStorage.setItem('fyndmytrip_user', u); }, [login.token, JSON.stringify(login.user)]);
  const page = await ctx.newPage(); let reqs = [];
  page.on('request', r => { if (r.method() === 'GET' && /fyndmytrip\.(com|in)\/api\//.test(r.url())) reqs.push(r.url().replace(/^.*\/api/, '')); });
  const paths = (process.env.PATHS || '').split(',');
  for (const p of paths) { reqs = []; await page.goto(FE + p); await page.waitForLoadState('networkidle').catch(() => {}); await page.waitForTimeout(800); console.log(p, '=>', [...new Set(reqs)].join('  ')); }
  await browser.close();
})();
