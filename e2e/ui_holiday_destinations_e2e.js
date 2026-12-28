const { chromium } = require('playwright');
// Holidays page: "Explore by destination" shows the destinations that have
// packages. Photos that need a credit are never shown and no tile carries a
// credit line: a tile shows its own package's cover photo, else our artwork; clicking a tile searches that destination
// and the list shows only its packages; typing a destination, city or route
// stop in the search box finds packages too. Desktop + phone.
// Needs: fresh DB (HolidaySamplePackageSeeder) + e2e/holiday_destinations_seed.php.
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 400) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };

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
    const settle = async () => { await page.waitForLoadState('networkidle').catch(() => {}); await page.waitForTimeout(900); };

    await page.goto(`${FE}/packages`); await settle();
    const sec = page.locator('[data-testid=fsp-dest]');
    await sec.scrollIntoViewIfNeeded(); await page.waitForTimeout(600);
    const tiles = sec.locator('[data-testid=fsp-dest-tile]');
    const names = await tiles.evaluateAll(a => a.map(t => t.getAttribute('data-place')));
    check(`${label}: tiles come from the catalogue (India first)`, names.length === 8 && names.slice(0, 3).join() === 'Kashmir,Kerala,Goa' && names.includes('Dubai'), names.join());
    const imgs = await tiles.evaluateAll(async a => Promise.all(a.map(async t => { const i = t.querySelector('img'); i.loading = 'eager'; const im = new Image(); im.src = i.currentSrc || i.src; await im.decode().catch(() => {}); return { place: t.getAttribute('data-place'), photo: t.classList.contains('is-photo'), src: i.currentSrc || i.src, w: im.naturalWidth, shown: i.clientWidth * devicePixelRatio, credit: (t.querySelector('.fsp-tile-credit') || {}).textContent || '', title: t.getAttribute('title') || '' }; })));
    const photos = imgs.filter(i => i.photo);
    check(`${label}: no credited destination photo is shown`, !imgs.some(i => /holiday-media\/s0e2e0dst\//.test(i.src)), JSON.stringify(imgs.map(i => [i.place, i.src])));
    check(`${label}: no tile shows a photo credit`, imgs.every(i => !i.credit && !/Wikimedia|CC BY/.test(i.title)) && await sec.locator('text=/Wikimedia|CC BY/').count() === 0, JSON.stringify(imgs.map(i => [i.title, i.credit])));
    check(`${label}: every photo is a different picture`, new Set(photos.map(p => p.src.replace(/-w800/, ''))).size === photos.length, photos.map(p => p.src).join(' | '));
    for (const p of photos.filter(p => !/\.svg(\?|$)/.test(p.src))) check(`${label}: ${p.place} photo is sharp (${p.w}px for ${Math.round(p.shown)} shown)`, p.w >= 800 && p.w >= Math.min(p.shown, 2048) * 0.95, JSON.stringify(p));
    const dubai = imgs.find(i => i.place === 'Dubai');
    check(`${label}: a destination without a photo shows our artwork`, dubai && !dubai.photo && /\/img\/art\/dubai\.svg/.test(dubai.src), JSON.stringify(dubai));
    const sub = await tiles.first().locator('small').first().innerText();
    check(`${label}: tile says how many packages`, /^1 package/.test(sub), sub);
    await page.screenshot({ path: `${OUT}/holiday-destinations-${label}.png` });
    await sec.screenshot({ path: `${OUT}/holiday-destinations-tiles-${label}.png` });

    // Click Kerala: search box filled, list shows the Kerala package only.
    await tiles.filter({ has: page.locator('strong', { hasText: 'Kerala' }) }).first().click();
    await settle();
    const box = page.locator('input[aria-label="Search holidays"]');
    check(`${label}: search box asks for a destination, city or package`, await box.getAttribute('placeholder') === 'Search destination, city or package');
    check(`${label}: Kerala tile fills the search`, await box.inputValue() === 'Kerala', await box.inputValue());
    const cards = async () => page.locator('[data-testid=fsp-package-card] h3').allInnerTexts();
    let c = await cards();
    check(`${label}: Kerala shows the Kerala package`, c.length === 1 && /Kerala Backwaters/.test(c[0]), c.join(' | '));

    // Typing a city that is only in the route (Munnar) or a country name (Thailand).
    for (const [q, want] of [['Munnar', /Kerala Backwaters/], ['Thailand', /Phuket & Krabi/], ['Pahalgam', /Kashmir Valley/]]) {
      await box.fill(q); await settle();
      c = await cards();
      check(`${label}: searching "${q}" finds it`, c.length === 1 && want.test(c[0]), c.join(' | '));
    }
    await box.fill(''); await settle();
    c = await cards();
    check(`${label}: clearing the search lists every package`, c.length >= 8, c.length);
    const wide = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    check(`${label}: no sideways scroll`, wide <= 1, wide);
    check(`${label}: no page errors`, errors.length === 0, errors.join(' | '));
    await ctx.close();
  }
  await browser.close();
  require('fs').writeFileSync(`${OUT}/ui_holiday_destinations_results.json`, JSON.stringify(results, null, 1));
  const failed = results.filter(r => !r.ok).length;
  console.log(`\n${results.length - failed} passed, ${failed} failed`);
  process.exit(failed ? 1 : 0);
})();
