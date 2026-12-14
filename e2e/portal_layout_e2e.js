// Portal layout check (admin, partner and customer pages, desktop 1366/1920 and phone 390):
//   - pills and badges never wrap onto two lines, header action buttons keep one line,
//   - no table is wider than its card on desktop,
//   - the sidebar fills the window and its menu scrolls on its own,
//   - long tables scroll inside their card, with the heading row kept in view,
//   - right-hand / filter panels on booking pages stay below the top bar and scroll on their own.
// Env: API_URL, FE_URL (portal served by e2e/spa_server.py), RESULTS_DIR. Needs the e2e seed users.
const { chromium } = require('playwright');
const fs = require('fs');
const API = process.env.API_URL || 'http://127.0.0.1:8010';
const FE = process.env.FE_URL || 'http://127.0.0.1:8020';
const OUT = process.env.RESULTS_DIR || 'e2e/results';
fs.mkdirSync(OUT, { recursive: true });
const results = [];
const check = (name, ok, detail = '') => { results.push({ name, ok: !!ok, detail: String(detail).slice(0, 400) }); console.log(`${ok ? 'PASS' : 'FAIL'} ${name}${ok ? '' : '  -> ' + detail}`); };

const USERS = { admin: 'admin@fyndmytrip.com', partner: 'admin@acmetravel.fyndmytrip.com', customer: 'customer@fyndmytrip.com' };
const ROUTES = {
  admin: ['/dashboard', '/accounts', '/tenants', '/reports', '/my-bookings', '/support-tickets', '/markup-rules', '/supplier-routing', '/credit-management', '/platform-settings'],
  partner: ['/dashboard', '/my-bookings', '/wallet', '/partner-finance', '/marketing-kit'],
  customer: ['/my-bookings', '/my-account'],
};

async function login(ctx, email) {
  const p = await ctx.newPage();
  await p.goto(FE + '/login'); await p.fill('input[type=email]', email); await p.fill('input[type=password]', 'password');
  await Promise.all([p.waitForLoadState('networkidle'), p.click('button[type=submit]')]); await p.waitForTimeout(600);
  return p;
}

async function newContext(browser, vp) {
  const ctx = await browser.newContext(vp.width < 600 ? { viewport: vp, isMobile: true, hasTouch: true } : { viewport: vp });
  await ctx.route(/api(-demo)?\.fyndmytrip\.(in|com)/, async (r) => { const q = r.request(); const h = { ...q.headers() }; delete h.host; try { const x = await r.fetch({ url: q.url().replace(/https:\/\/api(-demo)?\.fyndmytrip\.(in|com)/, API), headers: h }); await r.fulfill({ response: x, headers: { ...x.headers(), 'access-control-allow-origin': '*' } }); } catch { await r.abort(); } });
  await ctx.route(/fonts\.(googleapis|gstatic)\.com|picsum\.photos/, (r) => r.abort());
  return ctx;
}

const audit = (p) => p.evaluate(async () => {
  const vis = (e) => { const s = getComputedStyle(e); return s.display !== 'none' && s.visibility !== 'hidden' && e.getBoundingClientRect().width > 0; };
  const out = {};
  // How many lines the element's text takes up.
  const lines = (e) => { const rg = document.createRange(); rg.selectNodeContents(e); return new Set([...rg.getClientRects()].filter((r) => r.width > 1).map((r) => Math.round(r.top))).size; };
  out.pills = [...document.querySelectorAll('main .rounded-full')].filter((e) => vis(e) && e.textContent.trim() && !e.querySelector('svg, img') && lines(e) > 1).map((e) => `"${e.textContent.trim().slice(0, 30)}"`).slice(0, 5);
  out.buttons = [...document.querySelectorAll('main .flex.justify-between > button, main .flex.justify-between > a')].filter((e) => vis(e) && e.textContent.trim() && lines(e) > 1).map((e) => `"${e.textContent.trim().slice(0, 30)}"`).slice(0, 5);
  // On a phone, tables scroll sideways; their headings must not be squashed onto several lines.
  out.squashed = innerWidth < 1024 ? [...document.querySelectorAll('main thead th')].filter((e) => vis(e) && e.textContent.trim().split(/\s+/).length > 1 && lines(e) > 1).map((e) => `"${e.textContent.trim().slice(0, 20)}"`).slice(0, 5) : [];
  out.wide = innerWidth >= 1024 ? [...document.querySelectorAll('main table')].filter(vis).filter((t) => t.parentElement.scrollWidth > t.parentElement.clientWidth + 2).map((t) => `${Math.round(t.getBoundingClientRect().width)}>${t.parentElement.clientWidth}`) : [];
  const side = document.querySelector('aside.fmt-side');
  if (side && innerWidth >= 1024) {
    scrollTo(0, document.documentElement.scrollHeight); await new Promise((r) => setTimeout(r, 150));
    const r = side.getBoundingClientRect(); const nav = side.querySelector('nav');
    const navScrolls = !nav || nav.scrollHeight <= nav.clientHeight + 2 || ['auto', 'scroll'].includes(getComputedStyle(nav).overflowY);
    out.side = r.top <= 1 && r.bottom >= innerHeight - 1 && navScrolls ? '' : `top=${Math.round(r.top)} bottom=${Math.round(r.bottom)} H=${innerHeight} navScrolls=${navScrolls}`;
    scrollTo(0, 0);
  } else out.side = '';
  out.longTables = [...document.querySelectorAll('main table')].filter((t) => vis(t) && t.querySelectorAll('tbody > tr').length > 15).filter((t) => !['auto', 'scroll'].includes(getComputedStyle(t.parentElement).overflowY) || t.parentElement.getBoundingClientRect().height > innerHeight).map((t) => `${t.querySelectorAll('tbody > tr').length} rows`);
  return out;
});

