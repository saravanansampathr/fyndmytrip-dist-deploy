const { chromium, devices } = require('playwright');
// B2B partner's price to their customer (Dec 27 2026): at checkout an agent sees the
// FyndMyTrip price, their markup (editable for this booking) and a discount taken from
// the markup only; the customer price follows. A direct customer never sees the card.
// The bookings list offers the ticket without the fare to the agent only.
// Needs: fresh DB (reset_db.sh), API at API_URL, built site at FE_URL.
const fs = require('fs');
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
fs.mkdirSync(OUT + '/shots', { recursive: true });
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 400) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const AGENT = 'agent@acmetravel.fyndmytrip.com', CUSTOMER = 'customer@fyndmytrip.com';

async function call(method, path, body, token) {
  const headers = { accept: 'application/json', 'content-type': 'application/json' };
  if (token) headers.authorization = 'Bearer ' + token;
  const r = await fetch(API + '/api' + path, { method, headers, body: body ? JSON.stringify(body) : undefined });
  let j = {}; try { j = await r.json(); } catch (e) { /* not json */ }
  return { status: r.status, json: j, type: r.headers.get('content-type') || '' };
}

async function session(browser, email, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 }, ...opts });
  const page = await ctx.newPage(); const st = { errors: [], holds: [] };
  page.on('pageerror', e => st.errors.push(e.message));
  page.on('dialog', d => d.accept());
  await page.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    try {
      const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers });
      await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } });
    } catch (e) { await route.abort(); }
  });
  await page.goto(FE + '/login');
  await page.fill('input[type=email]', email);
  await page.fill('input[type=password]', 'password');
  await Promise.all([page.waitForLoadState('networkidle'), page.click('button[type=submit]')]);
  await page.waitForTimeout(800);
  return { ctx, page, st };
}
async function click(page, re) {
  await page.locator('button').filter({ hasText: re }).filter({ visible: true }).first().click();
  await page.waitForLoadState('networkidle'); await page.waitForTimeout(800);
}
const fillIf = async (page, sel, v) => { const l = page.locator(sel); if (await l.count()) await l.first().fill(v); };
const num = s => parseFloat(String(s).replace(/[^\d.]/g, ''));

// Flight search to the review & pay step (the booking is held there).
async function toReview(page) {
  await page.goto(FE + '/flights'); await page.waitForLoadState('networkidle');
  await click(page, /^Search flights$/);
  await click(page, /^Book$/);
  await fillIf(page, '#contact_email', 'e2e@example.com'); await fillIf(page, '#contact_phone', '9876543210');
  await page.fill('#first-name-0', 'Asha'); await page.fill('#last-name-0', 'Rao');
  await click(page, /Continue to seats/);
  await click(page, /Continue to review/);
  await page.waitForTimeout(1200);
}

