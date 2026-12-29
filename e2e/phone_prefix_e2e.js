const { chromium } = require('playwright');
// Owner's asks of 29 Dec 2026, checked on the storefront and the portal, desktop and phone:
//  - booking forms ask only for the prefix (Mr, Mrs, Ms, Master, Miss); no male/female box.
//    The server fills gender from the prefix.
//  - every mobile number box is two parts: [flag ISO +code] then the number, India first,
//    with per-country checks; the page keeps one format, +<code><number>.
//  - scripts and autofill that type into the page's own box still work.
// Needs: fresh DB (reset_db.sh), API, portal (FE_URL) and storefront (SF_URL) running.
const fs = require('fs');
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', SF = process.env.SF_URL || 'http://127.0.0.1:8030';
const API = process.env.API_URL || 'http://127.0.0.1:8010', OUT = process.env.RESULTS_DIR || '.';
fs.mkdirSync(OUT + '/shots', { recursive: true });
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 400) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const settle = async (p, ms = 700) => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(ms); };
const PHONE = { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 };

async function context(browser, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 }, ...opts });
  await ctx.route('https://api-demo.fyndmytrip.com/**', async (route) => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    try { const r = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers, postData: req.postDataBuffer() || undefined }); await route.fulfill({ response: r, headers: { ...r.headers(), 'access-control-allow-origin': '*' } }); } catch { await route.abort(); }
  });
  await ctx.route(/fonts\.(googleapis|gstatic)\.com|picsum\.photos/, (r) => r.abort());
  return ctx;
}

// The two-part control that stands for the page's own box `orig`.
const partsOf = (p, orig) => p.locator(orig).locator('xpath=preceding-sibling::div[contains(@class,"fmt-ph")][1]');

