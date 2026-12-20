// UI/UX quality gate, run on every pull request (.github/workflows/ui-quality.yml)
// and locally:  node e2e/ux/quality.js   (API on :8010, portal :8020, storefront :8030)
//
// 1. Journey: guest flight booking from the home page's service tabs to the
//    confirmation, on desktop and phone, plus the OTA pieces (recent
//    searches, date strip, sort tabs, phone app-shell drawer).
// 2. Layout: no page scrolls sideways on a 390px phone.
// 3. Accessibility: axe-core (WCAG 2.1 A/AA) on every key page. "critical"
//    findings fail the run; "serious" ones are reported, and fail too once
//    their count rises above the baseline in axe-baseline.json (so the
//    gate only ever ratchets up).
// Results: $RESULTS_DIR/ux-quality.json
const { chromium, devices } = require('playwright');
const { AxeBuilder } = require('@axe-core/playwright');
const fs = require('fs');
const path = require('path');
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const SF = process.env.SF_URL || 'http://127.0.0.1:8030';
const OUT = process.env.RESULTS_DIR || path.join(__dirname, 'results'); fs.mkdirSync(OUT, { recursive: true });
const BASE = JSON.parse(fs.readFileSync(path.join(__dirname, 'axe-baseline.json'), 'utf8'));
const results = []; const axeReport = {};
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 500) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };

async function context(browser, kind) {
  const ctx = await browser.newContext({ ...(kind === 'phone' ? devices['iPhone 13'] : { viewport: { width: 1366, height: 900 } }), locale: 'en-IN', timezoneId: 'Asia/Kolkata' });
  await ctx.route('https://api-demo.fyndmytrip.com/**', async (route) => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    try { const r = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: r, headers: { ...r.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
  });
  await ctx.route(/picsum\.photos|fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());
  return ctx;
}
const settle = async (p) => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(600); };
const click = async (p, re) => { await p.locator('button').filter({ hasText: re }).filter({ visible: true }).first().click(); await settle(p); };

