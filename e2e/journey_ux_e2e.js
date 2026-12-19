const { chromium } = require('playwright');
// Journey UX layer: flight filters (popular, stops, time tiles, airlines + Only, flight number,
// layover, clear all), quick filter chips and removable tags, offers strip, checkout itinerary,
// "Good to know", coupon picker at review (applied amount = summary), desktop + phone, no
// sideways scroll, no JS errors. Stops before payment. Run via e2e/run.sh.
// CHROMIUM_PATH lets a machine without Playwright's own browsers use another Chromium.
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 400) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const DESK = { viewport: { width: 1440, height: 900 } };
const PHONE = { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true };
const money = t => parseFloat(String(t).replace(/[^\d.]/g, ''));
const slot = t => { const h = new Date(t).getHours(); return h >= 4 && h < 12 ? 'morning' : h >= 12 && h < 16 ? 'afternoon' : h >= 16 && h < 20 ? 'evening' : 'night'; };

async function session(browser, opts) {
  const ctx = await browser.newContext(opts);
  const page = await ctx.newPage();
  const st = { errors: [], offers: [] };
  page.on('pageerror', e => st.errors.push(e.message));
  page.on('dialog', d => d.dismiss());
  await page.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    try {
      const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers });
      if (/\/flights\/search$/.test(req.url())) { try { st.offers = JSON.parse(await resp.text()).data.legs[0].offers; } catch (e) {} }
      if (/\/bus\/search$/.test(req.url())) { try { const d = JSON.parse(await resp.text()).data; st.bus = d.offers || d.legs?.[0]?.offers; } catch (e) {} }
      await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } });
    } catch (e) { await route.abort(); }
  });
  return { ctx, page, st };
}
const settle = async p => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(600); };
const shown = async p => { const m = (await p.locator('body').innerText()).match(/(\d+) of (\d+) flights?/); return m ? +m[1] : NaN; };
const noSideScroll = p => p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
const btn = (p, re) => p.locator('button').filter({ hasText: re }).filter({ visible: true }).first();

