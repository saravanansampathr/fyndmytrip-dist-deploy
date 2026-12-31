const { completeSearch } = require('./search_helpers');
// End-to-end checks of the results Sort and Filter sheets against a local
// API (see README): every sort really orders the cards, and every filter
// really leaves only matching cards, for flights, hotels, buses and the rest.
//   APP_URL=http://127.0.0.1:8040 node e2e/filters_e2e.js
const { chromium, devices } = require('playwright');

const APP = process.env.APP_URL || 'http://127.0.0.1:8040';
const tid = (id) => `[data-testid="${id}"]`;
const num = (s) => Number(String(s).replace(/[^0-9.]/g, ''));
const results = [];

async function check(name, fn) {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ ...devices['Pixel 7'], deviceScaleFactor: 1, locale: 'en-IN', timezoneId: 'Asia/Kolkata' });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));
  try {
    const info = await fn(page);
    if (errors.length) throw new Error('page errors: ' + errors.join(' | '));
    results.push({ name, ok: true }); console.log('PASS', name, info ? JSON.stringify(info) : '');
  } catch (e) {
    await page.screenshot({ path: `/tmp/filters-fail-${name.replace(/\W+/g, '-')}.png` }).catch(() => {});
    results.push({ name, ok: false }); console.log('FAIL', name, e.message);
  }
  await browser.close();
}

async function results_(page, svc) {
  await page.goto(APP + '/');
  await page.locator(tid('svc-' + svc)).click({ timeout: 30000 });
  await completeSearch(page);
}
/** Every card's text, as rendered (FlatList on the web renders the whole short list). */
const cards = (page) => page.locator(tid('result-card')).allInnerTexts();
const prices = async (page) => (await page.locator(tid('card-price')).allInnerTexts()).map(num);
const deps = async (page) => (await cards(page)).map((t) => (t.match(/\b\d{2}:\d{2}\b/) || [''])[0]);
const durs = async (page) => (await cards(page)).map((t) => { const m = t.match(/(\d+)h (\d+)m/); return m ? +m[1] * 60 + +m[2] : 0; });
const count = async (page) => (await page.locator(tid('result-count')).innerText()).trim();
const sorted = (a, desc) => a.every((v, i) => !i || (desc ? a[i - 1] >= v : a[i - 1] <= v));
const sortBy = async (page, k) => { await page.locator(tid('sort-btn')).click(); await page.locator(tid('sort-' + k)).click(); await page.waitForTimeout(250); };
const openFilters = async (page) => { await page.locator(tid('quick-all')).click(); await page.locator(tid('filter-sheet')).waitFor(); await page.waitForTimeout(700); /* slide-up animation */ };
const apply = async (page) => { await page.locator(tid('filter-apply')).click(); await page.waitForTimeout(300); };
const clearAll = async (page) => { await page.locator(tid('clear-filters')).click(); await page.waitForTimeout(250); };

