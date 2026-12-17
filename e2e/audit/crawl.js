// Module audit crawler: signs in as each role, visits every sidebar page and
// records what each list page offers (S.No, totals, page size, filters, CRUD
// buttons) plus console errors, failed API calls and broken images.
const { chromium } = require('playwright');
const fs = require('fs');
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.OUT || __dirname + '/out';
const ROLES = (process.env.ROLES || 'admin@fyndmytrip.com,staff@fyndmytrip.com,admin@acmetravel.fyndmytrip.com,agent@fyndmytrip.com,subagent@acmetravel.fyndmytrip.com,customer@fyndmytrip.com').split(',');
async function token(email) {
  const r = await fetch(API + '/api/auth/login', { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify({ email, password: 'password' }) });
  return r.json();
}
(async () => {
  fs.mkdirSync(OUT + '/shots', { recursive: true });
  const browser = await chromium.launch();
  const report = {};
  for (const email of ROLES) {
    const login = await token(email);
    const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    await ctx.route(/https:\/\/api(-demo)?\.fyndmytrip\.(com|in)\//, async route => {
      const req = route.request();
      const url = req.url().replace(/https:\/\/api(-demo)?\.fyndmytrip\.(com|in)/, API);
      const headers = { ...req.headers() }; delete headers['host'];
      try { const resp = await route.fetch({ url, headers }); await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
    });
    await ctx.addInitScript(([t, u]) => { localStorage.setItem('fyndmytrip_token', t); localStorage.setItem('fyndmytrip_user', u); }, [login.token || login.access_token, JSON.stringify(login.user)]);
    const page = await ctx.newPage();
    let errs = [], bad = [];
    page.on('pageerror', e => errs.push('pageerror: ' + e.message.slice(0, 200)));
    page.on('console', m => { if (m.type() === 'error' && !/favicon/.test(m.text())) errs.push(m.text().slice(0, 200)); });
    page.on('response', r => { if (r.status() >= 400 && /\/api\//.test(r.url())) bad.push(r.status() + ' ' + r.request().method() + ' ' + r.url().replace(/^https?:\/\/[^/]+/, '')); });
    await page.goto(FE + '/dashboard'); await page.waitForLoadState('networkidle').catch(() => {}); await page.waitForTimeout(1500);
    const links = await page.evaluate(() => [...new Set([...document.querySelectorAll('aside a[href], nav a[href]')].map(a => a.getAttribute('href')).filter(h => h && h.startsWith('/') && !h.startsWith('//')))]);
    const pages = {};
    for (const href of ['/dashboard', ...links.filter(l => l !== '/dashboard')]) {
      errs = []; bad = [];
      try { await page.goto(FE + href, { timeout: 30000 }); await page.waitForLoadState('networkidle', { timeout: 15000 }).catch(() => {}); await page.waitForTimeout(1200); } catch (e) { pages[href] = { error: e.message.slice(0, 200) }; continue; }
      const info = await page.evaluate(() => {
        const txt = el => (el.innerText || '').trim().replace(/\s+/g, ' ');
        const tables = [...document.querySelectorAll('table')].map(t => {
          const heads = [...t.querySelectorAll('thead th')].map(txt);
          const rows = t.querySelectorAll('tbody tr').length;
          const firstRowBtns = [...(t.querySelector('tbody tr')?.querySelectorAll('button, a') || [])].map(b => txt(b) || b.getAttribute('aria-label') || b.title).filter(Boolean).slice(0, 8);
          return { heads: heads.slice(0, 14), rows, rowActions: firstRowBtns };
        });
        const body = txt(document.querySelector('main') || document.body);
        const selects = [...document.querySelectorAll('select')].map(s => [...s.options].map(o => o.textContent.trim()).slice(0, 12));
        const sizeSel = selects.find(o => o.some(x => /^(25|50|100)\b/.test(x)));
        const btns = [...document.querySelectorAll('main button, main a')].map(txt).filter(Boolean);
        const imgs = [...document.images].filter(i => i.complete && i.naturalWidth === 0 && i.src).map(i => i.src).slice(0, 5);
        return {
          title: txt(document.querySelector('main h1, h1') || { innerText: '' }).slice(0, 80),
          tables,
          sno: tables.some(t => t.heads.some(h => /^(S\.?\s?No\.?|#|Sl\.? ?No)$/i.test(h))),
          pager: /\b(next|previous|prev)\b/i.test(btns.join('|')) || !!document.querySelector('[aria-label*=pagination i], .pagination'),
          pageSize: sizeSel ? sizeSel.join('/') : null,
          dateInputs: document.querySelectorAll('input[type=date], input[type=datetime-local]').length,
          statusFilter: selects.some(o => o.some(x => /^(all statuses|status|any status|all)$/i.test(x)) && o.some(x => /(pending|active|confirmed|open|paid)/i.test(x))),
          search: document.querySelectorAll('input[type=search], input[placeholder*=earch i]').length,
          totalText: (body.match(/(\d[\d,]*\s+(results?|records?|bookings?|entries|items|total))|(total[^.]{0,30})|(showing[^.]{0,40})/i) || [''])[0].slice(0, 60),
          addBtn: btns.filter(b => /^(\+\s*)?(add|new|create)\b/i.test(b)).slice(0, 4),
          brokenImgs: imgs,
          empty: /no (results|records|data|bookings)|nothing (here|yet)/i.test(body),
        };
      });
      info.consoleErrors = [...new Set(errs)].slice(0, 5); info.apiErrors = [...new Set(bad)].slice(0, 8);
      pages[href] = info;
      await page.screenshot({ path: `${OUT}/shots/${email.split('@')[0]}-${email.split('@')[1].split('.')[0]}${href.replace(/[^a-z0-9]+/gi, '_')}.png` }).catch(() => {});
      console.log(email, href, info.tables.length + 't', info.apiErrors.length + 'apiErr', info.consoleErrors.length + 'cErr');
    }
    report[email] = pages;
    await ctx.close();
  }
  fs.writeFileSync(OUT + '/crawl.json', JSON.stringify(report, null, 1));
  await browser.close();
})();
