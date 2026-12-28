const { chromium } = require('playwright');
// Find my booking (Dec 26 2026): a guest books a flight, asks for a link with booking ID + email,
// opens the emailed one-time link, downloads the e-ticket, checks the cancellation charges and
// cancels. The link works once. The sign-in page links to the page. Desktop and phone.
// Needs: fresh DB (reset_db.sh), API with MAIL_MAILER=log (the link is read from the log).
const fs = require('fs');
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.', LOG = (process.env.BACKEND_DIR || 'backend') + '/storage/logs/laravel.log';
fs.mkdirSync(OUT + '/shots', { recursive: true });
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 400) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const settle = async p => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(600); };
const PHONE = { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 };

async function session(browser, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 }, acceptDownloads: true, ...opts });
  const page = await ctx.newPage(); const errors = [];
  page.on('pageerror', e => errors.push(e.message));
  await page.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    try { const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
  });
  return { ctx, page, errors };
}

async function call(method, path, body, token) {
  const headers = { accept: 'application/json', 'content-type': 'application/json' };
  if (token) headers.authorization = 'Bearer ' + token;
  const r = await fetch(API + '/api' + path, { method, headers, body: body ? JSON.stringify(body) : undefined });
  let j = {}; try { j = await r.json(); } catch (e) { /* empty */ }
  return { status: r.status, json: j };
}

// A paid, ticketed guest flight booking made through the API (the booking flow itself is tested elsewhere).
async function guestBooking(email) {
  const date = new Date(Date.now() + 14 * 864e5).toISOString().slice(0, 10);
  const offer = (await call('POST', '/flights/search', { origin: 'DEL', destination: 'BOM', departure_date: date })).json.data.legs[0].offers[0];
  const hold = await call('POST', '/flights/guest-bookings', {
    legs: [{ supplier_code: offer.supplier_code, external_id: offer.external_id, segments: offer.segments }],
    travel_date: date, guest_name: 'Meera Iyer', guest_email: email, guest_phone: '9000000077',
    contact_email: email, contact_phone: '9000000077',
    passengers: [{ first_name: 'Meera', last_name: 'Iyer', gender: 'female' }],
  });
  const id = hold.json.data.id, t = hold.json.token;
  await call('POST', `/flights/bookings/${id}/confirm`, { wallet_amount: 0 }, t);
  await call('POST', '/payments/checkout', { booking_id: id, method: 'upi' }, t);
  const paid = await call('POST', `/flights/bookings/${id}/pay`, { method: 'upi', fmt_checked: true }, t);
  return paid.json.data;
}

const lastLink = () => {
  const t = fs.existsSync(LOG) ? fs.readFileSync(LOG, 'utf8') : '';
  const all = [...t.matchAll(/\/manage-booking\?t=([A-Za-z0-9]{48})/g)];
  return all.length ? all[all.length - 1][1] : null;
};

(async () => {
  const browser = await chromium.launch();
  for (const [label, opts] of [['desktop', {}], ['phone', PHONE]]) {
    const email = `meera.${label}@example.test`;
    const b = await guestBooking(email);
    check(`${label}: guest booking is ticketed`, b && b.status === 'ticketed', JSON.stringify(b || {}).slice(0, 200));
    const code = b.booking_code;
    const { ctx, page, errors } = await session(browser, opts);

    await page.goto(FE + '/login'); await settle(page);
    check(`${label}: sign-in page links to Find my booking`, (await page.locator('[data-testid=find-my-booking]').count()) === 1);
    await page.click('[data-testid=find-my-booking]'); await settle(page);
    check(`${label}: Find my booking page opens`, (await page.locator('[data-testid=manage-booking]').count()) === 1 && /Find my booking/.test(await page.locator('body').innerText()));

    // Wrong email: same answer, no link.
    const before = lastLink();
    await page.fill('[data-testid=mb-booking]', code); await page.fill('[data-testid=mb-email]', 'nobody@example.test');
    await page.click('[data-testid=mb-send]'); await page.waitForSelector('[data-testid=mb-sent]');
    const generic = await page.locator('[data-testid=mb-sent]').innerText();
    check(`${label}: wrong email sends no link`, lastLink() === before);

    await page.fill('[data-testid=mb-email]', email.toUpperCase());
    await page.click('[data-testid=mb-send]'); await settle(page);
    check(`${label}: right email gets the same answer`, (await page.locator('[data-testid=mb-sent]').innerText()) === generic);
    const token = lastLink();
    check(`${label}: a one-time link is emailed`, token && token !== before, token);
    await page.screenshot({ path: `${OUT}/shots/mb-${label}-form.png` });

    await page.goto(FE + '/manage-booking?t=' + token); await settle(page);
    const text = await page.locator('body').innerText();
    check(`${label}: link opens the booking`, text.includes(code) && /Your booking/.test(text), text.slice(0, 300));
    check(`${label}: the token leaves the address bar`, !page.url().includes('t='), page.url());
    check(`${label}: contact email is masked`, !text.includes(email), '');
    await page.screenshot({ path: `${OUT}/shots/mb-${label}-booking.png` });

    const [dl] = await Promise.all([page.waitForEvent('download', { timeout: 20000 }).catch(() => null), page.click('[data-testid=mb-ticket]')]);
    check(`${label}: e-ticket downloads`, dl && /\.pdf$/.test(dl.suggestedFilename()), dl && dl.suggestedFilename());

    await page.click('[data-testid=mb-quote]'); await settle(page);
    check(`${label}: cancellation charges are shown`, /You get back/.test(await page.locator('[data-testid=mb-cancel-card]').innerText()));
    await page.click('[data-testid=mb-cancel]'); await settle(page); await page.waitForTimeout(800);
    const after = await page.locator('body').innerText();
    check(`${label}: booking is cancelled`, /Booking cancelled/.test(after) && /Cancelled/.test(after), after.slice(0, 400));
    await page.screenshot({ path: `${OUT}/shots/mb-${label}-cancelled.png` });

    const again = await call('POST', '/manage-booking/open', { token });
    check(`${label}: the link works only once`, again.status === 410, again.status);
    check(`${label}: no script errors`, !errors.length, errors.join(' | '));
    await ctx.close();
  }
  await browser.close();
  fs.writeFileSync(OUT + '/manage_booking_results.json', JSON.stringify(results, null, 1));
  const failed = results.filter(r => !r.ok).length;
  console.log(`find my booking: ${results.length - failed} passed, ${failed} failed`);
  process.exit(failed ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