(async () => {
  const browser = await chromium.launch();
  const agentToken = (await call('POST', '/auth/login', { email: AGENT, password: 'password' })).json.token;
  check('agent signs in (API)', !!agentToken);
  // A markup rule of ₹100 per booking, like the partner's default.
  const rule = await call('POST', '/own-markup-rules', { rule_type: 'fixed_per_booking', value: 100, name: 'Default' }, agentToken);
  check('agent has a ₹100 markup rule', rule.status === 201, JSON.stringify(rule.json).slice(0, 200));

  for (const view of [{ label: 'desktop', opts: {} }, { label: 'phone', opts: { ...devices['Pixel 7'] } }]) {
    const s = await session(browser, AGENT, view.opts);
    const p = s.page;
    await toReview(p);
    const card = p.locator('[data-testid=agent-price]');
    await card.waitFor({ timeout: 10000 }).catch(() => {});
    const seen = await card.count() === 1 && /Your price to your customer/.test(await card.innerText());
    const why = seen ? '' : JSON.stringify({ url: p.url(), errors: s.st.errors, hold: await p.evaluate(() => sessionStorage.getItem('fmt_agent_hold')), role: await p.evaluate(() => { try { return window.FMTStore.getState().auth.user.role; } catch (e) { return String(e); } }), layer: await p.evaluate(() => !!window.FMTAgentPrice), buttons: await p.locator('button').filter({ visible: true }).allInnerTexts().then(b => b.slice(0, 25)), text: (await p.locator('body').innerText()).slice(0, 300) });
    check(`${view.label}: agent sees "Your price to your customer" on the pay step`, seen, why);
    if (!seen) { await p.screenshot({ path: `${OUT}/shots/agent-price-${view.label}-missing.png`, fullPage: true }).catch(() => {}); await s.ctx.close(); continue; }
    await p.waitForTimeout(800);
    const before = await card.innerText();
    check(`${view.label}: markup starts at the agent's ₹100 rule`, (await p.locator('[data-testid=agent-markup]').inputValue()) === '100', before);
    const platform = num((before.match(/FyndMyTrip price \(you pay\)\s*\n?\s*(₹[\d,.]+)/) || [])[1]);
    check(`${view.label}: FyndMyTrip price is shown`, platform > 0, before);

    await p.fill('[data-testid=agent-markup]', '500');
    await p.fill('[data-testid=agent-discount]', '700');
    check(`${view.label}: a discount above the markup is refused`, await p.locator('[data-testid=agent-price-save]').isDisabled() && /at most your markup/.test(await card.innerText()));
    await p.fill('[data-testid=agent-discount]', '200');
    const cp = num(await p.locator('[data-testid=agent-customer-price]').innerText());
    check(`${view.label}: customer price = FyndMyTrip price + 500 − 200`, Math.abs(cp - (platform + 300)) < 0.01, `${cp} vs ${platform + 300}`);
    check(`${view.label}: earning shows ₹300`, num(await p.locator('[data-testid=agent-earning]').innerText()) === 300);
    await p.click('[data-testid=agent-price-save]'); await p.waitForTimeout(1500);
    check(`${view.label}: saved`, /Saved\. Your customer pays/.test(await card.innerText()), await card.innerText());
    const id = await p.evaluate(() => JSON.parse(sessionStorage.getItem('fmt_agent_hold') || '{}').id);
    const price = (await call('GET', `/bookings/${id}/customer-price`, null, agentToken)).json.data || {};
    check(`${view.label}: the booking keeps markup 500 and discount 200`, price.own_markup === '500.00' && price.customer_discount === '200.00' && Math.abs(Number(price.customer_price) - (platform + 300)) < 0.01, JSON.stringify(price));
    const shot = `${OUT}/shots/agent-price-${view.label}.png`;
    await card.screenshot({ path: shot }).catch(() => {});
    check(`${view.label}: no page errors`, s.st.errors.length === 0, s.st.errors.join(' | '));

    if (view.label === 'desktop') {
      // Pay from the wallet: the agent still pays the FyndMyTrip price.
      await click(p, /^(Pay|Proceed to payment gateway)/);
      if (await p.getByText('Choose a payment method').count()) { await click(p, /UPI/); await click(p, /completed payment/); }
      await p.getByText(/Booking confirmed|Total paid/).first().waitFor({ timeout: 15000 }).catch(() => {});
      const t = await p.locator('body').innerText();
      const paid = num((t.match(/Total paid\s*\n\s*(₹[\d,.]+)/) || [])[1]);
      // The confirmation page shows whole rupees.
      check('agent pays FyndMyTrip the same price after the markup and discount', Math.abs(paid - platform) < 1, `${paid} vs ${platform}`);
      // Tickets: with fare and without fare.
      const withFare = await fetch(`${API}/api/flights/bookings/${id}/ticket.pdf`, { headers: { authorization: 'Bearer ' + agentToken } });
      const noFare = await fetch(`${API}/api/flights/bookings/${id}/ticket.pdf?fare=0&download=1`, { headers: { authorization: 'Bearer ' + agentToken } });
      check('ticket with fare downloads', withFare.status === 200 && /pdf/.test(withFare.headers.get('content-type') || ''));
      check('ticket without fare downloads, named "no-fare"', noFare.status === 200 && /no-fare/.test(noFare.headers.get('content-disposition') || ''), noFare.headers.get('content-disposition'));
      // Bookings list: the agent has both download icons.
      await p.goto(FE + '/my-bookings'); await p.waitForLoadState('networkidle'); await p.waitForTimeout(1200);
      check('bookings list offers the ticket without fare to the agent', await p.locator('[data-testid=booking-download-nofare]').count() > 0);
    }
    await s.ctx.close();
  }

  // A direct customer: no card, no "without fare" icon.
  const c = await session(browser, CUSTOMER);
  await toReview(c.page);
  await c.page.waitForTimeout(1200);
  check('a direct customer never sees the agent price card', await c.page.locator('[data-testid=agent-price]').count() === 0);
  await c.page.goto(FE + '/my-bookings'); await c.page.waitForLoadState('networkidle'); await c.page.waitForTimeout(1000);
  check('a direct customer gets no "without fare" icon', await c.page.locator('[data-testid=booking-download-nofare]').count() === 0);
  await c.ctx.close();

  await browser.close();
  const failed = results.filter(r => !r.ok).length;
  console.log(`agent price: ${results.length - failed} passed, ${failed} failed`);
  fs.writeFileSync(OUT + '/agent_price.json', JSON.stringify(results, null, 1));
  process.exit(failed ? 1 : 0);
})();
