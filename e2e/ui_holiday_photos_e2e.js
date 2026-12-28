const { chromium } = require('playwright');
// Holiday photos are sharp on desktop and phone: cards load the 800px copy
// (falling back to the full photo), the package page loads the full 2048px
// photo, the gallery doesn't repeat the cover, and photos that need a
// credit (Wikimedia etc.) are never shown, so no credit line appears. Needs: fresh DB + e2e/holiday_photos_seed.php (Goa package).
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 400) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const SLUG = 'goa-beach-escape-north-south-goa';

(async () => {
  const browser = await chromium.launch();
  for (const [label, opts] of [['desktop', { viewport: { width: 1366, height: 900 } }], ['phone', { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 3 }]]) {
    const ctx = await browser.newContext(opts);
    const page = await ctx.newPage();
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    await page.route(/https:\/\/api-demo\.fyndmytrip\.(in|com)\/.*/, async route => {
      const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
      const url = req.url().replace(/https:\/\/api-demo\.fyndmytrip\.(in|com)/, API);
      try { const resp = await route.fetch({ url, headers }); await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
    });
    await page.route(/fonts\.(googleapis|gstatic)\.com|picsum\.photos/, r => r.fulfill({ status: 200, body: '' }));
    const fileW = async loc => loc.evaluate(async i => { const im = new Image(); im.src = i.currentSrc || i.src; await im.decode().catch(() => {}); return { cur: i.currentSrc || i.src, w: im.naturalWidth, shown: i.clientWidth * devicePixelRatio, srcset: i.getAttribute('srcset') || '' }; });
    const settle = async () => { await page.waitForLoadState('networkidle').catch(() => {}); await page.waitForTimeout(800); };

    await page.goto(`${FE}/packages`); await settle();
    const card = page.locator('img[src*="holiday-media/s0e2e0001/beach"]').first();
    await card.scrollIntoViewIfNeeded(); await page.waitForTimeout(800);
    const c = await fileW(card);
    check(`${label}: package card offers the 800px copy and the full photo`, /beach-w800\.jpg 800w/.test(c.srcset) && /beach\.jpg 2048w/.test(c.srcset), c.srcset);
    check(`${label}: card photo has at least as many pixels as the screen shows (${c.w}px for ${Math.round(c.shown)})`, c.w >= 800 && c.w >= Math.min(c.shown, 2048) * 0.95, JSON.stringify(c));
    await page.screenshot({ path: `${OUT}/holiday-photos-cards-${label}.png` });

    await page.goto(`${FE}/packages/${SLUG}`); await settle();
    const hero = page.locator('[data-testid=fsp-package-hero] .fsp-ph-media > img');
    const h = await fileW(hero);
    check(`${label}: package page photo is the full-size one (${h.w}px for ${Math.round(h.shown)})`, h.w >= 2000 && /beach\.jpg$/.test(h.cur), JSON.stringify(h));
    check(`${label}: no credit on our own cover photo`, await page.locator('[data-testid=photo-credit]').count() === 0);
    const thumbs = page.locator('[data-testid=fsp-package-hero] button img');
    const ts = await thumbs.evaluateAll(a => a.map(i => i.getAttribute('src')));
    check(`${label}: credited destination photos are left out of the gallery`, !ts.some(s => /fort|church/.test(s)) && !ts.some(s => /beach/.test(s)), ts.join(' | '));
    const allSrc = await page.locator('[data-testid=fsp-package-hero] img').evaluateAll(a => a.map(i => i.currentSrc || i.src));
    check(`${label}: no credited photo anywhere on the package page`, !allSrc.some(s => /fort|church/.test(s)), allSrc.join(' | '));
    check(`${label}: no photo credit text on the page`, await page.locator('[data-testid=gallery-credit], [data-testid=photo-credit]').count() === 0 && await page.locator('text=/via Wikimedia|CC BY/').count() === 0);
    const wide = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    check(`${label}: no sideways scroll`, wide <= 1, wide);
    await page.locator('[data-testid=fsp-package-hero]').scrollIntoViewIfNeeded();
    await page.screenshot({ path: `${OUT}/holiday-photos-package-${label}.png` });
    check(`${label}: no page errors`, errors.length === 0, errors.join(' | '));
    await ctx.close();
  }
  await browser.close();
  require('fs').writeFileSync(`${OUT}/ui_holiday_photos_results.json`, JSON.stringify(results, null, 1));
  const failed = results.filter(r => !r.ok).length;
  console.log(`\n${results.length - failed} passed, ${failed} failed`);
  process.exit(failed ? 1 : 0);
})();
