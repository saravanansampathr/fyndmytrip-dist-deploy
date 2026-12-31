// Passport upload with auto-check, in a browser (fresh DB from reset_db.sh).
// Uses invented specimen passports from e2e/passport/specimens/.
//  1. Portal, international flight (DEL→DXB): upload a photo, the review card
//     says every check passed, a spelling fix is marked "Edited", "Use these
//     details" fills the passenger (name, DOB, passport no., issue + expiry),
//     and the hold sends passport_scan_id + nationality.
//  2. Portal, insurance abroad: a PDF passport fills the optional fields; the
//     hold sends them. Domestic cover shows no upload.
//  3. Portal, visa: per-applicant upload fills name + number; the application
//     sends passport_scan_id and the dates.
//  4. Domestic flight (DEL→BOM): no passport upload.
//  5. Staff page /passport-uploads: rows linked to booking references, search,
//     details, "View file" opens the file. A customer cannot open the page's API.
//  6. Storefront (guest + signed in): international flight and visa uploads
//     fill the traveller form and the hold carries passport_scan_id.
//  7. Phone (390 px): the review card and the forms have no sideways scroll.
// Screenshots go to RESULTS_DIR/passport/. Env: API_URL, FE_URL, SF_URL.
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const API = process.env.API_URL || 'http://127.0.0.1:8010';
const FE = process.env.FE_URL || 'http://127.0.0.1:8020';
const SF = process.env.SF_URL || 'http://127.0.0.1:8030';
const OUT = path.join(process.env.RESULTS_DIR || 'e2e/results', 'passport');
const SPEC = path.join(__dirname, 'passport', 'specimens');
const EXP = JSON.parse(fs.readFileSync(path.join(SPEC, 'expected.json'), 'utf8'));
fs.mkdirSync(OUT, { recursive: true });
const results = [];
const check = (name, ok, detail = '') => { results.push({ name, ok: !!ok, detail: String(detail).slice(0, 300) }); console.log((ok ? 'PASS ' : 'FAIL ') + name + (ok ? '' : '  -> ' + detail)); };
const d = (n) => new Date(Date.now() + n * 864e5).toISOString().slice(0, 10);

async function call(method, p, token, body) {
  const r = await fetch(API + '/api' + p, { method, headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...(token ? { Authorization: 'Bearer ' + token } : {}) }, body: body ? JSON.stringify(body) : undefined });
  return { status: r.status, j: await r.json().catch(() => ({})) };
}
const login = async (email) => (await call('POST', '/auth/login', null, { email, password: 'password' })).j;

async function context(browser, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 }, ...opts });
  await ctx.route('https://api-demo.fyndmytrip.com/**', async (route) => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    try { const r = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: r, headers: { ...r.headers(), 'access-control-allow-origin': '*' } }); } catch { await route.abort(); }
  });
  await ctx.route(/fonts\.(googleapis|gstatic)\.com|picsum\.photos/, (r) => r.abort());
  // php artisan serve ignores public/.htaccess, which gives /ocr/ its CORS header on the real server.
  await ctx.route(API + '/ocr/**', async (route) => { const r = await route.fetch(); await route.fulfill({ response: r, headers: { ...r.headers(), 'access-control-allow-origin': '*' } }); });
  await ctx.route(SF + '/config.js', (r) => r.fulfill({ contentType: 'application/javascript', body: `window.FMT_CONFIG={apiBase:'${API}/api'}` }));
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
const noSideScroll = (p) => p.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);
// Records POST bodies sent to the API whose path matches re.
function posts(p, re) {
  const seen = [];
  p.on('request', (r) => { if (r.method() === 'POST' && re.test(new URL(r.url()).pathname)) { try { seen.push(JSON.parse(r.postData() || '{}')); } catch { /* multipart */ } } });
  return seen;
}

// Uploads a specimen into the n-th passport box on the page and waits for the review card.
async function upload(p, file, n = 0) {
  const box = p.locator('[data-fpp]').nth(n);
  await box.locator('[data-fpp-file]').setInputFiles(path.join(SPEC, file));
  try { await box.locator('[data-fpp-confirm]').waitFor({ timeout: 90000 }); } catch (e) { await p.screenshot({ path: path.join(OUT, `fail-${file}.png`), fullPage: true }); throw new Error(`${file}: no review card. Box says: ${(await box.innerText().catch(() => '?')).slice(0, 300)}`); }
  return box;
}
const reviewValues = (box) => box.evaluate((b) => Object.fromEntries([...b.querySelectorAll('[name]')].map((i) => [i.name, i.value])));