async function axe(p, name) {
  const r = await new AxeBuilder({ page: p }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();
  const by = (lvl) => r.violations.filter((v) => v.impact === lvl);
  axeReport[name] = r.violations.map((v) => ({ id: v.id, impact: v.impact, nodes: v.nodes.length, help: v.help, examples: v.nodes.slice(0, 4).map((n) => `${n.target.join(' ')} ${n.any[0]?.data?.fgColor ? `${n.any[0].data.fgColor} on ${n.any[0].data.bgColor} (${n.any[0].data.contrastRatio})` : ''}`) }));
  // The exact logo pink (#ff234f, hover #e8173f) is kept on buttons and small text by the
  // owner's choice, below 4.5:1. Those nodes are reported in the JSON but not counted, so the
  // gate doesn't move with how many flights or airlines a day's data shows.
  const logoPink = (n) => { const d = n.any[0]?.data || {}; return [d.fgColor, d.bgColor].some((c) => /^#(ff234f|e8173f)$/i.test(c || '')); };
  const counted = (v) => (v.id === 'color-contrast' ? v.nodes.filter((n) => !logoPink(n)) : v.nodes);
  const critical = by('critical'), serious = by('serious').reduce((n, v) => n + counted(v).length, 0);
  check(`a11y ${name}: no critical issues`, critical.length === 0, critical.map((v) => `${v.id} (${v.nodes.length}): ${v.nodes[0]?.target}`).join('; '));
  const cap = BASE[name] ?? 0;
  check(`a11y ${name}: serious issues ${serious} <= baseline ${cap}`, serious <= cap, by('serious').map((v) => `${v.id} ×${counted(v).length}`).join(', '));
}
async function noSideScroll(p, name) {
  const w = await p.evaluate(() => ({ doc: document.documentElement.scrollWidth, vw: window.innerWidth }));
  check(`layout ${name}: no sideways scroll on a phone (${w.doc}px ≤ ${w.vw}px)`, w.doc <= w.vw + 1, JSON.stringify(w));
}

(async () => {
  const browser = await chromium.launch();
  for (const kind of ['desktop', 'phone']) {
    const ctx = await context(browser, kind); const p = await ctx.newPage();
    const errors = []; p.on('pageerror', (e) => errors.push(e.message));
    try {
      await p.goto(FE + '/'); await settle(p);
      check(`${kind} home: service tabs`, await p.getByTestId('ota-service-tabs').isVisible());
      check(`${kind} home: trust strip`, await p.getByTestId('ota-why').isVisible() || await p.getByTestId('ap-trust').isVisible());
      await axe(p, `${kind}:home`); if (kind === 'phone') await noSideScroll(p, 'home');
      await p.getByTestId('ota-service-tabs').getByText('Flights', { exact: true }).click(); await settle(p);
      await click(p, /^Search flights$/);
      check(`${kind} results: date strip`, await p.getByTestId('ota-date-strip').isVisible());
      check(`${kind} results: sort tabs`, await p.getByTestId('ota-sort-tabs').isVisible());
      if (kind === 'phone') {
        check('phone results: search folds into a slim bar', await p.getByTestId('frx-bar').isVisible() && !(await p.locator('.ota-search-card').isVisible()));
        await noSideScroll(p, 'results');
      }
      // Cheapest tab sorts by price.
      await p.getByTestId('ota-sort-tabs').getByText('Cheapest').click(); await p.waitForTimeout(300);
      const prices = await p.locator('.frx-price').allInnerTexts();
      const nums = prices.slice(0, 5).map((t) => parseFloat(t.replace(/[^\d.]/g, '')));
      check(`${kind} results: Cheapest tab sorts by price`, nums.length > 1 && nums.every((v, i) => !i || v >= nums[i - 1]), nums.join(','));
      await axe(p, `${kind}:results`);
      await click(p, /^Book$/);
      await p.fill('#guest_name', 'Guest Traveller').catch(() => {});
      await p.fill('#contact_email', `ux${Date.now()}@example.com`); await p.fill('#contact_phone', '9' + String(Date.now()).slice(-9));
      await p.fill('#first-name-0', 'Asha'); await p.fill('#last-name-0', 'Rao');
      await axe(p, `${kind}:travellers`); if (kind === 'phone') await noSideScroll(p, 'travellers');
      await click(p, /Continue to seats/); await click(p, /Continue to review/);
      await axe(p, `${kind}:review`);
      await click(p, /^(Pay|Proceed to payment gateway)/);
      if (await p.getByText('Choose a payment method').count()) { await axe(p, `${kind}:payment`); await click(p, /UPI/); await click(p, /completed payment/); }
      await p.getByText(/Booking confirmed/).first().waitFor({ timeout: 15000 });
      check(`${kind} journey: booking confirmed`, await p.getByTestId('fmt-confirm-hero').isVisible());
      await axe(p, `${kind}:confirmation`);
      await p.goto(FE + '/'); await settle(p);
      check(`${kind} home: recent search shown after searching`, /DEL → BOM/.test(await p.getByTestId('ota-recent').innerText().catch(() => '')));
      for (const [n, u] of [['partners', '/partners'], ['login', '/login'], ['seo-route', '/flights/maa-to-del-flights']]) { await p.goto(FE + u); await settle(p); await axe(p, `${kind}:${n}`); if (kind === 'phone') await noSideScroll(p, n); }
      // Storefront (white-label) template 1.
      await p.goto(SF + '/?template=1'); await settle(p); await axe(p, `${kind}:storefront-home`);
      await p.locator('form[data-search] button[type=submit]').first().click(); await p.getByTestId('sf-date-strip').waitFor({ timeout: 15000 });
      check(`${kind} storefront: date strip on results`, true); await axe(p, `${kind}:storefront-results`);
      await p.goto(SF + '/?template=1#/'); await settle(p);
      check(`${kind} storefront: recent searches`, await p.getByTestId('sf-recent').isVisible());
    } catch (e) {
      check(`${kind} journey completes`, false, e.message.split('\n')[0]);
      await p.screenshot({ path: `${OUT}/ux-fail-${kind}.png`, fullPage: true }).catch(() => {});
    }
    check(`${kind}: no JS errors`, errors.length === 0, errors.join(' | '));
    await ctx.close();
  }
  // Signed-in portal on a phone: the sidebar is a drawer, nothing scrolls sideways.
  {
    const ctx = await context(browser, 'phone'); const p = await ctx.newPage();
    try {
      await p.goto(FE + '/login'); await p.fill('input[type=email]', 'customer@fyndmytrip.com'); await p.fill('input[type=password]', 'password');
      await Promise.all([p.waitForLoadState('networkidle'), p.click('button[type=submit]')]); await p.goto(FE + '/dashboard'); await settle(p);
      await noSideScroll(p, 'dashboard');
      const side = p.locator('#fmt-side');
      check('phone dashboard: sidebar hidden until opened', !(await side.isVisible()) || (await side.boundingBox()).x < -100);
      await p.getByTestId('fmt-appbar').getByRole('button', { name: 'Open menu' }).click(); await p.waitForTimeout(400);
      check('phone dashboard: menu opens the sidebar', (await side.boundingBox()).x >= 0);
      await axe(p, 'phone:dashboard');
    } catch (e) { check('phone dashboard checks complete', false, e.message.split('\n')[0]); }
    await ctx.close();
  }
  await browser.close();
  fs.writeFileSync(`${OUT}/ux-quality.json`, JSON.stringify({ results, axe: axeReport }, null, 2));
  const failed = results.filter((r) => !r.ok).length;
  console.log(`\nUX QUALITY: ${results.length - failed}/${results.length} passed`);
  process.exit(failed ? 1 : 0);
})();
