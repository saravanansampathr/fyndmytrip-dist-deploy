const { chromium } = require('playwright');
// Approved UI layer (tools/approved-ui): the 12 approved designs as 24 templates.
// FyndMyTrip's own default (103, the D11 + D04 merged design) on the home page, desktop and phone; every one of the 24
// templates draws its hero and home sections with no sideways scroll; the D07 bottom bar on
// phones; the D10 agent dashboard with live wallet; flight results keep every filter and sort.
// Run via e2e/run.sh (FE_URL, API_URL) or on its own against a served frontend/.
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
const fs = require('fs');
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 300) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const DESK = { viewport: { width: 1440, height: 900 } };
const PHONE = { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true };
const templates = JSON.parse(fs.readFileSync(__dirname + '/../tools/approved-ui/templates.json', 'utf8'));

async function session(browser, opts) {
  const ctx = await browser.newContext(opts);
  await ctx.route(/api(-demo)?\.fyndmytrip\.(in|com)/, async (r) => { const q = r.request(); const h = { ...q.headers() }; delete h.host; try { const x = await r.fetch({ url: q.url().replace(/https:\/\/api(-demo)?\.fyndmytrip\.(in|com)/, API), headers: h }); await r.fulfill({ response: x, headers: { ...x.headers(), 'access-control-allow-origin': '*' } }); } catch { await r.abort(); } });
  await ctx.route(/fonts\.(googleapis|gstatic)\.com/, (r) => r.abort());
  const page = await ctx.newPage();
  const errors = []; page.on('pageerror', (e) => errors.push(e.message)); page.on('dialog', (d) => d.dismiss());
  return { ctx, page, errors };
}
const settle = async (p) => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(700); };
const noSide = (p) => p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);

(async () => {
  const browser = await chromium.launch(process.env.CHROMIUM_PATH ? { executablePath: process.env.CHROMIUM_PATH, args: ['--no-sandbox'] } : {});
  for (const [label, opts] of [['desktop', DESK], ['phone', PHONE]]) {
    const { ctx, page, errors } = await session(browser, opts);
    // A browser that last saw no template gets the template after its first render (Dec 20 blank-page bug).
    await page.goto(FE + '/?ap=0'); await page.evaluate(() => localStorage.setItem('fmt.ap.last', '-1')); await page.reload(); await settle(page);
    check(`${label}: template arriving after the first render still draws the page`, (await page.getAttribute('html', 'data-ap')) === '103' && (await page.locator('[data-testid=ap-hero] form.fpu-search').count()) === 1 && !errors.length, errors.join(' | '));
    check(`${label}: footer company line with Afynd and FyndTech links in new tabs`, (await page.locator('[data-testid=ap-madeby] a[target=_blank]').count()) === 2);
    await page.goto(FE + '/?ap=0'); await settle(page);
    check(`${label}: FyndMyTrip shows its approved default (103)`, (await page.getAttribute('html', 'data-ap')) === '103', await page.getAttribute('html', 'data-ap'));
    check(`${label}: approved hero with the search card`, await page.locator('[data-testid=ap-hero] form.fpu-search').isVisible());
    check(`${label}: hero headline`, /Discover the World with/.test(await page.locator('[data-testid=ap-hero] h1').innerText()));
    for (const t of ['ap-offers', 'ap-dest', 'ap-recent', 'ap-trust']) check(`${label}: home section ${t}`, await page.locator(`[data-testid=${t}]`).count() === 1);
    check(`${label}: offers show live coupon codes`, (await page.locator('[data-testid=ap-offers] code').count()) > 0);
    check(`${label}: older duplicate offers block hidden`, !(await page.locator('#offers').isVisible().catch(() => false)));
    check(`${label}: no sideways scroll`, await noSide(page));
    if (label === 'phone') check('phone: bottom bar on the home page', await page.locator('[data-testid=ap-tabbar]').isVisible());
    else check('desktop: no bottom bar', !(await page.locator('[data-testid=ap-tabbar]').isVisible()));
    // Destinations tabs switch the cards.
    await page.locator('[data-testid=ap-dest] [role=tab]', { hasText: 'Domestic' }).click(); await page.waitForTimeout(200);
    check(`${label}: destination tabs`, (await page.locator('[data-testid=ap-dest] .ap-dest-card').count()) > 0);
    // The search card still searches.
    await page.locator('[data-testid=ap-hero] button[type=submit]').click(); await settle(page);
    check(`${label}: search from the approved card opens flight results`, /\/flights/.test(page.url()) && (await page.locator('[data-testid=fx-filters], [data-testid=fmt-filter-fab]').count()) > 0, page.url());
    check(`${label}: sort tabs kept`, (await page.locator('text=Cheapest').count()) > 0);
    // All 24 templates.
    for (const t of templates) {
      await page.goto(FE + '/?ap=' + t.id); await settle(page);
      const ok = (await page.getAttribute('html', 'data-ap')) === String(t.id) && await page.locator(`.ap-hero--${t.home}`).isVisible() && await page.locator('[data-testid=ap-home]').isVisible();
      check(`${label}: template ${t.id} ${t.name} (${t.ref}) draws`, ok);
      check(`${label}: template ${t.id} no sideways scroll`, await noSide(page));
      if (label === 'desktop' && t.id <= 104) await page.screenshot({ path: `${OUT}/approved-${t.id}.png` });
    }
    await page.goto(FE + '/?ap=0'); await settle(page);
    check(`${label}: no JS errors`, !errors.length, errors.join(' | '));
    await ctx.close();
  }
  // Agent dashboard (D10).
  for (const [label, opts] of [['desktop', DESK], ['phone', PHONE]]) {
    const { ctx, page, errors } = await session(browser, opts);
    await page.goto(FE + '/login'); await page.fill('input[type=email]', 'agent@fyndmytrip.com'); await page.fill('input[type=password]', 'password');
    await Promise.all([page.waitForLoadState('networkidle'), page.click('button[type=submit]')]); await page.waitForTimeout(800);
    await page.goto(FE + '/dashboard'); await settle(page);
    check(`${label}: agent dashboard top (D10)`, await page.locator('[data-testid=ap-agent-top]').isVisible());
    check(`${label}: live wallet balance`, /₹5,00,000/.test(await page.locator('[data-testid=ap-agent-top] .ap-kpi').first().innerText()));
    check(`${label}: quick actions`, (await page.locator('[data-testid=ap-agent-top] .ap-qa-a').count()) >= 5);
    check(`${label}: agent dashboard no sideways scroll`, await noSide(page));
    check(`${label}: agent no JS errors`, !errors.length, errors.join(' | '));
    await ctx.close();
  }
  await browser.close();
  const failed = results.filter((r) => !r.ok);
  console.log(`\napproved UI: ${results.length - failed.length}/${results.length} passed`);
  process.exit(failed.length ? 1 : 0);
})();
