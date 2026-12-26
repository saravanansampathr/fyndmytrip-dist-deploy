const { chromium } = require('playwright');
// Service pages: one menu after login (customer, agent, guest), a landing page
// per service, hotel and bus result cards, holiday photos (Goa included) and
// detail hero, the booking stepper on desktop and phone, and the storefront's
// phone stepper + one menu. Run via e2e/run.sh (fresh DB, see reset_db.sh).
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const SF = process.env.SF_URL || 'http://127.0.0.1:8030';
const OUT = process.env.RESULTS_DIR || '.';
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 400) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const SERVICES = [['/flights', 'flight'], ['/hotels', 'hotel'], ['/buses', 'bus'], ['/cabs', 'cab'], ['/packages', 'holiday'], ['/cruises', 'cruise'], ['/activities', 'activity'], ['/insurance', 'insurance'], ['/visa', 'visa']];
const PHONE = { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true };

async function session(browser, email, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 }, ...opts });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  await page.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    try { const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
  });
  if (email) {
    await page.goto(FE + '/login'); await page.fill('input[type=email]', email); await page.fill('input[type=password]', 'password');
    await Promise.all([page.waitForLoadState('networkidle'), page.click('button[type=submit]')]); await page.waitForTimeout(700);
  }
  return { ctx, page, errors };
}
const settle = async p => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(600); };
const go = async (p, path) => { await p.goto(FE + path); await settle(p); };
const btn = async (p, re) => { await p.locator('button').filter({ hasText: re }).filter({ visible: true }).first().click(); await settle(p); };
// The header row of service links: is any of it visible on screen?
const headerMenuShown = p => p.evaluate(() => [...document.querySelectorAll('.fsp-hnav,.fsp-mnav')].some(n => { const s = getComputedStyle(n); const r = n.getBoundingClientRect(); return s.display !== 'none' && s.visibility !== 'hidden' && r.width > 0 && r.height > 0; }));
const tabsShown = p => p.locator('[data-testid=ota-service-tabs]').filter({ visible: true }).count();
const imagesOk = (p, sel) => p.evaluate(s => { const im = [...document.querySelectorAll(s)]; return { n: im.length, bad: im.filter(i => !i.complete || i.naturalWidth === 0).map(i => i.src) }; }, sel);
const noSideScroll = p => p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);

