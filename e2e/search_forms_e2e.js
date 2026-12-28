const { chromium } = require('playwright');
// Search forms (Dec 25, Saravanan's list): hotel rooms with adults, children and child ages;
// cab one way / round trip / multi-stop / airport with times; cruise and holiday adults,
// children and infants. Desktop and phone. Needs: fresh DB (reset_db.sh), the API on API_URL,
// the portal on FE_URL.
const fs = require('fs');
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
fs.mkdirSync(OUT + '/shots', { recursive: true });
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 400) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const settle = async p => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(600); };
const PHONE = { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 };
const lastBody = (posts, end) => { const p = posts.filter(x => x.url.split('?')[0].endsWith(end)).pop(); try { return p ? JSON.parse(p.body || '{}') : null; } catch { return null; } };

async function session(browser, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 }, ...opts });
  const page = await ctx.newPage(); const errors = []; const posts = []; const gets = [];
  page.on('pageerror', e => errors.push(e.message));
  await page.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    if (req.method() === 'POST') posts.push({ url: req.url(), body: req.postData() }); else gets.push(req.url());
    try { const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
  });
  return { ctx, page, errors, posts, gets };
}

(async () => {
  const browser = await chromium.launch();
  for (const [label, opts] of [['desktop', {}], ['phone', PHONE]]) {
    const { ctx, page, errors, posts, gets } = await session(browser, opts);

    // Hotels: room 1 = 2 adults + 1 child aged 6, room 2 = 2 adults.
    await page.goto(FE + '/hotels'); await settle(page);
    await page.click('[data-testid=hotel-rooms-open]');
    await page.click('[data-testid=hotel-room-0-children-plus]');
    check(`${label}: a new child waits for an age`, (await page.locator('[data-testid=hotel-rooms-done]').isDisabled()));
    await page.selectOption('[data-testid=hotel-room-0-age-0]', '6');
    await page.click('[data-testid=hotel-room-add]');
    await page.screenshot({ path: `${OUT}/shots/sf-${label}-hotel-rooms.png` });
    await page.click('[data-testid=hotel-rooms-done]');
    const trig = await page.locator('[data-testid=hotel-rooms-open]').innerText();
    check(`${label}: tile reads 2 rooms, 4 adults, 1 child`, /2 Rooms · 4 Adults · 1 Child/.test(trig), trig);
    await page.click('button[type=submit]:has-text("Search hotels")'); await settle(page);
    const hb = lastBody(posts, '/hotels/search');
    check(`${label}: hotel search sends rooms, guests and each child's age`, hb && hb.rooms === 2 && hb.guests === 5 && JSON.stringify(hb.room_occupancy) === JSON.stringify([{ adults: 2, children: 1, child_ages: [6] }, { adults: 2, children: 0, child_ages: [] }]), JSON.stringify(hb));

    // Cabs: round trip with times, then multi-stop.
    await page.goto(FE + '/cabs'); await settle(page);
    check(`${label}: cab card offers one way, round trip, multi-stop and airport`, (await page.locator('[data-testid=cab-trip] [data-testid^=trip-]').count()) === 4);
    await page.click('[data-testid=trip-round_trip]');
    await page.click('button[type=submit]:has-text("Search cabs")'); await settle(page);
    check(`${label}: a round trip without a return date asks for one`, /return date/i.test(await page.locator('main').innerText()));
    const travel = await page.inputValue('#cab-travel-date');
    await page.fill('#cab-pickup-time', '07:30');
    await page.evaluate(v => { const i = document.querySelector('#cab-return-date'); const set = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set; set.call(i, v); i.dispatchEvent(new Event('input', { bubbles: true })); i.dispatchEvent(new Event('change', { bubbles: true })); }, travel);
    await page.fill('#cab-return-time', '20:00');
    await page.screenshot({ path: `${OUT}/shots/sf-${label}-cab-round.png` });
    await page.click('button[type=submit]:has-text("Search cabs")'); await settle(page);
    const cb = lastBody(posts, '/cabs/search');
    check(`${label}: cab round trip sends pickup time, return date and time`, cb && cb.trip_type === 'round_trip' && cb.pickup_time === '07:30' && cb.return_date === travel && cb.return_time === '20:00', JSON.stringify(cb));
    check(`${label}: cab results say round trip`, /Round trip, back/.test(await page.locator('main').innerText()));
    await page.click('[data-testid=trip-multi_stop]');
    await page.fill('[data-testid=cab-stop] >> nth=0', 'Mahabalipuram');
    await page.click('[data-testid=cab-stop-add]'); await page.fill('[data-testid=cab-stop] >> nth=1', 'Auroville');
    await page.click('button[type=submit]:has-text("Search cabs")'); await settle(page);
    const mb = lastBody(posts, '/cabs/search');
    check(`${label}: multi-stop sends the stops in order`, mb && mb.trip_type === 'multi_stop' && JSON.stringify(mb.stops) === '["Mahabalipuram","Auroville"]', JSON.stringify(mb));

    // Cruises: adults, children, infants.
    await page.goto(FE + '/cruises'); await settle(page);
    await page.click('[data-testid=cruise-pax-open]');
    await page.click('[data-testid=cruise-pax-children-plus]'); await page.click('[data-testid=cruise-pax-infants-plus]');
    await page.screenshot({ path: `${OUT}/shots/sf-${label}-cruise-pax.png` });
    await page.locator('[data-testid=cruise-search] button[type=submit]').click(); await settle(page);
    const rb = lastBody(posts, '/cruises/search');
    check(`${label}: cruise search sends adults, children and infants`, rb && rb.adults === 2 && rb.children === 1 && rb.infants === 1 && rb.travellers === 4, JSON.stringify(rb));

    // Holidays: trip length and hotel stars narrow the list; travellers split.
    // On the server seo.php forwards /holidays to /packages (the test server serves files only),
    // so open the package list that visitors actually land on.
    await page.goto(FE + '/packages'); await settle(page);
    await page.waitForSelector('[data-testid=holiday-nights]', { timeout: 20000 }).catch(() => {});
    check(`${label}: holiday search has trip length, hotel and travellers`, (await page.locator('[data-testid=holiday-nights]').count()) && (await page.locator('[data-testid=holiday-stars]').count()) && (await page.locator('[data-testid=holiday-pax-open]').count()));
    await page.selectOption('[data-testid=holiday-nights]', '4-6'); await settle(page);
    check(`${label}: trip length goes to the package list`, gets.some(u => u.includes('/packages') && u.includes('nights=4-6')), gets.filter(u => u.includes('/packages')).slice(-2).join(' '));
    await page.screenshot({ path: `${OUT}/shots/sf-${label}-holidays.png` });

    const sw = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    check(`${label}: no sideways scroll`, sw <= 1, sw);
    check(`${label}: no page errors`, errors.length === 0, errors.join(' | '));
    await ctx.close();
  }
  await browser.close();
  fs.writeFileSync(OUT + '/search_forms_results.json', JSON.stringify(results, null, 2));
  const failed = results.filter(r => !r.ok).length;
  console.log(`\n${results.length - failed}/${results.length} passed`);
  process.exit(failed ? 1 : 0);
})();