(async () => {
  const browser = await chromium.launch();

  // ---------------------------------------------------------------- storefront flight booking
  for (const [label, opts] of [['desktop', {}], ['phone', PHONE]]) {
    const ctx = await context(browser, opts); const p = await ctx.newPage();
    const errors = []; p.on('pageerror', (e) => errors.push(e.message));
    const holds = [];
    p.on('request', (r) => { if (r.method() === 'POST' && /\/api\/flights\/(guest-)?bookings$/.test(r.url())) { try { holds.push(r.postDataJSON()); } catch { /* not json */ } } });
    await p.goto(`${SF}/#/?s=flight`); await p.waitForSelector('form[data-search]');
    await p.fill('form[data-search] [name=destination]', 'BOM');
    await p.click('form[data-search] button[type=submit]');
    await p.waitForSelector('[data-select]', { timeout: 20000 });
    await p.locator('[data-select]').first().click(); await p.waitForSelector('[data-continue]');
    await p.locator('[data-continue]').first().click(); await p.waitForSelector('form[data-trav]');
    await settle(p);
    const form = p.locator('form[data-trav]');
    const titles = await form.locator('[data-pax="0"] select[name=title] option').allTextContents();
    check(`storefront ${label}: prefix only, no gender box`, await form.locator('select[name=gender]').count() === 0 && titles.includes('Mr') && titles.includes('Ms') && !titles.includes('Dr'), JSON.stringify(titles));

    const parts = partsOf(p, 'form[data-trav] [name=contact_phone]');
    const code = parts.locator('select'), num = parts.locator('input[type=tel]');
    check(`storefront ${label}: mobile is country code + number, India first`, await code.count() === 1 && await num.count() === 1 && await code.inputValue() === 'IN' && /IN \+91/.test(await code.locator('option:checked').innerText()), await parts.innerHTML().catch(() => 'no control'));
    await num.fill('98405 94820');
    check(`storefront ${label}: Indian number kept as +91 and the number`, await p.inputValue('form[data-trav] [name=contact_phone]') === '+919840594820');
    await code.selectOption('AE'); await num.fill('123'); await num.blur(); await p.waitForTimeout(200);
    const err = parts.locator('xpath=following-sibling::div[contains(@class,"fmt-ph-err")][1]');
    check(`storefront ${label}: a short UAE number is caught`, await err.isVisible() && /digit/.test(await err.innerText()), await err.innerText().catch(() => ''));
    await num.fill('501234567'); await num.blur();
    check(`storefront ${label}: UAE number kept as +971501234567`, await p.inputValue('form[data-trav] [name=contact_phone]') === '+971501234567' && !(await err.isVisible()));
    // A script (or the browser's autofill) typing into the page's own box still works.
    await p.fill('form[data-trav] [name=contact_phone]', '9876543210'); await p.waitForTimeout(500);
    check(`storefront ${label}: typing into the page's own box updates both parts`, await code.inputValue() === 'IN' && (await num.inputValue()).replace(/\D/g, '') === '9876543210' && await p.inputValue('form[data-trav] [name=contact_phone]') === '+919876543210');
    const wide = await p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    check(`storefront ${label}: no sideways scroll`, wide <= 1, `${wide}px`);
    await p.screenshot({ path: `${OUT}/shots/phone-prefix-sf-${label}.png`, fullPage: true });

    await form.locator('[data-pax="0"] select[name=title]').selectOption('Ms');
    await form.locator('[data-pax="0"] [name=first_name]').fill('Meera');
    await form.locator('[data-pax="0"] [name=last_name]').fill('Iyer');
    await p.fill('form[data-trav] [name=contact_email]', `pp-${label}-${Date.now()}@example.com`);
    await p.fill('[name=guest_name]', 'Meera Iyer').catch(() => {});
    await p.click('form[data-trav] button[type=submit]'); await settle(p, 1500);
    const h = holds.at(-1) || {};
    check(`storefront ${label}: booking sent with prefix and +91 number`, h.contact_phone === '+919876543210' && h.passengers?.[0]?.title === 'Ms' && !h.passengers?.[0]?.gender, JSON.stringify(h).slice(0, 300));
    check(`storefront ${label}: booking held, on to payment`, /#\/payment\//.test(p.url()), p.url());
    check(`storefront ${label}: no script errors`, !errors.length, errors.join(' | '));
    await ctx.close();
  }

  // ---------------------------------------------------------------- portal sign-up
  for (const [label, opts] of [['desktop', {}], ['phone', PHONE]]) {
    const ctx = await context(browser, opts); const p = await ctx.newPage();
    const errors = []; p.on('pageerror', (e) => errors.push(e.message));
    await p.goto(FE + '/register'); await settle(p, 1200);
    const parts = partsOf(p, '#su-phone');
    check(`portal sign-up ${label}: mobile is country code + number`, await parts.locator('select').count() === 1 && await parts.locator('select').inputValue() === 'IN', await parts.count());
    await parts.locator('input[type=tel]').fill('+44 7911 123456');
    check(`portal sign-up ${label}: a number pasted with its code picks the country`, await parts.locator('select').inputValue() === 'GB' && await p.inputValue('#su-phone') === '+447911123456', await p.inputValue('#su-phone'));
    const lab = await p.evaluate(() => { const l = [...document.querySelectorAll('label')].find((x) => /Mobile number/.test(x.textContent)); if (!l) return null; const t = l.htmlFor ? document.getElementById(l.htmlFor) : l.querySelector('.fmt-ph input[type=tel]'); return !!t && t.offsetParent !== null && t.closest('.fmt-ph') !== null; });
    check(`portal sign-up ${label}: the label points at the box people type in`, lab === true, String(lab));
    await p.screenshot({ path: `${OUT}/shots/phone-prefix-signup-${label}.png`, fullPage: true });
    check(`portal sign-up ${label}: no script errors`, !errors.length, errors.join(' | '));
    await ctx.close();
  }

  // ---------------------------------------------------------------- API: gender from prefix
  {
    const date = new Date(Date.now() + 14 * 864e5).toISOString().slice(0, 10);
    const post = async (path, body) => { const r = await fetch(API + '/api' + path, { method: 'POST', headers: { accept: 'application/json', 'content-type': 'application/json' }, body: JSON.stringify(body) }); let j = {}; try { j = await r.json(); } catch { /* empty */ } return { status: r.status, j }; };
    const offer = (await post('/flights/search', { origin: 'DEL', destination: 'BOM', departure_date: date })).j.data.legs[0].offers[0];
    const hold = await post('/flights/guest-bookings', {
      legs: [{ supplier_code: offer.supplier_code, external_id: offer.external_id, segments: offer.segments }], travel_date: date,
      guest_name: 'Ravi Kumar', guest_email: `api-${Date.now()}@example.com`, contact_phone: '98765 43210',
      passengers: [{ title: 'Mr', first_name: 'Ravi', last_name: 'Kumar' }, { title: 'Mrs', first_name: 'Lata', last_name: 'Kumar' }],
    });
    const pax = hold.j.data?.passengers || hold.j.data?.booking?.passengers || [];
    check('API: booking held with prefix only', hold.status === 201, JSON.stringify(hold.j).slice(0, 300));
    check('API: contact number kept as +91 and the number', (hold.j.data?.contact_phone || '') === '+919876543210', hold.j.data?.contact_phone);
    if (pax.length) check('API: gender worked out from the prefix', pax[0].gender === 'male' && pax[1].gender === 'female', JSON.stringify(pax).slice(0, 300));
  }

  await browser.close();
  fs.writeFileSync(OUT + '/phone_prefix_results.json', JSON.stringify(results, null, 1));
  const failed = results.filter((r) => !r.ok).length;
  console.log(`prefix and phone: ${results.length - failed} passed, ${failed} failed`);
  process.exit(failed ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
