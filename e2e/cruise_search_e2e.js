const { chromium } = require('playwright');
// Cruise search card (Dec 22): destination by city with type-ahead, sail month, nights and
// cruise line; results narrowed to all four; each sailing shows and books on its own date.
// Desktop and phone. Needs: fresh DB (reset_db.sh), the API on API_URL, the portal on FE_URL.
const fs = require('fs');
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
fs.mkdirSync(OUT + '/shots', { recursive: true });
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 400) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const settle = async p => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(600); };
const PHONE = { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 };

async function session(browser, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 }, ...opts });
  const page = await ctx.newPage(); const errors = []; const posts = [];
  page.on('pageerror', e => errors.push(e.message));
  await page.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    if (req.method() === 'POST') posts.push({ url: req.url(), body: req.postData() });
    try { const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
  });
  return { ctx, page, errors, posts };
}

(async () => {
  const browser = await chromium.launch();
  const d = new Date(); d.setMonth(d.getMonth() + 2);
  const month = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
  for (const [label, opts] of [['desktop', {}], ['phone', PHONE]]) {
    const { ctx, page, errors, posts } = await session(browser, opts);
    await page.goto(FE + '/cruises'); await settle(page);
    const form = page.locator('[data-testid=cruise-search]');
    check(`${label}: cruise card has destination, sail month, nights and cruise line`,
      (await form.locator('#cruise-destination').count()) && (await form.locator('#cruise-month').count()) && (await form.locator('#cruise-nights').count()) && (await form.locator('#cruise-line').count()));
    const nights = await page.locator('#cruise-nights option').allInnerTexts();
    check(`${label}: nights offer 1-3, 4-6, 7-9, 10-13 and 14+`, ['1-3 nights', '4-6 nights', '7-9 nights', '10-13 nights', '14+ nights'].every(n => nights.includes(n)), nights.join(', '));
    const months = await page.locator('#cruise-month option').allInnerTexts();
    check(`${label}: sail months start this month and run ahead`, months.length >= 12, months.slice(0, 3).join(', '));
    await page.waitForFunction(() => document.querySelectorAll('#cruise-line option').length > 1, null, { timeout: 8000 }).catch(() => {});
    const lines = await page.locator('#cruise-line option').allInnerTexts();
    check(`${label}: cruise lines come from our suppliers`, lines.length > 2, lines.join(', '));

    // type the way a person does (click, then keys), so focus and input events both fire
    const dest = page.locator('#cruise-destination').first();
    await dest.click(); await dest.fill(''); await dest.pressSequentially('Ko', { delay: 80 });
    const opt = page.locator('[data-testid=cruise-dest-opt]').filter({ hasText: 'Kochi' }).first();
    await opt.waitFor({ state: 'visible', timeout: 6000 }).catch(() => {}); // ports load from /cruises/options on the first visit
    const seen = await page.evaluate(() => ({ value: document.querySelector('#cruise-destination')?.value, inputs: document.querySelectorAll('#cruise-destination').length,
      expanded: document.querySelector('#cruise-destination')?.getAttribute('aria-expanded'), opts: [...document.querySelectorAll('[data-testid=cruise-dest-opt]')].map(o => o.textContent).slice(0, 5) }));
    check(`${label}: typing "Ko" offers Kochi`, await opt.isVisible().catch(() => false), JSON.stringify(seen));
    await page.screenshot({ path: `${OUT}/shots/cr-${label}-typeahead.png` });
    await opt.click({ timeout: 8000 }).catch(() => {});
    check(`${label}: picking Kochi fills the destination`, (await page.inputValue('#cruise-destination')) === 'Kochi');
    await page.selectOption('#cruise-month', month);
    await page.selectOption('#cruise-nights', '4-6');
    await page.screenshot({ path: `${OUT}/shots/cr-${label}-card.png` });
    await form.locator('button[type=submit]').click(); await settle(page);
    const body = (posts.filter(p => p.url.endsWith('/cruises/search')).pop() || {}).body || '';
    check(`${label}: search sends destination, month and nights`, body.includes('"destination":"Kochi"') && body.includes(`"sail_month":"${month}"`) && body.includes('"nights":"4-6"'), body);
    const sailings = await page.locator('[data-testid=cruise-sailing]').allInnerTexts();
    check(`${label}: results list sailings`, sailings.length > 0, 'none');
    const mon = new Date(`${month}-01T00:00:00`).toLocaleDateString('en-GB', { month: 'short' });
    check(`${label}: every sailing leaves in the month picked`, sailings.every(s => s.includes(` ${mon} ${month.slice(0, 4)}`)), sailings.slice(0, 3).join(' | '));
    check(`${label}: every sailing calls at Kochi`, sailings.every(s => /Kochi/.test(s)), sailings.slice(0, 3).join(' | '));
    const txt = await page.locator('main').innerText();
    const nightsShown = [...txt.matchAll(/ · (\d+) nights?/g)].map(m => +m[1]);
    check(`${label}: every sailing is 4-6 nights`, nightsShown.length > 0 && nightsShown.every(n => n >= 4 && n <= 6), nightsShown.join(','));
    await page.screenshot({ path: `${OUT}/shots/cr-${label}-results.png`, fullPage: label === 'desktop' });
    const sw = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    check(`${label}: no sideways scroll`, sw <= 1, sw);

    // Cruise line narrows the results to that line.
    const pick = lines.find(l => l !== 'All cruise lines');
    await page.selectOption('#cruise-nights', '');
    await page.selectOption('#cruise-line', pick);
    await form.locator('button[type=submit]').click(); await settle(page);
    const names = await page.locator('main .font-semibold.text-brand-navy').allInnerTexts();
    const shown = names.filter(n => lines.includes(n));
    check(`${label}: cruise line filter shows only ${pick}`, shown.length > 0 && shown.every(n => n === pick), [...new Set(shown)].join(', ') || 'none');

    // Select carries the sailing's own date into checkout (the API refuses a mismatched date).
    const first = (await page.locator('[data-testid=cruise-sailing]').first().innerText()).match(/Sails \w+, (\d+ \w+ \d{4})/);
    await page.locator('main button', { hasText: /^Select$/ }).first().click(); await settle(page);
    const stored = await page.evaluate(() => JSON.parse(sessionStorage.getItem('fmt.cruise.checkout.offer') || '{}'));
    const want = first ? new Date(first[1] + ' 00:00').toLocaleDateString('en-CA') : '';
    check(`${label}: checkout gets the sailing's own date`, !!stored.sailDate && stored.sailDate === stored.offer?.sail_date && stored.sailDate === want, `${stored.sailDate} vs ${want}`);
    check(`${label}: cruise pages have no script errors`, !errors.length, errors.join(' | '));
    await ctx.close();
  }
  await browser.close();
  fs.writeFileSync(OUT + '/cruise_search_results.json', JSON.stringify(results, null, 1));
  const failed = results.filter(r => !r.ok).length;
  console.log(`\ncruise search: ${results.length - failed} passed, ${failed} failed`);
  process.exit(failed ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