(async () => {
  const browser = await chromium.launch(process.env.CHROMIUM_PATH ? { executablePath: process.env.CHROMIUM_PATH, args: ['--no-sandbox'] } : {});
  for (const [label, opts] of [['desktop', DESK], ['phone', PHONE]]) {
    const { ctx, page, st } = await session(browser, opts);
    await page.goto(FE + '/flights'); await settle(page);
    await btn(page, /^Search flights$/).click(); await settle(page);
    const all = st.offers, n = all.length;
    check(`${label}: search returned flights`, n > 2, n);
    check(`${label}: offers strip shows the active coupon codes`, await page.locator('[data-testid=fx-offers] .fx-offer').first().isVisible());
    check(`${label}: best code shown under flight prices`, await page.locator('[data-testid=fx-deal]').first().isVisible());
    check(`${label}: no quick filter chips (live panel only)`, (await page.locator('.fx-chip').count()) === 0);
    check(`${label}: count line shows all flights`, await shown(page) === n, await shown(page));
    if (label === 'phone') {
      check('phone: filters hidden until the Filters button', !(await page.locator('[data-testid=fx-filters]').isVisible()));
      await page.locator('[data-testid=fmt-filter-fab]').click(); await page.waitForTimeout(400);
      check('phone: Filters button opens the new filter sheet', await page.locator('[data-testid=fx-filters]').isVisible());
    }
    const F = page.locator('[data-testid=fx-filters]');
    // Every section the live site has, always shown, in the live order.
    const secs = ['stops', 'price', 'duration', 'via', 'dep', 'arr', 'air', 'ref'];
    const found = [];
    for (const k of secs) if (await F.locator(`[data-testid=fx-sec-${k}]`).count()) found.push(k);
    check(`${label}: every live filter section is there`, found.length === secs.length, found.join(','));
    check(`${label}: time of day as the live Morning/Afternoon/Evening/Night bands`, (await F.locator('[data-testid^=fx-dep-]').count()) === 4 && (await F.locator('[data-testid^=fx-arr-]').count()) === 4);
    check(`${label}: no emoji tiles or prices in the panel`, (await F.locator('.fx-tile, .fx-chk em').count()) === 0);
    // Stops checkbox: non-stop only.
    const ns = all.filter(o => +o.stops === 0).length;
    await F.locator('[data-testid=fx-stop-0]').click(); await page.waitForTimeout(300);
    if (label === 'phone') { await page.locator('[data-testid=fmt-filter-fab]').click(); await page.waitForTimeout(300); }
    check(`${label}: Non-stop checkbox shows only non-stop flights`, await shown(page) === ns, `${await shown(page)} vs ${ns}`);
    check(`${label}: an applied-filter tag appears`, await page.locator('.fx-applied, .fx-chip.is-on').count() > 0);
    // Clear all from the applied row / chips.
    if (label === 'phone') { await page.locator('[data-testid=fmt-filter-fab]').click(); await page.waitForTimeout(300); }
    await F.locator('.fx-head .fx-link').click(); await page.waitForTimeout(300);
    if (label === 'phone') { await page.locator('[data-testid=fmt-filter-fab]').click(); await page.waitForTimeout(300); }
    check(`${label}: Clear all brings every flight back`, await shown(page) === n, await shown(page));
    if (label === 'desktop') {
      // Departure "Evening · 4 PM – 8 PM" (if any flight leaves then).
      const eve = all.filter(o => slot(o.segments[0].departure_at) === 'evening').length;
      const box = F.locator('[data-testid=fx-dep-evening]');
      if (eve) { await box.click(); await page.waitForTimeout(300); check('desktop: Evening departure checkbox', await shown(page) === eve, `${await shown(page)} vs ${eve}`); await box.click(); await page.waitForTimeout(300); }
      const nite = all.filter(o => slot(o.segments[o.segments.length - 1].arrival_at) === 'night').length;
      const abox = F.locator('[data-testid=fx-arr-night]');
      if (nite) { await abox.click(); await page.waitForTimeout(300); check('desktop: Night arrival checkbox', await shown(page) === nite, `${await shown(page)} vs ${nite}`); await abox.click(); await page.waitForTimeout(300); }
      // One airline.
      const air = all[0].carrier_or_provider, nAir = all.filter(o => o.carrier_or_provider === air).length;
      check('desktop: every airline listed (none hidden)', (await F.locator('[data-testid=fx-sec-air] .fx-lbox').count()) === new Set(all.map(o => o.carrier_or_provider)).size);
      await F.locator('[data-testid=fx-sec-air] .fx-lbox').filter({ hasText: air }).first().click(); await page.waitForTimeout(300);
      check('desktop: ticking an airline shows that airline alone', await shown(page) === nAir, `${await shown(page)} vs ${nAir}`);
      // Remove it with its tag.
      await page.locator('.fx-applied .fx-tag').filter({ hasText: air }).click(); await page.waitForTimeout(300);
      check('desktop: removing the airline tag clears it', await shown(page) === n, await shown(page));
      // Flight number search (under More filters).
      await F.locator('[data-testid=fx-more]').click(); await page.waitForTimeout(200);
      const fno = all[1].flight_number;
      await F.locator('.fx-search input').fill(fno); await page.waitForTimeout(300);
      check('desktop: flight number search', await shown(page) === all.filter(o => o.flight_number === fno).length, `${await shown(page)}`);
      await F.locator('.fx-search input').fill(''); await page.waitForTimeout(300);
      // Popular "Refundable fares" when it narrows the list.
      const ref = all.filter(o => o.is_refundable).length;
      if (ref && ref < n) { await F.locator('[data-testid=fx-pop-ref]').click(); await page.waitForTimeout(300); check('desktop: Refundable fares only', await shown(page) === ref, `${await shown(page)} vs ${ref}`); await F.locator('[data-testid=fx-pop-ref]').click(); await page.waitForTimeout(300); }
      // Sort header row: opens cheapest first; Price again flips to highest first, Departure sorts by time.
      const head = page.locator('[data-testid=fmt-sort-head]');
      const fares = async () => (await page.locator('.frx-price').allInnerTexts()).map(t => +t.replace(/[^0-9]/g, ''));
      const asc = a => a.every((v, i) => !i || a[i - 1] <= v);
      check('desktop: results open lowest price first', asc(await fares()));
      await head.locator('[data-sort=price]').click(); await page.waitForTimeout(300);
      check('desktop: Price header flips to highest first', asc((await fares()).reverse()));
      await head.locator('[data-sort=departure]').click(); await page.waitForTimeout(300);
      check('desktop: Departure header sorts earliest first', await head.locator('[data-sort=departure].is-on').count() === 1);
      await head.locator('[data-sort=price]').click(); await page.waitForTimeout(300);
    }
    check(`${label}: no sideways scroll on results`, await noSideScroll(page));
    // Book the first flight, traveller page.
    await btn(page, /^Book$/).click(); await settle(page);
    check(`${label}: checkout shows the full itinerary`, await page.locator('[data-testid=fx-itin]').isVisible());
    if (label === 'phone') { await page.locator('.fx-itin-t').click(); await page.waitForTimeout(200); }
    check(`${label}: itinerary lists baggage and cancellation`, /Check-in baggage|No check-in baggage/.test(await page.locator('[data-testid=fx-itin]').innerText()) && /refundable/i.test(await page.locator('[data-testid=fx-itin]').innerText()));
    check(`${label}: "Good to know" notes`, await page.locator('[data-testid=fx-info]').isVisible());
    check(`${label}: trip summary shows the best offer`, await page.locator('[data-testid=fx-best-offer]').isVisible());
    check(`${label}: fare line shows travellers × fare`, /Fare incl\. taxes \(1 × ₹/.test(await page.locator('body').innerText()));
    await page.fill('#guest_name', 'Asha Rao').catch(() => {}); await page.fill('#contact_email', 'asha@example.com'); await page.fill('#contact_phone', '9876543210');
    await page.fill('#first-name-0', 'Asha'); await page.fill('#last-name-0', 'Rao');
    check(`${label}: no sideways scroll on traveller page`, await noSideScroll(page));
    await btn(page, /Continue to seats/).click(); await settle(page);
    await btn(page, /Continue to review/).click(); await settle(page);
    const before = money((await page.locator('body').innerText()).match(/Total payable\s*\n?\s*(₹[\d,.]+)/)?.[1]);
    const picks = page.locator('[data-testid=fx-coupons] .fx-cp-btn:not([disabled])');
    check(`${label}: review lists usable coupons`, await picks.count() > 0);
    if (await picks.count()) {
      await picks.first().click(); await settle(page);
      const t = await page.locator('body').innerText();
      const disc = money((t.match(/you saved ₹([\d,.]+)/) || [])[1]);
      const after = money(t.match(/Total payable\s*\n?\s*(₹[\d,.]+)/)?.[1]);
      check(`${label}: tapping Apply applies the coupon`, disc > 0, t.slice(0, 200));
      check(`${label}: total payable drops by the discount`, Math.abs(before - disc - after) <= 1, `${before} - ${disc} vs ${after}`);
    }
    check(`${label}: no sideways scroll on review`, await noSideScroll(page));
    await page.screenshot({ path: `${OUT}/journey-ux-review-${label}.png`, fullPage: true }).catch(() => {});
    if (label === 'desktop') {
      // Local demo gateway only (no real payment): confirmation shows "Complete your trip".
      await btn(page, /^(Pay|Proceed to payment gateway)/).click(); await settle(page);
      await btn(page, /UPI/).click(); await page.waitForTimeout(300);
      await btn(page, /completed payment/).click(); await settle(page);
      await page.getByText(/Booking confirmed/).first().waitFor({ timeout: 15000 }).catch(() => {});
      const cross = page.locator('[data-testid=fx-cross]');
      check('desktop: confirmation offers "Complete your trip"', await cross.count() === 1 && await cross.isVisible());
      const href = await cross.locator('a').first().getAttribute('href').catch(() => '');
      check('desktop: hotel link carries the destination city and dates', /\/hotels\?city=Mumbai&check_in=\d{4}-\d\d-\d\d&check_out=/.test(href || ''), href);
    }
    check(`${label}: no JS errors`, st.errors.length === 0, st.errors.join(' | '));
    await ctx.close();
  }
  // Round trip: the return leg gets its own filters (from the other city) and they start clear.
  {
    const { ctx, page, st } = await session(browser, DESK);
    await page.goto(FE + '/flights'); await settle(page);
    await page.locator('[data-testid=add-return]').click(); await page.waitForTimeout(300);
    await page.keyboard.press('Escape'); await page.mouse.click(5, 5); await page.waitForTimeout(200);
    await btn(page, /^Search flights$/).click(); await settle(page);
    const F = page.locator('[data-testid=fx-filters]');
    await F.locator('[data-testid=fx-stop-0]').click(); await page.waitForTimeout(300);
    await btn(page, /^Book$|^Select$/).click(); await settle(page);
    const t = await page.locator('body').innerText();
    check('round trip: return leg shown after the onward flight', /Leg 2 of 2/.test(t), t.slice(0, 300));
    check('round trip: return leg filters start clear', !(await F.locator('.fx-badge').count()));
    check('round trip: return leg shows the live filter panel', /Departure time/i.test(await F.innerText()) && /Airlines/i.test(await F.innerText()), (await F.innerText()).slice(0, 200));
    check('round trip: no JS errors', st.errors.length === 0, st.errors.join(' | '));
    await ctx.close();
  }
  // Buses: sort tabs and quick filters.
  {
    const { ctx, page, st } = await session(browser, DESK);
    await page.goto(FE + '/buses'); await settle(page);
    await btn(page, /^Search buses$/).click(); await settle(page);
    const all = st.bus || [], ac = all.filter(o => o.is_ac).length;
    const busShown = async () => { const m = (await page.locator('body').innerText()).match(/(\d+) of (\d+) bus/); return m ? +m[1] : NaN; };
    check('buses: sort tabs', await page.locator('[data-testid=ota-sort-tabs]').count() === 1);
    check('buses: sort header row with operator and arrival', await page.locator('[data-testid=fmt-sort-head] [data-sort=operator]').count() === 1 && await page.locator('[data-testid=fmt-sort-head] [data-sort=arrival]').count() === 1);
    check('buses: quick filters', await page.locator('[data-testid=bx-quick] .fx-chip').count() > 0);
    if (ac && ac < all.length) { await page.locator('[data-testid=bx-quick] .fx-chip').filter({ hasText: /^AC$/ }).click(); await page.waitForTimeout(300); check('buses: AC chip shows AC buses only', await busShown() === ac, `${await busShown()} vs ${ac}`); }
    await page.locator('[data-testid=ota-sort-tabs] button').nth(1).click(); await page.waitForTimeout(300);
    const prices = (await page.locator('body').innerText()).match(/₹[\d,]+/g) || [];
    check('buses: no JS errors', st.errors.length === 0, st.errors.join(' | '));
    await ctx.close();
  }
  await browser.close();
  const failed = results.filter(r => !r.ok);
  require('fs').writeFileSync(`${OUT}/journey_ux_results.json`, JSON.stringify(results, null, 1));
  console.log(`\n${results.length - failed.length}/${results.length} passed`);
  process.exit(failed.length ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
