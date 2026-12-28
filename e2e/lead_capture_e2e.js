const { chromium } = require('playwright');
// Dec 22 release (l): insurance type and home country, the visa popup (listed cards stay in
// place), "Email me this checklist", quick sign-up at visa Apply (code from the mail log),
// the holiday "Download PDF" details form, CRM → Leads. Desktop and phone.
// Needs: fresh DB (reset_db.sh), API with MAIL_MAILER=log (the code is read from the log).
const fs = require('fs');
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.', LOG = (process.env.BACKEND_DIR || 'backend') + '/storage/logs/laravel.log';
fs.mkdirSync(OUT + '/shots', { recursive: true });
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 400) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const SLUG = 'goa-beach-escape-north-south-goa';
const settle = async p => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(600); };
const PHONE = { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 };

async function session(browser, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 }, acceptDownloads: true, ...opts });
  const page = await ctx.newPage(); const errors = []; const posts = [];
  page.on('pageerror', e => errors.push(e.message));
  await page.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    if (req.method() === 'POST') posts.push({ url: req.url(), body: req.postData() });
    try { const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
  });
  return { ctx, page, errors, posts };
}
const lastCode = email => { const t = fs.existsSync(LOG) ? fs.readFileSync(LOG, 'utf8') : ''; const i = t.lastIndexOf(email); const m = i >= 0 ? t.slice(i, i + 4000).match(/code is (\d{6})/) : null; return m && m[1]; };
const leads = async () => { const t = (await (await fetch(API + '/api/auth/login', { method: 'POST', headers: { 'content-type': 'application/json', accept: 'application/json' }, body: JSON.stringify({ email: 'admin@fyndmytrip.com', password: 'password' }) })).json()).token;
  return (await (await fetch(API + '/api/leads?per_page=100', { headers: { accept: 'application/json', authorization: 'Bearer ' + t } })).json()).data || []; };

