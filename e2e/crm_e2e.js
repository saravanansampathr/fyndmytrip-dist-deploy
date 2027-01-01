const { chromium } = require('playwright');
// CRM lead to cash (Jan 2027): Leads list with View details, one lead (call, prospect, payment
// link with GST on our service charge only), the customer payment page (demo: simulated payment),
// paid link -> confirmed booking, Payment requests page. Desktop and phone.
// Needs: fresh DB (reset_db.sh), API started by booking-tests.yml (simulated payments allowed).
const fs = require('fs');
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
fs.mkdirSync(OUT + '/shots', { recursive: true });
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 400) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const PHONE = { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 };
const ADMIN = 'admin@fyndmytrip.com';

async function call(method, path, body, token) {
  const headers = { accept: 'application/json', 'content-type': 'application/json' };
  if (token) headers.authorization = 'Bearer ' + token;
  const r = await fetch(API + '/api' + path, { method, headers, body: body ? JSON.stringify(body) : undefined });
  let j = {}; try { j = await r.json(); } catch (e) { /* not json */ }
  return { status: r.status, json: j };
}
async function context(browser, opts) {
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 }, ...opts });
  const page = await ctx.newPage(); const errors = [];
  page.setDefaultTimeout(12000);
  page.on('pageerror', e => errors.push(e.message));
  await page.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    try {
      const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers });
      await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } });
    } catch (e) { await route.abort(); }
  });
  return { ctx, page, errors };
}
async function signIn(page) {
  await page.goto(FE + '/login');
  await page.fill('input[type=email]', ADMIN);
  await page.fill('input[type=password]', 'password');
  await Promise.all([page.waitForLoadState('networkidle'), page.click('button[type=submit]')]);
  await page.waitForTimeout(800);
}
const settle = async p => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(700); };

