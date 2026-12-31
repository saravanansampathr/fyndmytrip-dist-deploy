// Passports with only one name (owner's ask, 31 Dec 2026), in a browser on a fresh DB:
//  1. API: GET /flights/name-rules lists the airlines (IndiGo: name twice) and the default (FNU).
//  2. Admin → Airline name rules (super admin): the list shows, a rule is added for an airline
//     code from the search results, "Example name" shows how it books.
//  3. Portal flight checkout (customer), desktop and phone: "Passport has only one name",
//     type the one name, the first / last name boxes fill with that airline's rule and lock;
//     the hold sends name_case + passport_name and the booking keeps the airline's format.
//  4. Storefront flight (guest), desktop and phone: the same box, the same names in the hold.
//  5. Storefront international flight to Dubai: the UAE single-name warning shows.
// Screenshots go to RESULTS_DIR/single-name/. Env: API_URL, FE_URL, SF_URL.
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const API = process.env.API_URL || 'http://127.0.0.1:8010';
const FE = process.env.FE_URL || 'http://127.0.0.1:8020';
const SF = process.env.SF_URL || 'http://127.0.0.1:8030';
const OUT = path.join(process.env.RESULTS_DIR || 'e2e/results', 'single-name');
fs.mkdirSync(OUT, { recursive: true });
const results = [];
const check = (name, ok, detail = '') => { results.push({ name, ok: !!ok, detail: String(detail).slice(0, 300) }); console.log((ok ? 'PASS ' : 'FAIL ') + name + (ok ? '' : '  -> ' + detail)); };
const PHONE = { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 };

async function call(method, p, token, body) {
  const r = await fetch(API + '/api' + p, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...(token ? { Authorization: 'Bearer ' + token } : {}) }, body: body ? JSON.stringify(body) : undefined });
  return { status: r.status, j: await r.json().catch(() => ({})) };
}
const login = async (email) => (await call('POST', '/auth/login', null, { email, password: 'password' })).j;
async function context(browser, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 }, ...opts });
  await ctx.route('https://api-demo.fyndmytrip.com/**', async (route) => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    try { const r = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers, postData: req.postDataBuffer() || undefined }); await route.fulfill({ response: r, headers: { ...r.headers(), 'access-control-allow-origin': '*' } }); } catch { await route.abort(); }
  });
  await ctx.route(/fonts\.(googleapis|gstatic)\.com|picsum\.photos/, (r) => r.abort());
  return ctx;
}
const settle = async (p, ms = 700) => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(ms); };
async function portalLogin(p, email) {
  await p.goto(FE + '/login');
  await p.fill('input[type=email]', email); await p.fill('input[type=password]', 'password');
  await p.click('button[type=submit]'); await p.waitForURL((u) => !/\/login/.test(u.pathname), { timeout: 15000 }).catch(() => {});
  await settle(p);
}
async function click(p, re, scope = 'button') { await p.locator(scope).filter({ hasText: re }).filter({ visible: true }).first().click(); await settle(p); }
const fillIf = async (p, sel, v) => { const l = p.locator(sel); if (await l.count()) await l.first().fill(v); };
const noSideScroll = (p) => p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);

// The same steps as SingleNameService::fill().
const airlineOf = (segs) => { const s = (segs || [])[0] || {}; const m = /^\s*([A-Z0-9]{2})\s*-?\s*\d/i.exec(String(s.flight_number || '')); return String(s.airline_code || '').toUpperCase() || (m ? m[1].toUpperCase() : null); };
const expected = (rule, kase, name, title = 'Mr') => {
  const how = rule[kase]; const t = { Mr: 'MR', Mrs: 'MRS', Ms: 'MS' }[title] || 'MR';
  return how === 'repeat' ? [name, name] : how === 'lnu_last' ? [name, rule.last_filler] : how === 'title_first' ? [t, name] : [rule.first_filler, name];
};