(async () => {
  const browser = await chromium.launch();
  for (const [label, opts] of [['desktop', {}], ['phone', PHONE]]) {
    // ---- insurance: type, from, to
    { const { ctx, page, errors, posts } = await session(browser, opts);
      await page.goto(FE + '/insurance'); await settle(page);
      check(`${label}: insurance shows 5 insurance types`, (await page.locator('[data-testid^=ins-plan-]').count()) === 5);
      check(`${label}: insurance From is India`, (await page.inputValue('#insurance-origin')) === 'India');
      await page.click('[data-testid=ins-plan-student]');
      await page.click('[data-testid=fhd-ins-open]'); await page.fill('[data-testid=fhd-ins-dob]', '2003-05-10'); await page.click('.fhd-ins-done');
      await page.locator('form:has([data-testid=fhd-ins-plan]) button[type=submit]').click(); await settle(page);
      const body = (posts.find(p => p.url.endsWith('/insurance/search')) || {}).body || '';
      check(`${label}: insurance search sends student and India`, body.includes('"plan_type":"student"') && body.includes('"origin_country":"India"'), body);
      check(`${label}: insurance results show Student`, /Student/.test(await page.locator('body').innerText()));
      await page.click('[data-testid=ins-plan-annual_multi_trip]');
      const s = await page.inputValue('#insurance-trip-start'), e = await page.inputValue('#insurance-trip-end');
      const want = new Date(s + 'T00:00:00'); want.setFullYear(want.getFullYear() + 1); want.setDate(want.getDate() - 1);
      check(`${label}: annual multi-trip covers one year`, e === `${want.getFullYear()}-${String(want.getMonth() + 1).padStart(2, '0')}-${String(want.getDate()).padStart(2, '0')}`, `${s} -> ${e}`);
      await page.screenshot({ path: `${OUT}/shots/lc-${label}-insurance.png` });
      check(`${label}: insurance page has no script errors`, !errors.length, errors.join(' | '));
      await ctx.close(); }

    // ---- visa: listed card details in the popup without moving the grid; checklist; quick sign-up
    { const { ctx, page, errors } = await session(browser, opts);
      await page.goto(FE + '/visa'); await settle(page);
      const cards = page.locator('[data-testid=fsp-visa-card]'); const n = await cards.count();
      const pos = async () => (await cards.evaluateAll(cs => cs.map(c => { const r = c.getBoundingClientRect(); return Math.round(r.left) + ',' + Math.round(r.top + scrollY); }))).join(' ');
      const before = await pos(); await cards.nth(Math.min(1, n - 1)).getByRole('button', { name: /Details/ }).click(); await page.waitForTimeout(600);
      check(`${label}: visa details open in the popup`, await page.locator('[data-testid=fsp-visa-info]').isVisible());
      check(`${label}: visa cards stay in place when details open`, before === await pos(), `${before} / ${await pos()}`);
      check(`${label}: visa popup shows facts, price and Apply`, (await page.locator('.fsp-vi-facts > div').count()) >= 3 && await page.locator('[data-testid=fsp-vi-apply]').isVisible());
      await page.screenshot({ path: `${OUT}/shots/lc-${label}-visa-popup.png` });
      const email = `lc-${label}@example.com`;
      await page.click('[data-testid=visa-checklist-email]');
      await page.fill('[data-testid=flc-name]', 'Checklist Tester'); await page.fill('[data-testid=flc-email]', email);
      await page.click('[data-testid=flc-sheet] [data-testid=flc-submit]'); await page.waitForTimeout(1200);
      check(`${label}: checklist emailed`, /emailed the .* visa checklist/.test(await page.locator('[data-testid=flc-sheet]').innerText()));
      await page.locator('[data-testid=flc-sheet] .flc-btn').click(); await page.keyboard.press('Escape');
      // Apply on a listed visa without an account: quick sign-up, code from the mail log, then the application form.
      const before2 = await pos();
      await cards.first().getByRole('button', { name: /Apply now/ }).click(); await page.waitForTimeout(500);
      check(`${label}: visa Apply opens in the popup`, await page.locator('[data-testid=fsp-visa-info][data-mode=apply]').isVisible());
      check(`${label}: visa cards stay in place when Apply opens`, before2 === await pos(), `${before2} / ${await pos()}`);
      const qs = page.locator('[data-testid=visa-quick-signup]');
      check(`${label}: visa Apply offers the quick sign-up`, await qs.isVisible());
      const su = `signup-${label}-${Date.now()}@example.com`;
      await qs.locator('[data-testid=flc-name]').fill('Quick Signup'); await qs.locator('[data-testid=flc-email]').fill(su); await qs.locator('.flc-phone input').fill(label === 'desktop' ? '9876500011' : '9876500022');
      await qs.locator('[data-testid=flc-submit]').click(); await page.waitForTimeout(1500);
      const code = lastCode(su);
      check(`${label}: sign-up code sent by email`, !!code, 'no code in the mail log');
      if (code) { await qs.locator('[data-testid=flc-code]').fill(code); await qs.locator('[data-testid=flc-submit]').click(); await settle(page); }
      // Signing in and opening the form can take a few seconds on a busy runner: wait for it.
      check(`${label}: after the code the visa application form opens`, await page.locator('[data-testid=visa-apply]').first().waitFor({ state: 'visible', timeout: 15000 }).then(() => true).catch(() => false));
      await page.screenshot({ path: `${OUT}/shots/lc-${label}-visa-apply.png` });
      check(`${label}: visa page has no script errors`, !errors.length, errors.join(' | '));
      await ctx.close(); }

    // ---- holiday: Download PDF asks a visitor for details, emails and downloads
    { const { ctx, page, errors } = await session(browser, opts);
      await page.goto(`${FE}/packages/${SLUG}`); await settle(page);
      await page.click('[data-testid=hol-download]');
      check(`${label}: Download PDF opens the details form`, await page.locator('[data-testid=flc-sheet]').isVisible());
      await page.fill('[data-testid=flc-name]', 'Holiday Tester'); await page.fill('[data-testid=flc-email]', `hol-${label}@example.com`); await page.locator('.flc-phone input').fill('9876543210');
      check(`${label}: offers box starts unticked`, !(await page.isChecked('[data-testid=flc-consent]')));
      const [dl] = await Promise.all([page.waitForEvent('download', { timeout: 15000 }).catch(() => null), page.click('[data-testid=flc-submit]')]);
      check(`${label}: itinerary PDF downloads`, dl && /itinerary\.pdf$/.test(dl.suggestedFilename()), dl && dl.suggestedFilename());
      check(`${label}: itinerary email confirmed`, /Itinerary sent to/.test(await page.locator('[data-testid=flc-sheet]').innerText()));
      await page.screenshot({ path: `${OUT}/shots/lc-${label}-holiday-download.png` });
      check(`${label}: package page has no script errors`, !errors.length, errors.join(' | '));
      await ctx.close(); }
  }
  // ---- CRM: every lead with its source
  const ls = await leads();
  const by = s => ls.filter(l => l.source === s).length;
  check('CRM Leads lists the checklist, apply and holiday leads', by('visa_checklist') >= 2 && by('visa_apply') >= 2 && by('holiday_itinerary') >= 2, JSON.stringify({ visa_checklist: by('visa_checklist'), visa_apply: by('visa_apply'), holiday_itinerary: by('holiday_itinerary') }));
  check('no lead agreed to offers without ticking the box', ls.every(l => !l.marketing_consent));
  await browser.close();
  fs.writeFileSync(OUT + '/lead_capture_results.json', JSON.stringify(results, null, 1));
  const failed = results.filter(r => !r.ok).length;
  console.log(`\nlead capture: ${results.length - failed} passed, ${failed} failed`);
  process.exit(failed ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