(async () => {
  const browser = await chromium.launch();
  const token = (await call('POST', '/auth/login', { email: ADMIN, password: 'password' })).json.token;
  check('admin signs in to the API', !!token);

  for (const [label, opts] of [['desktop', {}], ['phone', PHONE]]) {
    const name = label === 'desktop' ? 'Asha Visa' : 'Ravi Phone';
    let lead = await call('POST', '/visa-checklists/th', { name, email: `${label}.lead@example.com`, phone: '+919840594820', marketing_consent: true });
    if (lead.status >= 300) lead = await call('POST', '/leads', { name, email: `${label}.lead@example.com`, phone: '+919840594820', subject: 'Thailand', module: 'visa' }, token);
    check(`${label}: a lead comes in`, lead.status < 300, JSON.stringify(lead.json).slice(0, 200));

    const { ctx, page, errors } = await context(browser, opts);
    await signIn(page);
    await page.goto(FE + '/admin/leads'); await settle(page);
    const row = page.locator('tr[data-id]', { hasText: name }).first();
    check(`${label}: Leads list shows the lead with a stage`, await row.isVisible() && /New/.test(await row.innerText()), await page.locator('body').innerText().catch(() => ''));
    check(`${label}: every lead has View details`, await row.locator('text=View details').count() === 1);
    await page.screenshot({ path: `${OUT}/shots/crm-${label}-1-leads.png`, fullPage: label === 'desktop' });

    await row.locator('text=View details').click(); await settle(page);
    check(`${label}: View details opens the lead`, /\/admin\/leads\/\d+$/.test(page.url()) && await page.locator('text=What the lead gave').isVisible(), page.url());
    const leadId = Number(page.url().split('/').pop());
    await page.selectOption('#n-k', 'call'); await page.fill('#n-b', 'Called: 2 travellers, tourist visa.'); await page.click('#n-save'); await settle(page);
    check(`${label}: logging a call moves the lead to Contacted`, /Contacted/.test(await page.locator('#cr-top').innerText()));
    await page.click('[data-act=convert]'); await page.click('#c-go'); await settle(page);
    check(`${label}: Make a prospect`, /Prospect/.test(await page.locator('#cr-top').innerText()));
    await page.screenshot({ path: `${OUT}/shots/crm-${label}-2-lead.png`, fullPage: true });

    await page.click('[data-act=pay]'); await page.waitForSelector('#f-go');
    await page.selectOption('#f-mod', 'visa'); await page.fill('#f-t', 'Thailand tourist visa, 2 travellers'); await page.fill('#f-px', '2');
    await page.fill('#f-pt', '6000'); await page.fill('#f-pl', 'Embassy visa fee'); await page.fill('#f-fee', '1500');
    await page.uncheck('#f-sw');
    const sum = await page.locator('#f-sum').innerText();
    check(`${label}: the form works GST out on our charge only`, sum.includes('7,770.00') && sum.includes('270.00'), sum);
    await page.screenshot({ path: `${OUT}/shots/crm-${label}-3-payment-form.png`, fullPage: true });
    await page.click('#f-go'); await settle(page);
    const panelText = await page.locator('#cr-panel').innerText().catch(() => '');
    check(`${label}: the payment link is made and emailed`, /Payment link PR/.test(panelText) && /Email: sent/.test(panelText), panelText.slice(0, 300));
    check(`${label}: the lead is now Payment requested`, /Payment requested/.test(await page.locator('#cr-top').innerText()));
    await page.screenshot({ path: `${OUT}/shots/crm-${label}-4-link-made.png`, fullPage: true });

    const list = await call('GET', `/payment-requests?lead_id=${leadId}`, null, token);
    const pr = (list.json.data || [])[0] || {};
    const detail = await call('GET', `/payment-requests/${pr.id}`, null, token);
    const payUrl = (detail.json.data || {}).pay_url || '';
    const payPath = payUrl.replace(/^https?:\/\/[^/]+/, '');
    check(`${label}: the link goes to /pay/<key>`, /^\/pay\/[A-Za-z0-9]{40}$/.test(payPath), payUrl);

    // The customer, not signed in.
    const cust = await context(browser, opts);
    await cust.page.goto(FE + payPath); await settle(cust.page);
    const payText = await cust.page.locator('body').innerText();
    check(`${label}: the customer sees the embassy fee with no GST, our charge and GST`, payText.includes('Embassy visa fee (paid on your behalf, no GST)') && payText.includes('Service charge') && payText.includes('7,770.00'), payText.slice(0, 500));
    await cust.page.screenshot({ path: `${OUT}/shots/crm-${label}-5-pay-page.png`, fullPage: true });
    await cust.page.click('[data-testid=crm-pay]');
    await cust.page.waitForSelector('[data-testid=crm-pay-done]', { timeout: 15000 }).catch(() => {});
    const done = await cust.page.locator('body').innerText();
    check(`${label}: paying confirms the booking`, /Paid/.test(done) && /FMTVI|FMT/.test(done), done.slice(0, 400));
    await cust.page.screenshot({ path: `${OUT}/shots/crm-${label}-6-paid.png`, fullPage: true });
    check(`${label}: payment page has no script errors`, !cust.errors.length, cust.errors.join(' | '));
    await cust.ctx.close();

    const after = await call('GET', `/leads/${leadId}`, null, token);
    check(`${label}: the lead is Won with its booking`, after.json.data && after.json.data.stage === 'won' && after.json.data.booking && after.json.data.booking.status === 'confirmed', JSON.stringify(after.json.data && after.json.data.booking));

    await page.goto(FE + '/payment-requests'); await settle(page);
    await page.click('.cr-tab[data-s=paid]'); await settle(page);
    check(`${label}: Payment requests lists the paid link`, /Paid/.test(await page.locator('#cr-list').innerText()) && (await page.locator('#cr-list').innerText()).includes(pr.code || 'PR'));
    await page.screenshot({ path: `${OUT}/shots/crm-${label}-7-payment-requests.png`, fullPage: label === 'desktop' });
    check(`${label}: staff pages have no script errors`, !errors.length, errors.join(' | '));
    await ctx.close();
  }

  await browser.close();
  fs.writeFileSync(`${OUT}/crm_results.json`, JSON.stringify(results, null, 1));
  const failed = results.filter(r => !r.ok).length;
  console.log(`\n${results.length - failed}/${results.length} passed`);
  process.exit(failed ? 1 : 0);
})().catch(e => { console.error('Error:', e); process.exit(1); });
