const { chromium } = require('playwright');
// Search UX (Dec 2026): bus One way / Round trip, "+ Add return", our calendar
// for every travel date (desktop two months, phone bottom sheet, chips, range,
// keyboard), a full bus round trip (onward ticket, then the return ticket), the
// flight "+ Add return", hotel check-in -> check-out, insurance end date, the
// Search button text centred, the sticky service bar on desktop + phone, and
// birth / passport dates left alone. Run via e2e/run.sh (fresh DB).
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
const SHOTS = process.env.SHOTS_DIR || '';
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 400) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const PHONE = { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 };
const DESK = { viewport: { width: 1440, height: 900 }, deviceScaleFactor: 2 };
const SERVICES = [['/flights', /^Search flights$/], ['/hotels', /^Search hotels$/], ['/buses', /^Search buses$/], ['/cabs', /^Search cabs$/], ['/cruises', /^Search cruises$/], ['/activities', /^Search activities$/], ['/insurance', /^Search plans$/]];
const iso = n => { const d = new Date(); d.setDate(d.getDate() + n); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; };

async function session(browser, email, opts = DESK) {
  const ctx = await browser.newContext(opts);
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  page.on('dialog', d => d.accept());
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
const settle = async p => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(500); };
const go = async (p, path) => { await p.goto(FE + path); await settle(p); };
const btn = async (p, re) => { await p.locator('button').filter({ hasText: re }).filter({ visible: true }).first().click(); await settle(p); };
const cal = p => p.locator('[data-testid=fsx-cal]');
const shot = async (p, name) => { if (SHOTS) await p.screenshot({ path: `${SHOTS}/${name}.png` }); };
const noSideScroll = p => p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
// text of the Search button sits in its vertical middle
const ctaCentred = p => p.evaluate(() => { const b = [...document.querySelectorAll('.fpu-cta')].find(x => x.offsetParent); if (!b) return 'no button'; const r = b.getBoundingClientRect(); const rg = document.createRange(); rg.selectNodeContents(b); const t = rg.getBoundingClientRect(); return Math.abs((t.top + t.bottom) / 2 - (r.top + r.bottom) / 2) <= 2 ? true : `${t.top}-${t.bottom} in ${r.top}-${r.bottom}`; });

async function payWallet(p) {
  await p.locator('button').filter({ hasText: /^(Pay|Proceed to payment gateway)/ }).filter({ visible: true }).first().click();
  await p.getByText(/Booking confirmed/).first().waitFor({ timeout: 15000 }).catch(() => {});
  await settle(p);
  return /Booking confirmed/.test(await p.locator('body').innerText());
}
async function busSeatsAndPay(p, name) {
  await btn(p, /^View seats$/);
  const seat = p.locator('button[title^="Seat "]:not([disabled])').first(); await seat.click(); await p.waitForTimeout(300);
  await btn(p, /Continue to passenger details/);
  await p.fill('#contact_email', 'e2e@example.com').catch(() => {}); await p.fill('#contact_phone', '9876543210').catch(() => {});
  await p.fill('#passenger-name-0', name); await p.fill('#passenger-age-0', '35');
  const title = p.locator('select').filter({ has: p.locator('option', { hasText: /^Mrs$/ }) }); if (await title.count()) await title.first().selectOption('Mrs');
  await btn(p, /^Continue to review$/);
  return payWallet(p);
}