(async () => {
  const browser = await chromium.launch();
  const errors = [];
  const watch = (p) => { p.on('pageerror', (e) => errors.push(e.message)); p.on('dialog', (dl) => dl.accept()); };
  const admin = (await login('admin@fyndmytrip.com')).token;
  const date = new Date(Date.now() + 14 * 864e5).toISOString().slice(0, 10);

  // ------------------------------------------------------------ 1. public list
  const pub = await call('GET', '/flights/name-rules');
  const byCode = Object.fromEntries((pub.j.data || []).map((r) => [r.code, r]));
  check('API: rules list loads', pub.status === 200 && (pub.j.data || []).length >= 30, pub.status);
  check('API: IndiGo wants the name twice, default is FNU', byCode['6E']?.no_surname === 'repeat' && pub.j.default?.no_surname === 'fnu_first', JSON.stringify([byCode['6E'], pub.j.default]).slice(0, 200));
  const offers = (await call('POST', '/flights/search', null, { origin: 'DEL', destination: 'BOM', departure_date: date })).j.data?.legs?.[0]?.offers || [];
  const code = airlineOf(offers[0]?.segments);
  check('search: first flight has an airline code', !!code, JSON.stringify(offers[0]?.segments?.[0] || {}).slice(0, 200));

  // ------------------------------------------------------------ 2. admin page
  {
    const ctx = await context(browser); const p = await ctx.newPage(); watch(p);
    await portalLogin(p, 'admin@fyndmytrip.com');
    check('admin: menu has Airline name rules', (await p.locator('a[href="/airline-name-rules"]').count()) > 0);
    await p.goto(FE + '/airline-name-rules'); await settle(p, 1200);
    check('admin: page lists IndiGo and the default', await p.locator('[data-testid="anr-row-6E"]').isVisible() && await p.locator('[data-testid="anr-row-*"]').isVisible());
    check('admin: IndiGo row books Ranveer / Ranveer', /Ranveer \/ Ranveer/.test(await p.locator('[data-testid="anr-row-6E"]').innerText()));
    await p.locator('[data-testid="anr-add"]').click();
    const f = p.locator('[data-testid="anr-form"]');
    await f.locator('input').nth(0).fill(code || 'AN');
    await f.locator('input').nth(1).fill('Test airline');
    await f.locator('select').nth(0).selectOption('title_first');
    await f.locator('select').nth(1).selectOption('lnu_last');
    check('admin: preview shows how a name books', /MR \/ Ranveer/.test(await f.innerText()), await f.innerText());
    await p.screenshot({ path: path.join(OUT, '1-admin-form.png'), fullPage: true });
    await p.locator('[data-testid="anr-save"]').click(); await settle(p, 1000);
    const row = p.locator(`[data-testid="anr-row-${code}"]`);
    await row.waitFor({ timeout: 8000 }).catch(() => {});
    const rowText = await row.innerText().catch(() => '');
    const ids = await p.locator('[data-testid^="anr-row-"]').evaluateAll((els) => els.map((e) => e.dataset.testid.slice(8)).join(','));
    check('admin: the new rule is saved and listed', /MR \/ Ranveer/.test(rowText),
      `code ${code}; row "${rowText}"; rows ${ids}; page says ${(await p.locator('[data-testid="airline-name-rules"]').innerText().catch(() => '')).slice(0, 300)}`);
    await p.screenshot({ path: path.join(OUT, '2-admin-list.png'), fullPage: true });
    check('admin: no sideways scroll', await noSideScroll(p));
    await ctx.close();
  }
  const rule = (await call('GET', '/flights/name-rules')).j.data.find((r) => r.code === code) || pub.j.default;
  check('API: the saved rule is served at once', rule.no_surname === 'title_first', JSON.stringify(rule));

  // ------------------------------------------------------------ 3. portal checkout
  for (const [label, opts] of [['desktop', {}], ['phone', PHONE]]) {
    const ctx = await context(browser, opts); const p = await ctx.newPage(); watch(p);
    const holds = [];
    p.on('request', (r) => { if (r.method() === 'POST' && /\/api\/flights\/(guest-)?bookings$/.test(r.url())) { try { holds.push(r.postDataJSON()); } catch { /* not json */ } } });
    await portalLogin(p, 'customer@fyndmytrip.com');
    await p.goto(FE + '/flights'); await settle(p);
    await click(p, /^Search flights$/); await click(p, /^Book$/);
    await fillIf(p, '#contact_email', 'e2e@example.com'); await fillIf(p, '#contact_phone', '9876543210');
    const box = p.locator('[data-testid="pax-single-0"]');
    check(`portal ${label}: one-name box under the passenger`, await box.isVisible());
    await p.locator('[data-testid="pax-single-toggle-0"]').check();
    await p.fill('#single-name-0', 'Ranveer'); await p.waitForTimeout(500);
    const offerCode = airlineOf((await p.evaluate(() => JSON.parse(sessionStorage.getItem('fmt.checkout.offer') || '{}')))?.legs?.[0]?.offer?.segments);
    const r1 = (await call('GET', '/flights/name-rules')).j; const rr = r1.data.find((x) => x.code === offerCode) || r1.default;
    const [ef, el] = expected(rr, 'no_surname', 'Ranveer');
    const got = [await p.inputValue('#first-name-0'), await p.inputValue('#last-name-0')];
    check(`portal ${label}: boxes filled with the airline's rule (${offerCode}: ${rr.no_surname})`, got[0] === ef && got[1] === el, `${got} vs ${ef},${el}`);
    check(`portal ${label}: filled boxes are locked`, await p.locator('#first-name-0').evaluate((e) => e.readOnly) && await p.locator('#last-name-0').evaluate((e) => e.readOnly));
    check(`portal ${label}: note says how the airline wants it`, /wants/.test(await p.locator('[data-testid="pax-single-note-0"]').innerText()));
    await p.locator('[data-testid="pax-single-no_first_name-0"]').check(); await p.waitForTimeout(400);
    const [nf, nl] = expected(rr, 'no_first_name', 'Ranveer');
    check(`portal ${label}: "only a surname" uses the airline's other rule`, await p.inputValue('#first-name-0') === nf && await p.inputValue('#last-name-0') === nl, `${await p.inputValue('#first-name-0')} ${await p.inputValue('#last-name-0')}`);
    await p.locator('[data-testid="pax-single-no_surname-0"]').check(); await p.waitForTimeout(300);
    await p.screenshot({ path: path.join(OUT, `3-portal-${label}.png`), fullPage: true });
    check(`portal ${label}: no sideways scroll`, await noSideScroll(p));
    await click(p, /Continue to seats/);
    const h = holds.at(-1)?.passengers?.[0] || {};
    check(`portal ${label}: hold sends the case and the passport name`, h.name_case === 'no_surname' && h.passport_name === 'Ranveer' && h.first_name === ef, JSON.stringify(h).slice(0, 300));
    const bk = (await call('GET', '/my-bookings', (await login('customer@fyndmytrip.com')).token)).j.data?.[0];
    const full = bk ? (await call('GET', `/flights/bookings/${bk.id}`, (await login('customer@fyndmytrip.com')).token)).j.data : null;
    const bp = full?.passengers?.[0] || {};
    check(`portal ${label}: booking keeps the airline's format and the passport name`, bp.first_name === ef && bp.last_name === el && bp.name_case === 'no_surname' && bp.passport_name === 'Ranveer', JSON.stringify(bp).slice(0, 300));
    await ctx.close();
  }

  // ------------------------------------------------------------ 4. storefront (guest)
  for (const [label, opts] of [['desktop', {}], ['phone', PHONE]]) {
    const ctx = await context(browser, opts); const p = await ctx.newPage(); watch(p);
    const holds = [];
    p.on('request', (r) => { if (r.method() === 'POST' && /\/api\/flights\/(guest-)?bookings$/.test(r.url())) { try { holds.push(r.postDataJSON()); } catch { /* not json */ } } });
    await p.goto(`${SF}/#/?s=flight`); await p.waitForSelector('form[data-search]');
    await p.fill('form[data-search] [name=destination]', 'BOM');
    await p.click('form[data-search] button[type=submit]');
    await p.waitForSelector('[data-select]', { timeout: 20000 });
    await p.locator('[data-select]').first().click(); await p.waitForSelector('[data-continue]');
    await p.locator('[data-continue]').first().click(); await p.waitForSelector('form[data-trav]');
    await p.waitForSelector('[data-pax="0"] [data-single-on]', { timeout: 10000 }).catch(() => {});
    const pick = await p.evaluate(() => { for (const k of Object.keys(sessionStorage)) if (/pick$/.test(k)) return JSON.parse(sessionStorage.getItem(k)); return null; });
    const sfCode = airlineOf(pick?.offer?.segments);
    const r2 = (await call('GET', '/flights/name-rules')).j; const sr = r2.data.find((x) => x.code === sfCode) || r2.default;
    await p.locator('[data-pax="0"] [data-single-on]').check();
    await p.fill('[data-pax="0"] [data-single-name]', 'Lakshmi');
    await p.locator('[data-pax="0"] select[name=title]').selectOption('Ms'); await p.waitForTimeout(300);
    const [sf, sl] = expected(sr, 'no_surname', 'Lakshmi', 'Ms');
    const sgot = [await p.inputValue('[data-pax="0"] [name=first_name]'), await p.inputValue('[data-pax="0"] [name=last_name]')];
    check(`storefront ${label}: boxes filled with the airline's rule (${sfCode}: ${sr.no_surname})`, sgot[0] === sf && sgot[1] === sl, `${sgot} vs ${sf},${sl}`);
    check(`storefront ${label}: no sideways scroll`, await noSideScroll(p));
    await p.screenshot({ path: path.join(OUT, `4-storefront-${label}.png`), fullPage: true });
    await p.fill('form[data-trav] [name=contact_email]', `sn-${label}-${Date.now()}@example.com`);
    await p.fill('[name=guest_name]', 'Lakshmi').catch(() => {});
    await p.click('form[data-trav] button[type=submit]'); await settle(p, 1500);
    const h = holds.at(-1)?.passengers?.[0] || {};
    check(`storefront ${label}: hold sends the case and the passport name`, h.name_case === 'no_surname' && h.passport_name === 'Lakshmi' && h.first_name === sf && h.last_name === sl, JSON.stringify(h).slice(0, 300));
    check(`storefront ${label}: booking held, on to payment`, /#\/payment\//.test(p.url()), p.url());
    await ctx.close();
  }

  // ------------------------------------------------------------ 5. UAE warning
  {
    const ctx = await context(browser, PHONE); const p = await ctx.newPage(); watch(p);
    await p.goto(`${SF}/#/?s=flight`); await p.waitForSelector('form[data-search]');
    await p.fill('form[data-search] [name=destination]', 'DXB');
    await p.click('form[data-search] button[type=submit]');
    await p.waitForSelector('[data-select]', { timeout: 20000 });
    await p.locator('[data-select]').first().click(); await p.waitForSelector('[data-continue]');
    await p.locator('[data-continue]').first().click(); await p.waitForSelector('form[data-trav]');
    await p.waitForSelector('[data-pax="0"] [data-single-on]', { timeout: 10000 }).catch(() => {});
    await p.locator('[data-pax="0"] [data-single-on]').check();
    const ends = await p.evaluate(() => { for (const k of Object.keys(sessionStorage)) if (/pick$/.test(k)) { const o = JSON.parse(sessionStorage.getItem(k)).offer; return o.segments[o.segments.length - 1].destination; } return null; });
    check('storefront: UAE warning for a trip ending in Dubai', ends !== 'DXB' || await p.locator('[data-pax="0"] [data-single-uae]').isVisible(), ends);
    await p.screenshot({ path: path.join(OUT, '5-uae-warning-phone.png'), fullPage: true });
    await ctx.close();
  }

  check('no script errors', !errors.length, errors.join(' | '));
  await browser.close();
  fs.writeFileSync(path.join(OUT, 'results.json'), JSON.stringify(results, null, 1));
  const failed = results.filter((r) => !r.ok).length;
  console.log(`single-name passports: ${results.length - failed} passed, ${failed} failed`);
  process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