(async () => {
  await check('flight sorts: cheapest, highest, fastest, earliest, latest, best tab', async (page) => {
    await results_(page, 'flight');
    await sortBy(page, 'price'); if (!sorted(await prices(page))) throw new Error('cheapest not ascending ' + await prices(page));
    await sortBy(page, 'price-desc'); if (!sorted(await prices(page), true)) throw new Error('highest not descending');
    await sortBy(page, 'fast'); if (!sorted(await durs(page))) throw new Error('fastest not ascending ' + await durs(page));
    await sortBy(page, 'early'); if (!sorted(await deps(page))) throw new Error('earliest not ascending ' + await deps(page));
    await sortBy(page, 'late'); if (!sorted(await deps(page), true)) throw new Error('latest not descending');
    await page.locator(tid('tab-price')).click(); if (!sorted(await prices(page))) throw new Error('cheapest tab');
    await page.locator(tid('tab-best')).click();
    const first = (await cards(page))[0]; if (!/Best/.test(first)) throw new Error('best tab: first card has no Best badge');
    return { n: (await cards(page)).length };
  });

  await check('flight nearby airports: departing and arriving airport filters, layover time', async (page) => {
    await page.goto(APP + '/');
    await page.locator(tid('svc-flight')).click({ timeout: 30000 });
    await page.locator(tid('f-pax')).click(); await page.locator(tid('f-nearby-yes')).click(); await page.locator(tid('pax-done')).click();
    if (!/Nearby airports/.test(await page.locator(tid('f-pax')).innerText())) throw new Error('summary does not say nearby airports');
    await page.locator(tid('search-btn')).click({ timeout: 15000 });
    await page.locator(tid('result-card')).first().waitFor({ timeout: 30000 });
    const total = (await cards(page)).length;
    await openFilters(page);
    const t = await page.locator(tid('filter-sheet')).innerText();
    for (const w of ['Departing airport', 'Arriving airport', 'Layover time']) if (!t.includes(w)) throw new Error('missing ' + w);
    return { total };
  });

  await check('flight filters: non-stop, airline, slot, price, baggage, clear', async (page) => {
    await results_(page, 'flight');
    const total = parseInt(await count(page), 10); // from "11 flights found": the list may render fewer cards until scrolled
    await page.locator(tid('quick-nonstop')).click();
    let c = await cards(page); if (!c.length || c.some((t) => !/Non-stop/.test(t)) || c.length >= total) throw new Error('quick non-stop ' + c.length + '/' + total);
    if (!/of/.test(await count(page))) throw new Error('count should say "x of y": ' + await count(page));
    await clearAll(page); { const label = await count(page); if (/ of /.test(label) || !label.startsWith(String(total) + ' ')) throw new Error(`clear filters: "${label}", ${total} before`); }
    // airline
    await openFilters(page);
    const name = (await page.locator(tid('filter-name')).first().innerText()).split('\n').find((l) => l.includes('(')).split('(')[0].trim();
    await page.locator(tid('filter-name')).first().click(); await apply(page);
    c = await cards(page); if (!c.length || c.some((t) => !t.includes(name))) throw new Error('airline ' + name);
    await clearAll(page);
    // morning departures
    await openFilters(page); await page.locator(tid('slot-morning')).click(); await apply(page);
    const d = await deps(page); if (!d.length || d.some((t) => +t.slice(0, 2) < 6 || +t.slice(0, 2) >= 12)) throw new Error('morning slot ' + d);
    await clearAll(page);
    // 25 kg baggage
    await openFilters(page);
    const bag = page.locator(tid('fc-bag-25'));
    if (await bag.count()) { await bag.click(); await apply(page); c = await cards(page); if (c.some((t) => !/25 kg/.test(t))) throw new Error('baggage'); await clearAll(page); }
    // price: drag the max thumb most of the way left
    await openFilters(page);
    const box = await page.locator(tid('price-slider')).boundingBox();
    await page.mouse.move(box.x + box.width - 14, box.y + box.height / 2); await page.mouse.down();
    await page.mouse.move(box.x + box.width * 0.35, box.y + box.height / 2, { steps: 8 }); await page.mouse.up();
    const hi = num(await page.locator(tid('price-high')).innerText());
    await apply(page);
    const p = await prices(page); if (!p.length || p.some((v) => v > hi + 1) || p.length >= total) throw new Error(`price <= ${hi}: ${p}`);
    return { airline: name, maxPrice: hi, left: p.length, total };
  });

  await check('hotel: star rating, meals, free cancellation, star sort', async (page) => {
    await results_(page, 'hotel');
    await openFilters(page); await page.locator(tid('fc-star-5')).click(); await apply(page);
    let c = await cards(page); if (!c.length || c.some((t) => (t.match(/★/g) || []).length !== 5)) throw new Error('5 star');
    await clearAll(page);
    await page.locator(tid('quick-refundable')).click();
    c = await cards(page); if (!c.length || c.some((t) => !/Free cancellation/.test(t))) throw new Error('free cancellation');
    await clearAll(page);
    // The test hotels' meal plans change with the date (not every hotel runs
    // every room type), so pick whichever meal chip is there.
    // When every hotel shown has the same meal plan the Meals group has no
    // choice to offer; then there is nothing to filter.
    await openFilters(page);
    const chips = page.locator('[data-testid^="fc-meal-"]');
    let mealLabel = '';
    if (await chips.count() > 1) {
      const chip = chips.first();
      mealLabel = (await chip.getAttribute('data-testid')).replace('fc-meal-', '');
      await chip.click(); await apply(page);
      const want = mealLabel === 'Room only' ? /Room Only/i : new RegExp(mealLabel.split(' ')[0], 'i');
      c = await cards(page); if (!c.length || c.some((t) => !want.test(t))) throw new Error('meal ' + mealLabel);
      await clearAll(page);
    } else { await apply(page); }
    await sortBy(page, 'stars');
    const stars = (await page.locator(tid('result-card')).evaluateAll((els) => els.map((e) => (e.querySelector('[aria-label$=" star"]') || {}).getAttribute?.('aria-label') || '')));
    const s = stars.map((x) => parseInt(x, 10) || 0); if (!sorted(s, true)) throw new Error('star sort ' + s);
    return { stars: s };
  });

  await check('bus: AC, sleeper, seat type, operator, evening', async (page) => {
    await results_(page, 'bus');
    await page.locator(tid('quick-ac')).click();
    let c = await cards(page); if (!c.length || c.some((t) => /Non-AC/.test(t))) throw new Error('AC');
    await page.locator(tid('quick-sleeper')).click();
    c = await cards(page); if (!c.length || c.some((t) => !/Sleeper/.test(t) || /Non-AC/.test(t))) throw new Error('AC + sleeper');
    await clearAll(page);
    await openFilters(page); await page.locator(tid('fc-seat-seater')).click(); await apply(page);
    c = await cards(page); if (!c.length || c.some((t) => !/Seater/.test(t))) throw new Error('seater');
    await clearAll(page);
    await sortBy(page, 'fast'); if (!sorted(await durs(page))) throw new Error('bus fastest');
    return { seater: c.length };
  });

  for (const svc of ['cab', 'holiday', 'cruise', 'activity', 'insurance', 'visa']) {
    await check(`${svc}: sheets open, cheapest sort, first chip filter`, async (page) => {
      await results_(page, svc);
      await sortBy(page, 'price'); if (!sorted(await prices(page))) throw new Error('cheapest ' + await prices(page));
      await openFilters(page);
      const chip = page.locator('[data-testid^="fc-"]').first();
      if (await chip.count()) {
        const before = (await cards(page)).length;
        await chip.click(); await apply(page);
        const after = (await cards(page)).length;
        if (!after || after > before) throw new Error(`chip filter ${before} -> ${after}`);
        return { before, after };
      }
      await apply(page);
      return {};
    });
  }

  const bad = results.filter((r) => !r.ok);
  console.log(`${results.length - bad.length}/${results.length} passed`);
  process.exit(bad.length ? 1 : 0);
})();