(async () => {
  const browser = await chromium.launch();

  // ---- bus: toggle, add return, calendar, a full round trip ------------------------------
  {
    const { ctx, page, errors } = await session(browser, 'customer@fyndmytrip.com');
    await go(page, '/buses');
    await shot(page, 'desk-bus-1-oneway');
    check('bus: One way is the default', await page.locator('[data-testid=trip-one][aria-checked=true]').count() === 1);
    check('bus: no return field in one way, "+ Add return" instead', await page.locator('#bus-return-date').count() === 0 && await page.locator('[data-testid=add-return]').count() === 1);
    check('bus: travel dates share one tile with the route row height', await page.evaluate(() => { const t = document.querySelector('#bus-departure-date').closest('.fpu-tile'), r = document.querySelector('#bus-origin').closest('.fpu-tile'); return t.classList.contains('fsx-dates') && Math.abs(t.offsetHeight - r.offsetHeight) <= 2 && r.offsetHeight < 130; }));
    check('bus: Search button text centred', await ctaCentred(page) === true, await ctaCentred(page));

    await page.click('#bus-departure-date'); await page.waitForTimeout(300);
    check('calendar: opens on the travel date (two months on desktop)', await cal(page).count() === 1 && await cal(page).locator('.fsx-m').count() === 2);
    check('calendar: past days cannot be picked', await cal(page).locator(`.fsx-d[data-d="${iso(-1)}"][disabled]`).count() + (new Date().getDate() === 1 ? 1 : 0) >= 1);
    check('calendar: Today / Tomorrow chips', await cal(page).locator('.fsx-chip', { hasText: 'Today' }).count() === 1 && await cal(page).locator('.fsx-chip', { hasText: 'Tomorrow' }).count() === 1);
    await shot(page, 'desk-bus-2-calendar');
    await page.keyboard.press('Escape'); await page.waitForTimeout(200);
    check('calendar: Escape closes it', await cal(page).count() === 0);
    await page.click('#bus-departure-date'); const m0 = await cal(page).locator('.fsx-m-h').first().innerText();
    await page.locator('.fsx-nx').click(); const m1 = await cal(page).locator('.fsx-m-h').first().innerText();
    await page.locator('.fsx-pv').click();
    check('calendar: next / previous month', m0 !== m1 && await cal(page).locator('.fsx-m-h').first().innerText() === m0, `${m0} ${m1}`);
    await cal(page).locator(`.fsx-d[data-d="${iso(5)}"]`).click(); await page.waitForTimeout(300);
    check('calendar: a picked day reaches the form', await page.inputValue('#bus-departure-date') === iso(5), await page.inputValue('#bus-departure-date'));
    check('calendar: closes after a one-way pick', await cal(page).count() === 0);
    await page.click('#bus-departure-date'); await cal(page).locator('.fsx-chip', { hasText: 'Tomorrow' }).click(); await page.waitForTimeout(300);
    check('calendar: Tomorrow chip', await page.inputValue('#bus-departure-date') === iso(1));

    // round trip with From and To filled: one calendar takes both dates, travel date first
    await page.locator('[data-testid=trip-round]').click(); await page.waitForTimeout(500);
    check('bus: Round trip shows the return field and opens one calendar on the travel date', await page.locator('#bus-return-date').count() === 1 && await cal(page).count() === 1 && await cal(page).locator('.fsx-chip', { hasText: 'Today' }).count() === 1);
    await cal(page).locator('.fsx-chip', { hasText: 'Tomorrow' }).click(); await page.waitForTimeout(300);
    check('calendar: the same calendar then asks for the return date, from the travel date', await cal(page).count() === 1 && await cal(page).locator(`.fsx-d[data-d="${iso(0)}"][disabled]`).count() === 1 && await cal(page).locator('.fsx-chip', { hasText: 'Same day' }).count() === 1);
    await page.keyboard.press('Escape');
    await btn(page, /^Search buses$/);
    check('bus: round trip needs a return date', /Choose your return date/.test(await page.locator('body').innerText()) && await cal(page).count() === 1);
    await cal(page).locator('.fsx-chip', { hasText: '+2 days' }).click(); await page.waitForTimeout(300);
    check('bus: return date picked (+2 days)', await page.inputValue('#bus-return-date') === iso(3), await page.inputValue('#bus-return-date'));
    await page.click('#bus-return-date'); await page.waitForTimeout(300);
    check('calendar: range shaded between the two dates', await cal(page).locator('.fsx-d.is-in').count() === 1 && await cal(page).locator('.fsx-d.is-rs').count() === 1);
    await page.keyboard.press('Escape');
    await shot(page, 'desk-bus-3-roundtrip');
    // switch to one way and back: the return date goes away
    await page.locator('[data-testid=trip-one]').click(); await page.waitForTimeout(300);
    check('bus: back to One way hides the return field', await page.locator('#bus-return-date').count() === 0);
    await page.locator('[data-testid=add-return]').click(); await page.waitForTimeout(500);
    check('bus: "+ Add return" switches to Round trip and opens the calendar for both dates', await page.locator('[data-testid=trip-round][aria-checked=true]').count() === 1 && await cal(page).count() === 1);
    await cal(page).locator('.fsx-chip', { hasText: 'Tomorrow' }).click(); await page.waitForTimeout(300);
    await cal(page).locator('.fsx-chip', { hasText: '+2 days' }).click(); await page.waitForTimeout(300);
    // From empty: Round trip asks for the route first, and the calendar opens once From and To are filled
    const fromVal = await page.inputValue('#bus-origin');
    await page.locator('[data-testid=trip-one]').click(); await page.waitForTimeout(300);
    await page.fill('#bus-origin', ''); await page.locator('[data-testid=trip-round]').click(); await page.waitForTimeout(500);
    check('bus: Round trip with From empty asks for From first, no calendar yet', await cal(page).count() === 0 && await page.evaluate(() => document.activeElement && document.activeElement.id === 'bus-origin'));
    await page.fill('#bus-origin', fromVal); await page.locator('#bus-origin').press('Tab'); await page.mouse.click(5, 5); await page.waitForTimeout(700);
    check('bus: with From and To filled, the calendar opens for the travel date', await cal(page).count() === 1);
    await cal(page).locator('.fsx-chip', { hasText: 'Tomorrow' }).click(); await page.waitForTimeout(300);
    await cal(page).locator('.fsx-chip', { hasText: '+2 days' }).click(); await page.waitForTimeout(300);
    await btn(page, /^Search buses$/); await page.waitForTimeout(500);
    check('bus round trip: onward / return tabs over the results', await page.locator('[data-testid=bus-legs]').count() === 1 && await page.locator('[data-testid=bus-leg-onward][aria-selected=true]').count() === 1);
    await shot(page, 'desk-bus-4-results');
    check('bus round trip: onward ticket confirmed', await busSeatsAndPay(page, 'Asha Rao'));
    check('bus round trip: "Book return bus" after the onward ticket', await page.locator('[data-testid=bus-return-cta]').count() === 1);
    await btn(page, /^Book return bus$/); await page.waitForTimeout(800);
    const legTxt = await page.locator('[data-testid=bus-leg-return]').innerText().catch(() => '');
    check('bus round trip: return search runs on its own (Bengaluru → Chennai)', /Bengaluru → Chennai/.test(legTxt) && await page.locator('[data-testid=bus-leg-return][aria-selected=true]').count() === 1, legTxt);
    check('bus round trip: form shows Round trip with both dates', await page.locator('[data-testid=trip-round][aria-checked=true]').count() === 1 && await page.inputValue('#bus-return-date').catch(() => '') !== '');
    check('bus round trip: return ticket confirmed', await busSeatsAndPay(page, 'Asha Rao'));
    check('bus round trip: no second "Book return" after the return ticket', await page.locator('[data-testid=bus-return-cta]').count() === 0);
    // one way after a round trip: plain results, no leg tabs
    await go(page, '/buses');
    check('bus: next visit starts as One way', await page.locator('[data-testid=trip-one][aria-checked=true]').count() === 1);
    await btn(page, /^Search buses$/);
    check('bus one way: no onward / return tabs', await page.locator('[data-testid=bus-legs]').count() === 0 && await page.locator('button', { hasText: /^View seats$/ }).count() > 0);
    check('bus: no JS errors', errors.length === 0, errors.join(' | '));
    await ctx.close();
  }

  // ---- flights, hotels, insurance, holidays, home -----------------------------------------
  {
    const { ctx, page, errors } = await session(browser, null);
    await go(page, '/flights');
    check('flights: "+ Add return" in one way', await page.locator('[data-testid=add-return]').count() === 1);
    check('flights: departure date not cut off', await page.evaluate(() => { const o = document.querySelector('#departure_date').parentElement.querySelector('.fpu-date b'); return o && o.scrollWidth <= o.clientWidth + 1 && !/…/.test(o.textContent); }));
    await page.locator('[data-testid=add-return]').click(); await page.waitForTimeout(500);
    check('flights: "+ Add return" switches to Round Trip and opens the calendar for both dates', await page.locator('#return_date').count() === 1 && await cal(page).count() === 1);
    await cal(page).locator('.fsx-chip').nth(2).click(); await page.waitForTimeout(300);
    await cal(page).locator('.fsx-chip').nth(1).click(); await page.waitForTimeout(300);
    await shot(page, 'desk-flight-roundtrip');
    await btn(page, /^Search flights$/); await page.waitForTimeout(500);
    check('flights round trip: onward leg first, then the return leg', /Leg 1 of 2/.test(await page.locator('body').innerText()));
    // pick a departure: the return calendar follows if the return is now before it
    await go(page, '/flights'); await page.locator('[data-testid=add-return]').click(); await page.waitForTimeout(400);
    await cal(page).locator('.fsx-chip').first().click(); await page.waitForTimeout(200);
    await page.click('#departure_date'); await page.locator('.fsx-nx').click(); await page.locator('.fsx-nx').click();
    const far = await cal(page).locator('.fsx-d:not([disabled])').nth(10).getAttribute('data-d');
    await cal(page).locator(`.fsx-d[data-d="${far}"]`).click(); await page.waitForTimeout(400);
    check('flights: a later departure moves the return and opens its calendar', await page.inputValue('#return_date') >= far && await cal(page).count() === 1, await page.inputValue('#return_date'));
    await page.keyboard.press('Escape');

    await go(page, '/hotels');
    await page.click('#hotel-checkin'); await cal(page).locator('.fsx-chip', { hasText: 'Tomorrow' }).click(); await page.waitForTimeout(500);
    check('hotels: check-out calendar follows check-in with night chips', await cal(page).count() === 1 && await cal(page).locator('.fsx-chip', { hasText: '2 nights' }).count() === 1);
    await cal(page).locator('.fsx-chip', { hasText: '2 nights' }).click(); await page.waitForTimeout(300);
    check('hotels: 2 nights sets check-out', await page.inputValue('#hotel-checkout') === iso(3), await page.inputValue('#hotel-checkout'));
    await shot(page, 'desk-hotel');
    await go(page, '/insurance');
    check('insurance: end date cannot be before the start', await page.getAttribute('#insurance-trip-end', 'min') === await page.inputValue('#insurance-trip-start'));
    await go(page, '/packages');
    const hd = page.locator('[data-testid=hd-travel-from]');
    if (await hd.count()) { await hd.click(); await page.waitForTimeout(300); check('holidays: travel dates use the calendar', await cal(page).count() === 1); await page.keyboard.press('Escape'); }
    await go(page, '/');
    check('home: "+ Add return" in the flight box', await page.locator('[data-testid=add-return]').count() === 1);
    await page.locator('[data-testid=add-return]').click(); await page.waitForTimeout(500);
    check('home: "+ Add return" switches to Round Trip', await page.locator('#home-return-date').count() === 1 && await cal(page).count() === 1);
    await page.keyboard.press('Escape');
    await page.locator('form.fpu-search button', { hasText: /^Multi City$/i }).first().click(); await page.waitForTimeout(400);
    const inCard = await page.evaluate(() => { const b = [...document.querySelectorAll('form.fpu-search button')].find(x => /Search flights/i.test(x.textContent)), f = b && b.closest('form'); if (!b) return 'no button'; const r = b.getBoundingClientRect(), q = f.getBoundingClientRect(); return r.left >= q.left - 1 && r.right <= q.right + 1 && r.bottom <= q.bottom + 1 ? true : JSON.stringify([r.left, r.right, q.left, q.right]); });
    check('home multi-city: Search flights sits inside the search card', inCard === true, inCard);
    for (const [path] of SERVICES) { await go(page, path); const c = await ctaCentred(page); check(`${path}: Search button text centred`, c === true, c); }
    check('flights/hotels/home: no JS errors', errors.length === 0, errors.join(' | '));
    await ctx.close();
  }

  // ---- birth and passport dates keep the normal field -------------------------------------
  {
    const { ctx, page, errors } = await session(browser, 'customer@fyndmytrip.com');
    await go(page, '/insurance'); await page.fill('#insurance-destination', 'Thailand').catch(() => {}); await page.click('[data-testid=fhd-ins-open]').catch(() => {}); await page.fill('[data-testid=fhd-ins-dob]', '1990-04-12').catch(() => {});
    await btn(page, /^Search plans$/); await btn(page, /^Select$/);
    const dob = page.locator('input[type=date]').filter({ visible: true });
    const n = await dob.count(); let taken = 0; for (let i = 0; i < n; i++) if (await dob.nth(i).getAttribute('data-fsx-cal')) taken++;
    check('checkout: birth / passport dates are not taken over by the travel calendar', n > 0 && taken === 0, `${taken} of ${n}`);
    check('checkout: no JS errors', errors.length === 0, errors.join(' | '));
    await ctx.close();
  }

  // ---- sticky service bar + phone -----------------------------------------------------------
  for (const [label, opts] of [['desktop', DESK], ['phone', PHONE]]) {
    const { ctx, page, errors } = await session(browser, null, opts);
    for (const [path] of [['/buses'], ['/hotels'], ['/']]) {
      await go(page, path);
      check(`${label} ${path}: no bar at the top`, await page.locator('[data-testid=fsx-svcbar].is-on').count() === 0);
      await page.mouse.wheel(0, 1400); await page.waitForTimeout(500);
      const bar = page.locator('[data-testid=fsx-svcbar].is-on');
      check(`${label} ${path}: service bar sticks under the header after scrolling`, await bar.count() === 1 && await bar.locator('a').count() === 9);
      const pos = await page.evaluate(() => { const h = document.querySelector('#root header').getBoundingClientRect(), b = document.querySelector('#fsx-svcbar').getBoundingClientRect(); return { h: h.top, hb: h.bottom, b: b.top }; });
      check(`${label} ${path}: header still on screen, bar right under it`, pos.h === 0 && Math.abs(pos.b - pos.hb) <= 1, JSON.stringify(pos));
      check(`${label} ${path}: no sideways scroll`, await noSideScroll(page));
    }
    await shot(page, `${label}-sticky-home`);
    await go(page, '/buses'); await page.mouse.wheel(0, 1400); await page.waitForTimeout(500);
    check(`${label}: current service marked in the bar`, await page.locator('#fsx-svcbar .fsx-sb.is-on').innerText().then(t => /Bus/.test(t)).catch(() => false));
    await shot(page, `${label}-sticky-bus`);
    await page.locator('#fsx-svcbar a', { hasText: 'Hotels' }).click(); await settle(page); await page.waitForTimeout(600);
    check(`${label}: bar switches service and goes to its search box`, new URL(page.url()).pathname === '/hotels' && await page.evaluate(() => window.scrollY) < 50, page.url());
    if (label === 'phone') {
      await go(page, '/buses'); await shot(page, 'phone-bus-1');
      await page.locator('#bus-departure-date').click(); await page.waitForTimeout(400);
      check('phone: calendar is a bottom sheet with one month', await page.locator('.fsx-cal--sheet').count() === 1 && await cal(page).locator('.fsx-m').count() === 1);
      await shot(page, 'phone-bus-2-calendar');
      await page.locator('.fsx-cal-back').click({ position: { x: 20, y: 20 } }); await page.waitForTimeout(300);
      check('phone: tapping outside closes the sheet', await cal(page).count() === 0);
      await page.locator('[data-testid=add-return]').click(); await page.waitForTimeout(500);
      await cal(page).locator('.fsx-chip').nth(1).click(); await page.waitForTimeout(300);
      await cal(page).locator('.fsx-chip').nth(1).click(); await page.waitForTimeout(300);
      await shot(page, 'phone-bus-3-roundtrip');
      check('phone: round trip fits without sideways scroll', await noSideScroll(page) && await page.inputValue('#bus-return-date') !== '');
      for (const [path] of SERVICES) { await go(page, path); check(`phone ${path}: no sideways scroll`, await noSideScroll(page)); }
      // results: the slim "Delhi → Mumbai · Modify search" bar stays on top and can be tapped
      await go(page, '/flights'); await page.locator('form.fpu-search button[type=submit]').first().click(); await page.waitForTimeout(2500);
      const mod = await page.evaluate(() => { const e = [...document.querySelectorAll('button')].find(x => /^Modify( search)?$/.test(x.innerText.trim()) && x.offsetParent); if (!e) return 'no Modify'; e.scrollIntoView({ block: 'center' }); const b = e.getBoundingClientRect(); const at = document.elementFromPoint(b.x + b.width / 2, b.y + 6); return at === e || e.contains(at) ? true : String(at && at.className).slice(0, 60); });
      check('phone flight results: Modify not hidden behind the banner', mod === true, mod);
      // the floating Filters button never sits on the search form
      await go(page, '/hotels'); await page.locator('form.fpu-search button[type=submit]').first().click(); await page.waitForTimeout(2000);
      await page.evaluate(() => { const f = document.querySelector('form.fpu-search'); window.scrollTo(0, f.getBoundingClientRect().bottom + scrollY - innerHeight + 30); }); await page.waitForTimeout(500);
      const fab = await page.evaluate(() => { const fb = document.querySelector('.fmt-filter-fab'); if (!fb) return document.querySelector('.fhx-head') ? true : 'no fab'; /* hotel pages: Filters is an in-page button, nothing floats over the form */ const b = fb.getBoundingClientRect(), f = document.querySelector('form.fpu-search').getBoundingClientRect(); const over = f.top < b.bottom && f.bottom > b.top; return !over || getComputedStyle(fb).pointerEvents === 'none' ? true : 'Filters covers the form'; });
      check('phone hotel results: Filters button steps aside over the search form', fab === true, fab);
      // results lines read "11 Dec 2026", never 2026-12-11
      for (const path of ['/cabs', '/hotels', '/cruises', '/activities', '/insurance']) {
        await go(page, path); if (path === '/insurance') { await page.click('[data-testid=fhd-ins-open]'); await page.fill('[data-testid=fhd-ins-dob]', '1990-04-12'); } await page.locator('form.fpu-search button[type=submit]').first().click(); await page.waitForTimeout(2000);
        const line = path === '/hotels' ? await page.locator('.fhx-head p').first().innerText().catch(() => '') : await page.locator('p.text-sm.text-slate-500', { hasText: / of \d+ / }).first().innerText().catch(() => '');
        check(`${path} results line shows readable dates`, line !== '' && !/\d{4}-\d{2}-\d{2}/.test(line), line);
      }
    }
    check(`${label}: no JS errors`, errors.length === 0, errors.join(' | '));
    await ctx.close();
  }

  await browser.close();
  require('fs').writeFileSync(`${OUT}/search_ux_results.json`, JSON.stringify(results, null, 1));
  const bad = results.filter(r => !r.ok);
  console.log(`\n${results.length - bad.length}/${results.length} passed`);
  process.exit(bad.length ? 1 : 0);
})();
