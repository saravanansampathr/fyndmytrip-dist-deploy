const { chromium } = require('playwright');
// Hotels like a top OTA: one card per hotel, list / 3 / 4 columns, filters and
// sort, the property page (gallery, lightbox, rooms and rates, amenities,
// inclusions, policies, do's and don'ts, location, reviews, similar stays),
// shareable property links, the checkout summary, and a paid booking whose
// charge equals the price shown. Desktop + phone. Run via e2e/run.sh.
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 400) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const PHONE = { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true };
const day = n => { const d = new Date(); d.setDate(d.getDate() + n); return d.toISOString().slice(0, 10); };
const IN = day(12), OUTD = day(15);
const SEARCH = `/hotels?city=Goa&check_in=${IN}&check_out=${OUTD}&rooms=1&guests=2`;
const money = t => parseFloat(String(t).replace(/[^\d.]/g, ''));

async function session(browser, email, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, ...opts });
  const page = await ctx.newPage();
  const errors = [], searches = [];
  page.on('pageerror', e => errors.push(e.message));
  await page.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    try {
      const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers });
      if (/\/hotels\/search$/.test(req.url())) { try { searches.push(JSON.parse(await resp.text()).data); } catch (e) {} }
      await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } });
    } catch (e) { await route.abort(); }
  });
  if (email) {
    await page.goto(FE + '/login'); await page.fill('input[type=email]', email); await page.fill('input[type=password]', 'password');
    await Promise.all([page.waitForLoadState('networkidle'), page.click('button[type=submit]')]); await page.waitForTimeout(700);
  }
  return { ctx, page, errors, searches };
}
const settle = async p => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(700); };
const cards = p => p.locator('[data-testid=fhx-card]');
const noSideScroll = p => p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
const cols = p => p.evaluate(() => { const c = [...document.querySelectorAll('.fhx-results [data-testid=fhx-card], [data-testid=fhx-results] [data-testid=fhx-card]')].filter(e => e.offsetParent); return new Set(c.slice(0, 6).map(e => Math.round(e.getBoundingClientRect().top))).size && new Set(c.filter(e => Math.round(e.getBoundingClientRect().top) === Math.round(c[0].getBoundingClientRect().top)).map(e => e.getBoundingClientRect().left)).size; });
const prices = p => p.locator('[data-testid=fhx-card] .fhx-pn strong').allInnerTexts().then(a => a.map(money));

