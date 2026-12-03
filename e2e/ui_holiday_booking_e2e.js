const { chromium } = require('playwright');
// Holiday package booking form: every traveller has a type with ages
// (adult / child with or without bed / infant), title, first and last name
// and gender; the mobile number has a country-code picker; prices are whole
// rupees (₹10,450). A guest books 2 adults + 1 child and the booking keeps
// every detail. Desktop and phone.
// Needs: fresh DB (reset_db.sh); uses the seeded Goa sample package.
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 400) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const day = n => { const t = new Date(); t.setDate(t.getDate() + n); return t.toISOString().slice(0, 10); };
const SLUG = 'goa-beach-escape-north-south-goa';

async function session(browser, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 }, ...opts });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  const booked = [];
  await page.route(/https:\/\/api-demo\.fyndmytrip\.(in|com)\/.*/, async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    const url = req.url().replace(/https:\/\/api-demo\.fyndmytrip\.(in|com)/, API);
    if (req.method() === 'POST' && !/\/quote$/.test(url) && /"travelers"/.test(req.postData() || '')) booked.push({ url, ...JSON.parse(req.postData() || '{}') });
    try { const resp = await route.fetch({ url, headers }); await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
  });
  await page.route(/fonts\.(googleapis|gstatic)\.com|picsum\.photos/, r => r.fulfill({ status: 200, body: '' }));
  return { ctx, page, errors, booked };
}
const settle = async p => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(700); };