(async () => {
  const browser = await chromium.launch();

  // ---- one menu + landing page per service, as a customer -------------------
  {
    const { ctx, page, errors } = await session(browser, 'customer@fyndmytrip.com');
    for (const [path, svc] of SERVICES) {
      await go(page, path);
      check(`${svc}: landing sections`, await page.locator(`[data-testid=fsp-landing][data-svc=${svc}] section`).count() >= 2);
      check(`${svc}: service hero with artwork or its photo`, await page.locator(`.fsp-hero--${svc} :is(.fsp-hero-art,.fsp-hero-photo)`).count() === 1);
      check(`${svc}: one menu (tabs shown, header row hidden)`, (await tabsShown(page)) === 1 && !(await headerMenuShown(page)));
      // offers: the seeded coupons are for flights only, so only the flights page shows the section
      await page.waitForTimeout(400);
      const promos = await page.locator('[data-testid=fsp-promos]').count();
      if (svc === 'flight') check('flights: offers section lists the flight coupon codes', promos === 1 && /SAVE500/.test(await page.locator('[data-testid=fsp-promos]').innerText()) && /FLYFIRST10/.test(await page.locator('[data-testid=fsp-promos]').innerText()));
      else check(`${svc}: no offers section when the CRM has none for it`, promos === 0);
    }
    await go(page, '/');
    check('home: one menu', (await tabsShown(page)) === 1 && !(await headerMenuShown(page)));
    await go(page, '/my-bookings');
    check('my trips: header menu is back (no tabs on the page)', (await tabsShown(page)) === 0 && await headerMenuShown(page));
    await go(page, '/flights/delhi-to-mumbai-flights');
    check('SEO route page keeps its own content (no landing block)', await page.locator('[data-testid=fsp-landing]').count() === 0);

    // hotels: search -> rich cards with a picture, landing makes way for results
    await go(page, '/hotels'); await btn(page, /^Search hotels$/); await page.waitForTimeout(800);
    const hc = page.locator('[data-testid=fhx-card]');
    check('hotels: rich result cards (one per hotel)', await hc.count() > 0, await hc.count());
    const hImg = await imagesOk(page, '[data-testid=fhx-card] img');
    check('hotels: every card has a picture', hImg.n > 0 && hImg.bad.length === 0, JSON.stringify(hImg));
    check('hotels: per-night and total price', /\/ night/.test(await hc.first().innerText()) && /taxes incl/.test(await hc.first().innerText()));
    check('hotels: landing steps aside for results', await page.locator('[data-testid=fsp-landing]').count() === 0);

    // buses: search -> card head with times, points, seats left; seats still open
    await go(page, '/buses'); await btn(page, /^Search buses$/); await page.waitForTimeout(800);
    const bc = page.locator('[data-testid=fsp-bus-card]');
    check('buses: rich result cards', await bc.count() > 0, await bc.count());
    check('buses: times, boarding point and seats left', /\d\d:\d\d/.test(await bc.first().innerText()) && /seats? left/.test(await bc.first().innerText()));
    await btn(page, /^View seats$/); await page.waitForTimeout(800);
    check('buses: seat layout opens from the new card', await page.getByText(/Hide seats/).count() > 0);

    // holidays: every photo loads (Goa included), detail hero
    await go(page, '/packages'); await page.waitForTimeout(1200);
    const pImg = await imagesOk(page, 'img[alt]:not([alt=""])');
    check('holidays: every package photo loads', pImg.n >= 4 && pImg.bad.length === 0, JSON.stringify(pImg));
    const goa = page.locator('a[href^="/packages/goa"]').first();
    check('holidays: Goa package listed', await goa.count() === 1);
    await goa.click(); await settle(page); await page.waitForTimeout(800);
    check('Goa package: hero with title', /Goa/.test(await page.locator('[data-testid=fsp-package-hero] h1').innerText().catch(() => '')));
    const gImg = await imagesOk(page, '[data-testid=fsp-package-hero] img');
    check('Goa package: photo loads', gImg.n >= 1 && gImg.bad.length === 0, JSON.stringify(gImg));
    check('Goa package: what is included', await page.locator('.fsp-ph-inc-i').count() >= 2);
    const cover = await page.evaluate(async api => { const r = await fetch(api + '/api/packages'); const j = await r.json(); return (j.data || []).map(p => p.cover_image_url); }, API);
    check('API: no package points at the stock-photo service any more', cover.length > 0 && cover.every(u => u && !/picsum/.test(u)), cover.join(' '));

    // grid by default, list on request (remembered); hotels, holidays, visa
    await go(page, '/packages'); await page.waitForTimeout(800);
    check('holidays: cards in a grid by default', await page.locator('[data-testid=fsp-results-holiday] .fsp-rl-items.is-grid [data-testid=fsp-package-card]').count() >= 4);
    await page.locator('[data-testid=fsp-results-holiday] .fsp-rl-tog button').filter({ hasText: 'List' }).click(); await page.waitForTimeout(300);
    check('holidays: list view on request', await page.locator('[data-testid=fsp-results-holiday] .fsp-rl-items.is-list').count() === 1);
    await go(page, '/packages'); await page.waitForTimeout(800);
    check('holidays: list choice remembered', await page.locator('[data-testid=fsp-results-holiday] .fsp-rl-items.is-list').count() === 1);
    await page.locator('[data-testid=fsp-results-holiday] .fsp-rl-tog button').filter({ hasText: 'Grid' }).click();
    // hotels: list by default, 3 / 4 columns on request (hotel_ux_e2e.js covers the rest)
    await go(page, '/hotels'); await btn(page, /^Search hotels$/); await page.waitForTimeout(800);
    check('hotels: list view by default', await page.locator('.fhx-cards.is-list [data-testid=fhx-card]').count() > 0);

    // visa: country cards with estimated date, details with timeline + checklist, no promises
    await go(page, '/visa'); await page.waitForTimeout(800);
    const vc = page.locator('[data-testid=fsp-visa-card]');
    check('visa: country cards in a grid', await vc.count() >= 3 && await page.locator('[data-testid=fsp-results-visa] .fsp-rl-items.is-grid').count() === 1, await vc.count());
    check('visa: estimated date and price on the card', /Estimated by/.test(await vc.first().innerText()) && /per traveller/.test(await vc.first().innerText()));
    const vImg = await imagesOk(page, '[data-testid=fsp-visa-card] img');
    check('visa: every card has a picture', vImg.n >= 3 && vImg.bad.length === 0, JSON.stringify(vImg));
    await vc.first().locator('.fsp-visa-more').click(); await page.waitForTimeout(300);
    // Dec 22: details open in the visa popup, so the grid no longer moves.
    const vd = await page.locator('[data-testid=fsp-visa-info]').innerText().catch(() => '');
    // Owner's choice: the terms are small print behind a "Visa terms" link, not a notice on every card.
    const terms = page.locator('[data-testid=fsp-visa-info] [data-testid=fsp-visa-terms]');
    await terms.locator('summary').click(); await page.waitForTimeout(150);
    const tt = await terms.innerText().catch(() => '');
    check('visa: terms in the details as small print (non-refundable, GST on our charge, not an embassy)', await page.locator('.fsp-visa-body [data-testid=fsp-visa-terms]').count() === 0 && /non-refundable/i.test(tt) && /GST/.test(tt) && /not an embassy/i.test(tt), tt.slice(0, 200));
    await terms.locator('summary').click();
    check('visa: details show timeline and documents checklist', /How your application moves/i.test(vd) && /Documents you will need/i.test(vd) && /Passport/.test(vd), vd.slice(0, 200));
    await page.keyboard.press('Escape'); await page.waitForTimeout(200);
    const body = await page.locator('main').innerText();
    check('visa: no money-back or guaranteed-visa promises', !/money[ -]?back|100\s*%|guaranteed|assured/i.test(body), (body.match(/.{0,40}(money[ -]?back|100\s*%|guaranteed|assured).{0,40}/i) || [''])[0]);

    // booking stepper on desktop: every step name readable, none overlapping
    await go(page, '/flights'); await btn(page, /^Search flights$/); await page.waitForTimeout(800);
    await page.locator('button').filter({ hasText: /^Book$/ }).filter({ visible: true }).first().click(); await settle(page);
    const st = await page.evaluate(() => { const els = [...document.querySelectorAll('.fsp-stp-list .fsp-stp-l,.fsp-stp-list .fsp-stp-n')].map(e => e.getBoundingClientRect()); let ov = 0; for (let i = 0; i < els.length; i++) for (let j = i + 1; j < els.length; j++) { const a = els[i], b = els[j]; if (a.left < b.right - 1 && b.left < a.right - 1 && a.top < b.bottom - 1 && b.top < a.bottom - 1) ov++; } return { n: els.length, ov }; });
    check('stepper desktop: step names shown without overlap', st.n >= 6 && st.ov === 0, JSON.stringify(st));
    check('stepper: current step marked', await page.locator('.fsp-stp-i[aria-current=step]').count() === 1);
    check('customer pages: no JS errors', errors.length === 0, errors.join(' | '));
    await ctx.close();
  }

  // ---- phone: stepper is a compact "Step x of y" header, no sideways scroll ---
  {
    const { ctx, page, errors } = await session(browser, 'customer@fyndmytrip.com', PHONE);
    for (const [path, svc] of SERVICES) { await go(page, path); check(`phone ${svc}: no sideways scroll`, await noSideScroll(page)); }
    await go(page, '/visa'); await page.locator('.fsp-visa-more').first().click(); await page.waitForTimeout(300);
    check('phone visa details: no sideways scroll', await noSideScroll(page));
    await go(page, '/flights'); await btn(page, /^Search flights$/); await page.waitForTimeout(800);
    await page.locator('button').filter({ hasText: /^Book$/ }).filter({ visible: true }).first().click(); await settle(page);
    const m = page.locator('.fsp-stp-m');
    check('stepper phone: compact header shown', await m.isVisible() && /Step 1 of \d/i.test(await m.innerText()), await m.innerText().catch(() => ''));
    check('stepper phone: squeezed row hidden', !(await page.locator('.fsp-stp-list').isVisible()));
    check('stepper phone: next step named', /Next:/.test(await m.innerText()));
    check('phone pages: no JS errors', errors.length === 0, errors.join(' | '));
    await ctx.close();
  }

  // ---- agent (portal shell) and guest ---------------------------------------
  {
    const { ctx, page, errors } = await session(browser, 'agent@fyndmytrip.com');
    await go(page, '/flights');
    check('agent: one menu on a service page', (await tabsShown(page)) === 1 && !(await headerMenuShown(page)));
    await go(page, '/dashboard');
    check('agent: top menu back on the dashboard', await headerMenuShown(page));
    check('agent pages: no JS errors', errors.length === 0, errors.join(' | '));
    await ctx.close();
  }
  {
    const { ctx, page } = await session(browser, null);
    await go(page, '/hotels');
    check('guest: one menu on a service page', (await tabsShown(page)) === 1 && !(await headerMenuShown(page)));
    await ctx.close();
  }

  // ---- storefront: phone stepper + one menu ---------------------------------
  {
    const ctx = await browser.newContext(PHONE); const page = await ctx.newPage(); const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    await page.goto(`${SF}/index.html?preview=1&template=1#/`); await page.waitForTimeout(1500);
    await page.locator('form[data-search] button[type=submit]').first().click(); await page.waitForTimeout(1500);
    await page.locator('a,button').filter({ hasText: /^(Select|Book|Choose|View)/ }).filter({ visible: true }).first().click(); await page.waitForTimeout(1500);
    const m = page.locator('.ota-steps-m');
    check('storefront phone: compact step header', await m.isVisible() && /Step \d of 4/i.test(await m.innerText()), await m.innerText().catch(() => ''));
    check('storefront phone: squeezed pills hidden', !(await page.locator('.ota-steps').isVisible()));
    check('storefront phone: no JS errors', errors.length === 0, errors.join(' | '));
    await ctx.close();
  }
  {
    const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 } }); const page = await ctx.newPage();
    const sfErr = []; page.on('pageerror', e => sfErr.push(e.message)); page.on('console', m => m.type() === 'error' && sfErr.push(m.text()));
    for (const t of [1, 2, 3, 4, 5, 9, 10]) {
      sfErr.length = 0;
      await page.goto(`${SF}/index.html?preview=1&template=${t}#/`); await page.waitForSelector('.svc-switch', { state: 'attached', timeout: 15000 }).catch(() => {}); await page.waitForTimeout(500);
      const vis = await page.evaluate(() => { const v = s => [...document.querySelectorAll(s)].some(n => n.getClientRects().length && getComputedStyle(n).display !== 'none'); return { nav: v('.hdr .svc-nav') || v('.hdr .svc-tabs'), sw: v('.svc-switch') }; });
      check(`storefront template ${t}: one service menu on the search page`, vis.nav !== vis.sw, vis.nav !== vis.sw ? '' : JSON.stringify({ ...vis, url: page.url(), body: (await page.evaluate(() => document.body.innerText)).slice(0, 200), errors: sfErr.slice(0, 3) }));
    }
    await ctx.close();
  }

  await browser.close();
  require('fs').writeFileSync(`${OUT}/service_pages_results.json`, JSON.stringify(results, null, 1));
  const failed = results.filter(r => !r.ok).length;
  console.log(`\nSERVICE PAGES: ${results.length - failed}/${results.length} passed`);
  process.exit(failed ? 1 : 0);
})();