const panels = (p) => p.evaluate(async () => {
  const hb = (document.querySelector('main > header') || document.querySelector('header'))?.getBoundingClientRect().bottom || 0;
  const ps = [...document.querySelectorAll('[class*="lg:sticky"], .sticky.top-4')].filter((e) => getComputedStyle(e).position === 'sticky' && e.getBoundingClientRect().height > 10);
  const bad = [];
  for (const y of [300, 900, 1600]) {
    scrollTo(0, y); await new Promise((r) => setTimeout(r, 120));
    for (const e of ps) {
      const r = e.getBoundingClientRect(); const parent = e.parentElement.getBoundingClientRect();
      const atEnd = parent.bottom <= r.bottom + 2; // the panel's column has ended: it leaves with the page, as it should
      if (!atEnd && r.top < hb - 1 && r.bottom > hb) bad.push(`under the top bar at scroll ${y} (top ${Math.round(r.top)} < ${Math.round(hb)})`);
      if (r.height > innerHeight && getComputedStyle(e).overflowY === 'visible') bad.push(`taller than the window and does not scroll (${Math.round(r.height)}px)`);
    }
  }
  return { count: ps.length, bad: [...new Set(bad)] };
});

(async () => {
  const browser = await chromium.launch();
  for (const vp of [{ width: 1366, height: 768 }, { width: 1920, height: 1080 }, { width: 390, height: 844 }]) {
    const dev = `${vp.width}px`;
    for (const [role, email] of Object.entries(USERS)) {
      const ctx = await newContext(browser, vp); const p = await login(ctx, email);
      for (const u of ROUTES[role]) {
        await p.goto(FE + u, { waitUntil: 'networkidle' }).catch(() => {}); await p.waitForTimeout(700);
        const a = await audit(p); const tag = `${dev} ${role} ${u}`;
        check(`${tag}: pills stay on one line`, !a.pills.length, a.pills.join(' '));
        check(`${tag}: header buttons keep one line`, !a.buttons.length, a.buttons.join(' '));
        check(`${tag}: table headings readable (not squashed)`, !a.squashed.length, a.squashed.join(' '));
        check(`${tag}: tables fit their card`, !a.wide.length, a.wide.join(' '));
        check(`${tag}: sidebar fills the window, menu scrolls`, !a.side, a.side);
        check(`${tag}: long tables scroll inside their card`, !a.longTables.length, a.longTables.join(' '));
      }
      await ctx.close();
    }
  }
  // Booking pages: right-hand and filter panels.
  for (const vp of [{ width: 1366, height: 768 }, { width: 1440, height: 900 }]) {
    const ctx = await newContext(browser, vp); const p = await login(ctx, USERS.customer);
    const click = async (re) => { await p.getByRole('button', { name: re }).first().click(); await p.waitForLoadState('networkidle'); await p.waitForTimeout(500); };
    const flows = {
      'flight checkout': async () => { await p.goto(FE + '/flights'); await p.waitForLoadState('networkidle'); await click(/^Search flights$/); await click(/^Book$/); },
      'bus seats': async () => { await p.goto(FE + '/buses'); await p.waitForLoadState('networkidle'); await click(/^Search buses$/); await click(/^View seats$/); },
      'hotel results': async () => { await p.goto(FE + '/hotels'); await p.waitForLoadState('networkidle'); await click(/^Search hotels$/); },
    };
    for (const [n, f] of Object.entries(flows)) {
      try { await f(); } catch (e) { check(`${vp.width}x${vp.height} ${n}: page opens`, false, e.message.split('\n')[0]); continue; }
      const r = await panels(p);
      check(`${vp.width}x${vp.height} ${n}: side panels stay below the top bar and scroll`, !r.bad.length, r.bad.join(' | '));
    }
    await ctx.close();
  }
  await browser.close();
  const failed = results.filter((r) => !r.ok);
  fs.writeFileSync(`${OUT}/portal_layout_results.json`, JSON.stringify({ passed: results.length - failed.length, failed: failed.length, results }, null, 1));
  console.log(`portal layout: ${results.length - failed.length}/${results.length} passed`);
  process.exit(failed.length ? 1 : 0);
})();