(async () => {
  const browser = await chromium.launch();
  const pkg = (await (await fetch(`${API}/api/packages/${SLUG}`)).json()).data;
  for (const [label, opts] of [['desktop', {}], ['phone', { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true }]]) {
    const { ctx, page, errors, booked } = await session(browser, opts);
    await page.goto(`${FE}/packages/${SLUG}`); await settle(page);
    const price = await page.locator('[data-testid=package-price]').innerText();
    const want = '₹' + Number(pkg.from_price ?? pkg.sell_price).toLocaleString('en-IN', { maximumFractionDigits: 2 });
    check(`${label}: price in whole rupees with Indian grouping (${want})`, price.replace(/\s/g, '') === want && !price.includes('.00'), price);
    const cells = await page.locator('td.font-medium').allInnerTexts();
    check(`${label}: occupancy table without paise`, cells.length > 0 && cells.every(c => !/\.\d\d$/.test(c.trim())), cells.join(' | '));

    const trav = page.locator('[data-testid=hol-traveller]');
    check(`${label}: one traveller card to start, with type, title, gender, first and last name`, await trav.count() === 1
      && await trav.first().locator('[data-testid=hol-occ]').count() === 1 && await trav.first().locator('[data-testid=hol-title]').count() === 1
      && await trav.first().locator('[data-testid=hol-gender]').count() === 1 && await trav.first().getByPlaceholder('First name').count() === 1
      && await trav.first().getByPlaceholder('Last name').count() === 1);
    const occ = await trav.first().locator('[data-testid=hol-occ] option').allInnerTexts();
    check(`${label}: traveller types say the ages`, occ.some(o => /Adult \(12\+ yrs\)/.test(o)) && occ.some(o => /Child \(2-11 yrs\) · with bed/.test(o)) && occ.some(o => /Infant \(under 2/.test(o)), occ.join(' | '));
    const adultTitles = await trav.first().locator('[data-testid=hol-title] option').allInnerTexts();
    check(`${label}: adult titles Mr/Mrs/Ms/Dr`, ['Mr', 'Mrs', 'Ms', 'Dr'].every(t => adultTitles.includes(t)) && !adultTitles.includes('Master'), adultTitles.join(','));
    check(`${label}: default Mr / Male`, await trav.first().locator('[data-testid=hol-title]').inputValue() === 'Mr' && await trav.first().locator('[data-testid=hol-gender]').inputValue() === 'male');

    await page.locator('input[type=date]').first().fill(day(45));
    await trav.first().locator('[data-testid=hol-title]').selectOption('Mrs');
    check(`${label}: choosing Mrs sets Female`, await trav.first().locator('[data-testid=hol-gender]').inputValue() === 'female');
    await trav.first().getByPlaceholder('First name').fill('Asha');
    await trav.first().getByPlaceholder('Last name').fill('Rao');
    await page.getByText('+ Add traveller').click();
    await trav.nth(1).getByPlaceholder('First name').fill('Ravi');
    await trav.nth(1).getByPlaceholder('Last name').fill('Rao');
    await page.getByText('+ Add traveller').click();
    await trav.nth(2).locator('[data-testid=hol-occ]').selectOption('child_with_bed');
    const kidTitles = await trav.nth(2).locator('[data-testid=hol-title] option').allInnerTexts();
    check(`${label}: child gets Master/Miss`, kidTitles.includes('Master') && kidTitles.includes('Miss') && !kidTitles.includes('Mr') && await trav.nth(2).locator('[data-testid=hol-title]').inputValue() === 'Master', kidTitles.join(','));
    check(`${label}: child asks for date of birth`, await trav.nth(2).locator('[data-testid=hol-dob]').count() === 1);
    await trav.nth(2).locator('[data-testid=hol-title]').selectOption('Miss');
    await trav.nth(2).getByPlaceholder('First name').fill('Meera');

    // Guest details + mobile with country code.
    await page.getByPlaceholder('Your full name').fill('Asha Rao');
    await page.getByPlaceholder(/Email/).first().fill(`asha.${label}@example.com`);
    const phone = page.locator('#hol-contact-phone');
    check(`${label}: mobile number has a country-code picker (India first)`, await phone.count() === 1 && /\+91/.test(await phone.locator('xpath=..').innerText()), await phone.locator('xpath=..').innerText().catch(() => ''));
    await phone.locator('xpath=..').locator('button').first().click();
    await page.getByPlaceholder('Search country or code…').fill('United Arab');
    await page.locator('button', { hasText: '+971' }).first().click();
    await phone.fill('501234567');

    // Missing surname is caught before booking.
    await page.getByRole('button', { name: /Continue as guest|Request booking/ }).click(); await page.waitForTimeout(600);
    const msg = await page.locator('text=/Traveller 3: enter the last name/').count();
    check(`${label}: missing last name is caught`, msg > 0 && booked.length === 0);
    await trav.nth(2).getByPlaceholder('Last name').fill('Rao');
    await page.locator('[data-testid=hol-dob] input').fill(day(-365 * 7));
    await page.getByRole('button', { name: /Continue as guest|Request booking/ }).click();
    await page.waitForTimeout(2500);
    const b = booked[0] || {};
    const t = b.travelers || [];
    check(`${label}: booking sent with country code`, b.contact_phone === '+971501234567', JSON.stringify(b).slice(0, 300));
    check(`${label}: booking sent with title, names, gender, type`, t.length === 3 && t[0].title === 'Mrs' && t[0].first_name === 'Asha' && t[0].last_name === 'Rao' && t[0].gender === 'female' && t[0].name === 'Asha Rao'
      && t[1].title === 'Mr' && t[1].gender === 'male' && t[2].occupancy_type === 'child_with_bed' && t[2].title === 'Miss' && t[2].gender === 'female' && !!t[2].dob, JSON.stringify(t));
    const held = await page.locator('text=/held successfully/').count();
    check(`${label}: booking held`, held > 0, await page.locator('main').innerText().then(x => x.slice(-400)).catch(() => ''));
    const total = await page.locator('[data-testid=package-total]').innerText();
    check(`${label}: total without paise`, /^₹[\d,]+$/.test(total.trim()), total);
    const wide = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
    check(`${label}: no sideways scroll`, wide <= 1, wide);
    await page.locator('[data-testid=hol-traveller]').first().scrollIntoViewIfNeeded();
    await page.screenshot({ path: `${OUT}/holiday-booking-${label}.png` });
    check(`${label}: no page errors`, errors.length === 0, errors.join(' | '));
    await ctx.close();
  }
  await browser.close();
  require('fs').writeFileSync(`${OUT}/ui_holiday_booking_results.json`, JSON.stringify(results, null, 1));
  const failed = results.filter(r => !r.ok).length;
  console.log(`\n${results.length - failed} passed, ${failed} failed`);
  process.exit(failed ? 1 : 0);
})();