(async () => {
  const browser = await chromium.launch();

  // ---- desktop, guest -------------------------------------------------------
  {
    const { ctx, page, errors, searches } = await session(browser, null);
    await page.goto(FE + SEARCH); await settle(page); await page.waitForTimeout(800);
    const data = searches.at(-1) || {};
    const props = Object.keys(data.properties || {});
    check('API: properties block with content for every hotel', props.length > 0 && (data.offers || []).every(o => props.includes(o.property_key) && o.room && o.room.inclusions?.length), props.join(','));
    const pc = data.properties?.[props[0]] || {};
    check('API: property has amenities, policies, do\'s and don\'ts, check-in/out times, images', pc.amenities?.length > 3 && pc.house_rules?.length && pc.dos?.length && pc.donts?.length && /^\d\d:\d\d$/.test(pc.check_in_time) && pc.images?.length > 0, JSON.stringify(pc).slice(0, 300));
    check('API: one property block per hotel, not per room', props.length < (data.offers || []).length, `${props.length} hotels / ${(data.offers || []).length} rates`);
    check('results: one card per hotel', await cards(page).count() === props.length, `${await cards(page).count()} vs ${props.length}`);
    check('results: heading names the city and stay', /properties? in Goa/.test(await page.locator('.fhx-head h2').innerText()) && /3 nights/.test(await page.locator('.fhx-head p').innerText()));
    const imgs = await page.evaluate(() => [...document.querySelectorAll('[data-testid=fhx-card] img')].map(i => i.complete && i.naturalWidth > 0));
    check('results: every card picture loads', imgs.length > 0 && imgs.every(Boolean), JSON.stringify(imgs));
    check('results: list view by default (photo | details | price)', await page.locator('.fhx-cards.is-list').count() === 1 && await cols(page) === 1);
    await page.locator('.fhx-viewtog button[title="3 columns"]').click(); await page.waitForTimeout(300);
    check('results: 3 columns', await cols(page) === 3, await cols(page));
    await page.locator('.fhx-viewtog button[title="4 columns"]').click(); await page.waitForTimeout(300);
    check('results: 4 columns', await cols(page) === 4, await cols(page));
    await page.reload(); await settle(page); await page.waitForTimeout(600);
    check('results: column choice remembered', await page.locator('.fhx-cards.is-g4').count() === 1);
    await page.locator('.fhx-viewtog button[title="List"]').click(); await page.waitForTimeout(300);
    check('results: no sideways scroll', await noSideScroll(page));

    // sort
    await page.locator('.fhx-sortbar button', { hasText: 'Price: low to high' }).click(); await page.waitForTimeout(300);
    let pr = await prices(page);
    check('sort: price low to high', pr.length > 1 && pr.every((v, i) => !i || v >= pr[i - 1]), pr.join(','));
    await page.locator('.fhx-sortbar button', { hasText: 'Price: high to low' }).click(); await page.waitForTimeout(300);
    pr = await prices(page);
    check('sort: price high to low', pr.every((v, i) => !i || v <= pr[i - 1]), pr.join(','));
    await page.locator('.fhx-sortbar button', { hasText: 'Star rating' }).click(); await page.waitForTimeout(300);
    const stars = await page.locator('[data-testid=fhx-card] .fhx-card-title .fhx-stars').allInnerTexts();
    check('sort: star rating highest first', stars.every((v, i) => !i || v.length <= stars[i - 1].length), stars.join(','));

    // filters
    const total = await cards(page).count();
    const five = props.filter(k => data.properties[k].star_rating === 5).length;
    await page.locator('.fhx-side .fhx-check', { hasText: /^5 stars/ }).locator('input').check(); await page.waitForTimeout(300);
    check('filter: 5 stars', await cards(page).count() === five, `${await cards(page).count()} vs ${five}`);
    await page.locator('.fhx-fhead button', { hasText: 'Clear all' }).click(); await page.waitForTimeout(300);
    check('filter: clear all brings every hotel back', await cards(page).count() === total);
    await page.locator('.fhx-quick button', { hasText: 'Free cancellation' }).click(); await page.waitForTimeout(300);
    const freeHotels = new Set(data.offers.filter(o => o.is_refundable).map(o => o.property_key)).size;
    check('quick filter: free cancellation (and the card shows a free-cancellation rate)', await cards(page).count() === freeHotels && (await page.locator('[data-testid=fhx-card] .fhx-rate').allInnerTexts()).every(t => /Free cancellation/.test(t)), `${await cards(page).count()} vs ${freeHotels}`);
    await page.locator('.fhx-quick button', { hasText: 'Free cancellation' }).click(); await page.waitForTimeout(200);
    await page.locator('.fhx-side .fhx-check', { hasText: /Swimming pool/ }).locator('input').check(); await page.waitForTimeout(300);
    const poolHotels = props.filter(k => data.properties[k].amenities.some(a => a.code === 'pool')).length;
    check('filter: amenity (swimming pool)', await cards(page).count() === poolHotels, `${await cards(page).count()} vs ${poolHotels}`);
    await page.locator('.fhx-fhead button', { hasText: 'Clear all' }).click(); await page.waitForTimeout(200);
    const typeName = data.properties[props[0]].property_type;
    await page.locator('.fhx-side .fhx-check', { hasText: new RegExp('^' + typeName) }).first().locator('input').check(); await page.waitForTimeout(300);
    check('filter: property type', await cards(page).count() === props.filter(k => data.properties[k].property_type === typeName).length);
    await page.locator('.fhx-fhead button', { hasText: 'Clear all' }).click(); await page.waitForTimeout(200);
    await page.fill('.fhx-side .fhx-q', data.properties[props[0]].name.slice(0, 6)); await page.waitForTimeout(300);
    check('filter: search by hotel name', await cards(page).count() >= 1 && await cards(page).count() < total);
    await page.locator('.fhx-fhead button', { hasText: 'Clear all' }).click(); await page.waitForTimeout(200);

    // property page
    const first = cards(page).first(), key = await first.getAttribute('data-key'), name = await first.locator('h3').innerText();
    await first.locator('[data-testid=fhx-view]').click(); await settle(page);
    check('property: opens on its own link', new URL(page.url()).searchParams.get('hotel') === key && await page.locator('[data-testid=fhx-detail]').count() === 1, page.url());
    check('property: name, address and type', (await page.locator('.fhx-dh h1').innerText()).includes(name) && /📍/.test(await page.locator('.fhx-dh').innerText()));
    check('property: gallery with "view all photos"', await page.locator('[data-testid=fhx-gallery] .fhx-gi').count() >= 3 && /View all \d+ photos/.test(await page.locator('.fhx-gall').innerText()));
    for (const id of ['overview', 'rooms', 'amenities', 'policies', 'location', 'reviews']) check(`property: ${id} section`, await page.locator('#fhx-' + id).count() === 1);
    const dt = await page.locator('[data-testid=fhx-detail]').innerText();
    check('property: check-in and check-out times', /Check-in[\s\S]*\d+:\d\d (AM|PM)/i.test(dt) && /Check-out[\s\S]*\d+:\d\d (AM|PM)/i.test(dt));
    check('property: included / not included', /Included/.test(dt) && /Not included/.test(dt));
    check('property: do\'s and don\'ts', /Do's/.test(dt) && /Don'ts/.test(dt));
    check('property: house rules and cancellation', /House rules/.test(dt) && /Cancellation/.test(dt) && /photo ID/.test(dt));
    check('property: room facts (size, bed, guests)', /sq ft/.test(dt) && /bed/i.test(dt) && /Up to \d adults/.test(dt));
    check('property: amenities grouped', await page.locator('#fhx-amenities .fhx-amg h3').count() >= 3);
    check('property: similar stays', await page.locator('.fhx-sim [data-testid=fhx-card]').count() >= 1);
    const offers = data.offers.filter(o => o.property_key === key);
    check('property: every rate of the hotel is listed', await page.locator('[data-testid=fhx-rate]').count() === offers.length, `${await page.locator('[data-testid=fhx-rate]').count()} vs ${offers.length}`);
    // lightbox
    await page.locator('.fhx-gall').click(); await page.waitForTimeout(300);
    check('lightbox: opens', await page.locator('[data-testid=fhx-lightbox]').count() === 1);
    const cap1 = await page.locator('.fhx-lb figcaption').innerText();
    await page.keyboard.press('ArrowRight'); await page.waitForTimeout(200);
    check('lightbox: next photo with the arrow key', (await page.locator('.fhx-lb figcaption').innerText()) !== cap1);
    await page.keyboard.press('Escape'); await page.waitForTimeout(200);
    check('lightbox: Escape closes', await page.locator('[data-testid=fhx-lightbox]').count() === 0);
    // choose another rate -> side box follows
    const rates = page.locator('[data-testid=fhx-rate]');
    if (await rates.count() > 1) {
      await rates.nth(1).locator('input[type=radio]').check(); await page.waitForTimeout(200);
      const want = money(await rates.nth(1).locator('.fhx-rate-p small').nth(1).innerText());
      check('book box follows the chosen rate', money(await page.locator('[data-testid=fhx-bookbox] .is-total dd').innerText()) === want);
    }
    // refresh keeps the hotel open; back returns to the list
    await page.reload(); await settle(page); await page.waitForTimeout(800);
    check('property link survives a refresh', await page.locator('[data-testid=fhx-detail]').count() === 1 && (await page.locator('.fhx-dh h1').innerText()).includes(name));
    await page.goBack(); await settle(page);
    check('browser back returns to the results', await page.locator('[data-testid=fhx-results]').count() === 1 && await cards(page).count() === total);
    await page.goForward(); await settle(page);
    // book the cheapest rate
    const cheapest = offers.sort((a, b) => a.gross_amount - b.gross_amount)[0];
    await page.locator('[data-testid=fhx-book]').first().click(); await settle(page);
    const sum = page.locator('[data-testid=fhx-summary]');
    check('checkout: summary with the hotel, room and photo', await sum.count() === 1 && (await sum.innerText()).includes(name) && (await sum.innerText()).includes(cheapest.fare_basis) && await sum.locator('img').count() === 1);
    check('checkout: dates with check-in / check-out times', /From \d+:\d\d (AM|PM)/.test(await sum.innerText()) && /Until \d+:\d\d (AM|PM)/.test(await sum.innerText()));
    check('checkout: total equals the price on the hotel page', money(await sum.locator('.fhx-sum-price strong').innerText()) === Math.round(+cheapest.gross_amount), `${await sum.locator('.fhx-sum-price strong').innerText()} vs ${cheapest.gross_amount}`);
    await sum.locator('summary').click();
    check('checkout: inclusions, cancellation and rules on request', /Included/.test(await sum.innerText()) && /cancell|refund/i.test(await sum.innerText()));
    await page.locator('button', { hasText: 'Back to hotel' }).click(); await settle(page); await page.waitForTimeout(600);
    check('checkout: "Back to hotel" returns to the same hotel and search', await page.locator('[data-testid=fhx-detail]').count() === 1 && new URL(page.url()).searchParams.get('hotel') === key && new URL(page.url()).searchParams.get('check_in') === IN);
    check('desktop guest: no script errors', errors.length === 0, errors.join(' | '));
    await page.screenshot({ path: `${OUT}/hotel_ux_detail_desktop.png` });
    await ctx.close();
  }

  // ---- signed-in customer: full booking, charged = shown -----------------------
  {
    const { ctx, page, errors, searches } = await session(browser, 'customer@fyndmytrip.com');
    await page.goto(FE + SEARCH); await settle(page); await page.waitForTimeout(800);
    await cards(page).first().locator('[data-testid=fhx-view]').click(); await settle(page);
    const shown = money(await page.locator('[data-testid=fhx-bookbox] .is-total dd').innerText());
    await page.locator('[data-testid=fhx-sidebook]').click(); await settle(page);
    await page.fill('#contact_email', 'customer@fyndmytrip.com').catch(() => {});
    const ph = page.locator('#contact_phone'); if (await ph.count()) await ph.fill('9876543210');
    await page.fill('#guest-name-0', 'Asha Rao'); await page.fill('#guest-age-0', '34');
    await page.fill('#guest-name-1', 'Ravi Rao'); await page.fill('#guest-age-1', '36');
    await page.locator('button', { hasText: /^Continue to review$/ }).click(); await settle(page);
    const t = await page.locator('body').innerText();
    check('customer: room held, review & pay step', /Review & pay/.test(t) && /How would you like to pay/.test(t), t.slice(0, 300));
    const payable = money((t.match(/Total payable\s*₹\s*([\d,]+(\.\d+)?)/) || [])[1]);
    check('customer: payable equals the price on the hotel page', Math.round(payable) === shown, `${payable} vs ${shown}`);
    const payBtn = page.locator('button').filter({ hasText: /^(Pay|Confirm)/ }).filter({ visible: true }).first();
    if (await payBtn.count()) { await payBtn.click(); await settle(page); await page.waitForTimeout(800); }
    check('customer: booking confirmed', /Booking confirmed|confirmed/i.test(await page.locator('body').innerText()));
    check('customer: no script errors', errors.length === 0, errors.join(' | '));
    await ctx.close();
  }

  // ---- phone ---------------------------------------------------------------------
  {
    const { ctx, page, errors } = await session(browser, null, PHONE);
    await page.goto(FE + SEARCH); await settle(page); await page.waitForTimeout(800);
    check('phone: cards in one column', await cards(page).count() > 0 && await cols(page) === 1);
    check('phone: no sideways scroll on results', await noSideScroll(page));
    const inView = () => page.evaluate(() => { const r = document.querySelector('.fhx-side').getBoundingClientRect(); return r.top < window.innerHeight - 10; });
    check('phone: filter sheet hidden until asked', !(await inView()));
    await page.locator('.fhx-filterbtn').click(); await page.waitForTimeout(400);
    check('phone: Filters button opens the sheet', await inView());
    await page.locator('.fhx-side .fhx-check', { hasText: /^5 stars/ }).locator('input').check(); await page.waitForTimeout(200);
    await page.locator('.fhx-sheet-foot .fhx-btn', { hasText: /^Show/ }).click(); await page.waitForTimeout(400);
    check('phone: sheet closes and shows the filtered hotels', !(await inView()) && /1/.test(await page.locator('.fhx-filterbtn b').innerText()));
    await page.locator('.fhx-sheet-foot .fhx-btn', { hasText: 'Clear all' }).click({ force: true }).catch(() => {});
    await cards(page).first().locator('[data-testid=fhx-view]').click(); await settle(page);
    check('phone: property page with sticky Book bar', await page.locator('[data-testid=fhx-mbook]').isVisible());
    check('phone: no sideways scroll on the property page', await noSideScroll(page));
    await page.screenshot({ path: `${OUT}/hotel_ux_detail_phone.png` });
    await page.locator('[data-testid=fhx-mbook]').click(); await settle(page);
    check('phone: checkout summary', await page.locator('[data-testid=fhx-summary]').isVisible());
    check('phone: no sideways scroll on checkout', await noSideScroll(page));
    check('phone: no script errors', errors.length === 0, errors.join(' | '));
    await ctx.close();
  }

  await browser.close();
  require('fs').writeFileSync(`${OUT}/hotel_ux_results.json`, JSON.stringify(results, null, 2));
  const failed = results.filter(r => !r.ok);
  console.log(`\n${results.length - failed.length}/${results.length} passed`);
  process.exit(failed.length ? 1 : 0);
})();