(async () => {
  const browser = await chromium.launch();
  const errors = [];
  const watch = (p) => { p.on('pageerror', (e) => errors.push(e.message)); p.on('dialog', (dl) => dl.accept()); };
  const admin = (await login('admin@fyndmytrip.com')).token;
  const india = EXP['india-clean.png'], uk = EXP['uk-photo.jpg'], uae = EXP['uae-scan.pdf'];
  let flightRef = null;

  // ------------------------------------------------------------ 1. portal international flight
  {
    const ctx = await context(browser); const p = await ctx.newPage(); watch(p);
    const holds = posts(p, /\/api\/flights\/bookings$/);
    await portalLogin(p, 'customer@fyndmytrip.com');
    await p.goto(FE + '/flights/delhi-to-dubai-flights'); await settle(p);
    if (await p.locator('button').filter({ hasText: /^Search flights$/ }).filter({ visible: true }).count()) await click(p, /^Search flights$/); await click(p, /^Book$/);
    check('flight DEL→DXB: passport upload offered', (await p.locator('[data-testid=passport-upload]').count()) === 1);
    await p.screenshot({ path: path.join(OUT, '01-flight-upload.png') });
    const t0 = Date.now();
    const box = await upload(p, 'india-clean.png');
    check(`flight: passport read on the device in ${((Date.now() - t0) / 1000).toFixed(1)}s`, true);
    const txt = await box.innerText();
    check('flight: review says every check passed', /every check passed/.test(txt), txt.slice(0, 200));
    const v = await reviewValues(box);
    check('flight: review card has the passport details', v.first_name === india.first_name && v.last_name === india.last_name && v.passport_number === india.passport_number && v.dob === india.dob && v.passport_expiry_date === india.passport_expiry_date && v.passport_issue_date === india.passport_issue_date && v.issuing_country === 'IN' && v.nationality === 'IN', JSON.stringify(v));
    check('flight: fields show "Matches passport"', (await box.getByText('✓ Matches passport').count()) >= 5);
    await box.locator('[name=first_name]').fill('PRIYA ANILA');
    check('flight: a corrected field is marked Edited', (await box.getByText('Edited').count()) === 1);
    await p.screenshot({ path: path.join(OUT, '02-flight-review.png'), fullPage: true });
    await box.locator('[data-fpp-confirm]').click();
    await box.locator('[data-fpp-done]').waitFor({ timeout: 15000 });
    await p.waitForTimeout(300);
    const form = { first: await p.inputValue('#first-name-0'), last: await p.inputValue('#last-name-0'), dob: await p.inputValue('#dob-0'), doc: await p.inputValue('#docnum-0'), issue: await p.inputValue('#passport-issue-0'), exp: await p.inputValue('#passport-expiry-0') };
    check('flight: confirmed details fill the passenger form', form.first === 'PRIYA ANILA' && form.last === india.last_name && form.dob === india.dob && form.doc === india.passport_number && form.issue === india.passport_issue_date && form.exp === india.passport_expiry_date, JSON.stringify(form));
    await p.screenshot({ path: path.join(OUT, '03-flight-filled.png'), fullPage: true });
    await p.fill('#contact_email', 'e2e@example.com'); await p.fill('#contact_phone', '9876543210');
    await click(p, /Continue to seats/); await click(p, /Continue to review/);
    for (let i = 0; i < 3 && !holds.length; i++) { const b = p.locator('button').filter({ hasText: /^Pay|Confirm|Hold/ }).filter({ visible: true }).first(); if (await b.count()) { await b.click(); await settle(p, 1500); } }
    const pax = holds.at(-1)?.passengers?.[0] || {};
    check('flight: hold sends passport_scan_id, nationality and issuing country', /^[0-9a-f-]{36}$/.test(pax.passport_scan_id || '') && pax.nationality === 'IN' && pax.passport_country === 'IN' && pax.document_number === india.passport_number, JSON.stringify(pax));
    const scans = (await call('GET', '/admin/passport-scans?q=', admin)).j.data || [];
    const s = scans.find((x) => x.id === pax.passport_scan_id) || {};
    flightRef = s.booking_reference;
    check('flight: upload linked to the booking, kept until 30 days after travel', !!s.booking_reference && s.delete_after > d(40), JSON.stringify({ ref: s.booking_reference, del: s.delete_after }));
    check('flight: the spelling fix is recorded', (s.edited_fields || []).includes('first_name') && s.fields?.first_name === 'PRIYA ANILA', JSON.stringify(s.edited_fields));
    await ctx.close();
  }

  // ------------------------------------------------------------ 2. portal insurance abroad (PDF)
  {
    const ctx = await context(browser); const p = await ctx.newPage(); watch(p);
    const holds = posts(p, /\/api\/insurance\/bookings$/);
    await portalLogin(p, 'customer@fyndmytrip.com');
    await p.goto(FE + '/insurance'); await settle(p);
    await p.click('[data-testid=fhd-ins-open]'); await p.fill('[data-testid=fhd-ins-dob]', '1990-04-12');
    await click(p, /^Search plans$/);
    await click(p, /^(Select|Buy|Choose)/);
    check('insurance abroad: passport upload offered per traveller', (await p.locator('[data-testid=passport-upload]').count()) >= 1);
    const box = await upload(p, 'uae-scan.pdf');
    const v = await reviewValues(box);
    check('insurance: PDF passport read', v.passport_number === uae.passport_number && v.dob === uae.dob, JSON.stringify(v));
    await box.locator('[data-fpp-confirm]').click(); await box.locator('[data-fpp-done]').waitFor();
    // The traveller-rules boxes (DOB, passport number, expiry) are the ones the upload fills.
    const f = { dob: await p.inputValue('#ins-dob-0'), no: await p.inputValue('#ins-passport-0'), exp: await p.inputValue('#ins-passport-expiry-0'), name: await p.inputValue('#passenger-name-0') };
    check('insurance: details filled (name, DOB, passport, expiry)', f.dob === uae.dob && f.no === uae.passport_number && f.exp === uae.passport_expiry_date && f.name === `${uae.first_name} ${uae.last_name}`, JSON.stringify(f));
    await p.screenshot({ path: path.join(OUT, '04-insurance.png'), fullPage: true });
    const email = p.locator('#contact_email'); if (await email.count()) await email.fill('e2e@example.com');
    const phone = p.locator('#contact_phone'); if (await phone.count()) await phone.fill('9876543210');
    for (let i = 0; i < 4 && !holds.length; i++) { const b = p.locator('button').filter({ hasText: /Continue|^Pay|Review/ }).filter({ visible: true }).first(); if (await b.count()) { await b.click(); await settle(p, 1200); } }
    const pax = holds.at(-1)?.passengers?.[0] || {};
    check('insurance: hold sends the passport and its upload id', pax.passport_number === uae.passport_number && /^[0-9a-f-]{36}$/.test(pax.passport_scan_id || '') && pax.nationality === 'AE', JSON.stringify(pax));
    await ctx.close();
  }

  // ------------------------------------------------------------ 3. portal visa
  {
    const ctx = await context(browser); const p = await ctx.newPage(); watch(p);
    const apps = posts(p, /\/api\/visa\/\d+\/applications$/);
    await portalLogin(p, 'customer@fyndmytrip.com');
    await p.goto(FE + '/visa'); await settle(p);
    await p.fill('main input', 'Thailand'); await p.waitForTimeout(1200);
    await click(p, /^Apply now$/);
    await p.fill('input[aria-label="Travel date"]', d(30));
    check('visa: passport upload under the applicant', (await p.locator('[data-testid=passport-upload]').count()) === 1);
    const box = await upload(p, 'uk-photo.jpg');
    await box.locator('[data-fpp-confirm]').click(); await box.locator('[data-fpp-done]').waitFor();
    const name = await p.inputValue('input[placeholder="Full name (as on passport)"]'), no = await p.inputValue('input[placeholder="Passport no."]');
    check('visa: name and passport number filled', name === `${uk.first_name} ${uk.last_name}` && no === uk.passport_number, `${name} / ${no}`);
    check('visa: DOB and passport dates filled in the applicant boxes', (await p.inputValue('input[aria-label="Applicant 1 Date of birth"]')) === uk.dob && (await p.inputValue('input[aria-label="Applicant 1 Passport expiry *"]')) === uk.passport_expiry_date);
    await p.screenshot({ path: path.join(OUT, '05-visa.png'), fullPage: true });
    await click(p, /Continue to payment/);
    const a = apps.at(-1)?.applicants?.[0] || {};
    check('visa: application sends upload id, dates and issuing country', /^[0-9a-f-]{36}$/.test(a.passport_scan_id || '') && a.passport_expiry_date === uk.passport_expiry_date && a.date_of_birth === uk.dob && a.passport_country === 'GB', JSON.stringify(a));
    await ctx.close();
  }

  // ------------------------------------------------------------ 4. domestic flight: no upload
  {
    const ctx = await context(browser); const p = await ctx.newPage(); watch(p);
    await portalLogin(p, 'customer@fyndmytrip.com');
    await p.goto(FE + '/flights'); await settle(p);
    if (await p.locator('button').filter({ hasText: /^Search flights$/ }).filter({ visible: true }).count()) await click(p, /^Search flights$/); await click(p, /^Book$/);
    check('domestic flight DEL→BOM: no passport upload', (await p.locator('[data-testid=passport-upload]').count()) === 0);
    await ctx.close();
  }

  // ------------------------------------------------------------ 5. staff page
  {
    const ctx = await context(browser); const p = await ctx.newPage(); watch(p);
    await portalLogin(p, 'admin@fyndmytrip.com');
    await p.goto(FE + '/passport-uploads'); await settle(p, 1200);
    const rows = await p.locator('[data-testid=pp-row]').count();
    check('staff: Passport uploads page lists the uploads', rows >= 3, rows);
    check('staff: menu has Passport uploads', (await p.locator('a', { hasText: 'Passport uploads' }).count()) >= 1);
    if (flightRef) { await p.fill('[data-testid=pp-search]', flightRef); await settle(p, 900); check('staff: search by booking reference', (await p.locator('[data-testid=pp-row]').count()) === 1); }
    await p.locator('[data-testid=pp-row] button', { hasText: 'Details' }).first().click();
    const det = await p.locator('[data-testid=pp-row]').first().innerText();
    check('staff: details show the passport fields', /Passport no\.[\s\S]*Expires[\s\S]*Nationality/.test(det) && (!flightRef || det.includes(EXP['india-clean.png'].passport_number)), det.slice(0, 300));
    const [pop] = await Promise.all([p.waitForEvent('popup', { timeout: 10000 }).catch(() => null), p.locator('[data-testid=pp-view]').first().click()]);
    check('staff: View file opens the passport file', !!pop && /^blob:/.test(pop.url()), pop && pop.url());
    await p.screenshot({ path: path.join(OUT, '06-staff.png'), fullPage: true });
    const cust = (await login('customer@fyndmytrip.com')).token;
    check('staff list is closed to customers', (await call('GET', '/admin/passport-scans', cust)).status === 403);
    await ctx.close();
  }

  // ------------------------------------------------------------ 6. storefront
  for (const guest of [true, false]) {
    const ctx = await context(browser); const p = await ctx.newPage(); watch(p);
    const holds = posts(p, /\/api\/flights\/(guest-)?bookings$/);
    await p.goto(`${SF}/#/?s=flight`); await p.waitForSelector('form[data-search]');
    await p.fill('form[data-search] [name=destination]', 'DXB');
    await p.click('form[data-search] button[type=submit]');
    await p.waitForSelector('[data-select]', { timeout: 20000 });
    await p.locator('[data-select]').first().click(); await p.waitForSelector('[data-continue]');
    await p.locator('[data-continue]').first().click(); await p.waitForSelector('form[data-trav]');
    if (!guest) { await p.fill('[name=login_email]', 'customer@fyndmytrip.com'); await p.fill('[name=login_password]', 'password'); await p.click('[data-login]'); await p.waitForSelector('.signed'); }
    const tag = guest ? 'storefront guest' : 'storefront signed in';
    // The upload box is added once the offer's route is known; give it a moment.
    await p.waitForSelector('[data-pp-slot] [data-fpp]', { timeout: 10000 }).catch(() => {});
    check(`${tag}: international flight offers the upload`, (await p.locator('[data-pp-slot] [data-fpp]').count()) === 1);
    const box = await upload(p, 'india-clean.png');
    await box.locator('[data-fpp-confirm]').click(); await box.locator('[data-fpp-done]').waitFor();
    const pax = p.locator('[data-pax="0"]');
    const got = { first: await pax.locator('[name=first_name]').inputValue(), doc: await pax.locator('[name=document_number]').inputValue(), dob: await pax.locator('[name=dob]').inputValue(), exp: await pax.locator('[name=passport_expiry_date]').inputValue(), title: await pax.locator('select[name=title]').inputValue(), genderBox: await pax.locator('select[name=gender]').count() };
    check(`${tag}: details filled in, title from the passport, no gender box`, got.first === india.first_name && got.doc === india.passport_number && got.dob === india.dob && got.exp === india.passport_expiry_date && got.title === 'Ms' && got.genderBox === 0, JSON.stringify(got));
    await p.screenshot({ path: path.join(OUT, `07-${guest ? 'sf-guest' : 'sf-member'}.png`), fullPage: true });
    await p.fill('[name=contact_email]', 'e2e@example.com');
    if (guest) await p.fill('[name=guest_name]', 'Priya Sharma').catch(() => {});
    await p.click('form[data-trav] button[type=submit]'); await settle(p, 1500);
    const h = holds.at(-1)?.passengers?.[0] || {};
    check(`${tag}: hold sends passport_scan_id + passport fields`, /^[0-9a-f-]{36}$/.test(h.passport_scan_id || '') && h.document_number === india.passport_number && h.nationality === 'IN' && h.document_type === 'passport', JSON.stringify(h));
    check(`${tag}: booking held, on to payment`, /#\/payment\//.test(p.url()), p.url());
    await ctx.close();
  }
  // storefront domestic flight: no upload
  {
    const ctx = await context(browser); const p = await ctx.newPage(); watch(p);
    await p.goto(`${SF}/#/?s=flight`); await p.waitForSelector('form[data-search]');
    await p.click('form[data-search] button[type=submit]'); await p.waitForSelector('[data-select]', { timeout: 20000 });
    await p.locator('[data-select]').first().click(); await p.waitForSelector('[data-continue]');
    await p.locator('[data-continue]').first().click(); await p.waitForSelector('form[data-trav]');
    check('storefront domestic flight: no upload, no passport fields', (await p.locator('[data-pp-slot]').count()) === 0 && (await p.locator('[name=document_number]').count()) === 0);
    await ctx.close();
  }

  // ------------------------------------------------------------ 7. phone
  {
    const ctx = await context(browser, { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true }); const p = await ctx.newPage(); watch(p);
    await portalLogin(p, 'customer@fyndmytrip.com');
    await p.goto(FE + '/flights/delhi-to-dubai-flights'); await settle(p);
    // On a phone the route page opens with the results (search form folded away).
    if (await p.locator('button').filter({ hasText: /^Search flights$/ }).filter({ visible: true }).count()) await click(p, /^Search flights$/);
    await click(p, /^Book$/);
    check('phone portal: upload box fits', await noSideScroll(p));
    const box = await upload(p, 'india-clean.png');
    check('phone portal: review card has no sideways scroll', await noSideScroll(p));
    await box.scrollIntoViewIfNeeded(); await p.screenshot({ path: path.join(OUT, '08-phone-review.png'), fullPage: true });
    await box.locator('[data-fpp-confirm]').click(); await box.locator('[data-fpp-done]').waitFor();
    check('phone portal: filled form has no sideways scroll', await noSideScroll(p));
    await p.goto(`${SF}/#/?s=visa`); await p.waitForSelector('form[data-search]');
    await p.fill('form[data-search] [name=q]', 'Thailand');
    await p.click('form[data-search] button[type=submit]'); await p.waitForSelector('[data-select]', { timeout: 20000 });
    await p.locator('[data-select]').first().click(); await p.waitForSelector('[data-continue]');
    await p.locator('[data-continue]').first().click(); await p.waitForSelector('form[data-trav]');
    const vb = await upload(p, 'uk-photo.jpg');
    check('phone storefront visa: review card has no sideways scroll', await noSideScroll(p));
    await vb.locator('[data-fpp-confirm]').click(); await vb.locator('[data-fpp-done]').waitFor();
    const nm = await p.locator('[data-pax="0"] [name=name]').inputValue(), no = await p.locator('[data-pax="0"] [name=passport_number]').inputValue();
    check('phone storefront visa: applicant filled', nm === `${uk.first_name} ${uk.last_name}` && no === uk.passport_number, `${nm} / ${no}`);
    await p.screenshot({ path: path.join(OUT, '09-phone-sf-visa.png'), fullPage: true });
    await ctx.close();
  }

  check('no JavaScript errors', errors.length === 0, errors.join(' | '));
  await browser.close();
  fs.writeFileSync(path.join(OUT, 'results.json'), JSON.stringify(results, null, 1));
  const failed = results.filter((r) => !r.ok);
  console.log(`\n${results.length - failed.length}/${results.length} passed`);
  process.exit(failed.length ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
