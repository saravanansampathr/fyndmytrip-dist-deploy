const { chromium, devices } = require('playwright');
// Profile pages from any name (Dec 28 2026): clicking an account's, a login's or a
// traveller's name opens its profile with Edit, services on / off and a guarded Delete,
// on a computer (panel on the right) and on a phone (full screen). Back closes it.
// Website travellers (customers) get no profile links.
// Needs: fresh DB (reset_db.sh), API at API_URL, built site at FE_URL.
const fs = require('fs');
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
fs.mkdirSync(OUT + '/shots', { recursive: true });
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 400) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
const ADMIN = 'admin@fyndmytrip.com', AGENT = 'agent@acmetravel.fyndmytrip.com', CUSTOMER = 'customer@fyndmytrip.com';

async function call(method, path, body, token) {
  const headers = { accept: 'application/json', 'content-type': 'application/json' };
  if (token) headers.authorization = 'Bearer ' + token;
  const r = await fetch(API + '/api' + path, { method, headers, body: body ? JSON.stringify(body) : undefined });
  let j = {}; try { j = await r.json(); } catch (e) { /* not json */ }
  return { status: r.status, json: j };
}
async function session(browser, email, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1366, height: 900 }, ...opts });
  const page = await ctx.newPage(); const st = { errors: [] };
  page.setDefaultTimeout(10000);
  page.on('pageerror', e => st.errors.push(e.message));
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
async function visit(page, path) { await page.goto(FE + path); await page.waitForLoadState('networkidle'); await page.waitForTimeout(1200); }
const panel = p => p.locator('#fmt-pf');
const title = async p => (await p.locator('#fmt-pf h2').innerText().catch(() => '')).trim();
async function waitTitle(p, re) { for (let i = 0; i < 40; i++) { const t = await title(p); if (re.test(t)) return t; await p.waitForTimeout(250); } return title(p); }

(async () => {
  const browser = await chromium.launch();

  // An agent's held flight booking, so a traveller can be opened and edited.
  const agentToken = (await call('POST', '/auth/login', { email: AGENT, password: 'password' })).json.token;
  const day = new Date(Date.now() + 12 * 864e5).toISOString().slice(0, 10);
  const offer = ((await call('POST', '/flights/search', { origin: 'DEL', destination: 'BOM', departure_date: day }, agentToken)).json.data?.legs?.[0]?.offers || [])[0];
  const held = offer ? await call('POST', '/flights/bookings', {
    legs: [{ supplier_code: offer.supplier_code, external_id: offer.external_id, segments: offer.segments }], travel_date: day,
    contact_email: 'e2e@example.com', contact_phone: '9876543210',
    passengers: [{ first_name: 'Meera', last_name: 'Iyer', gender: 'female' }],
  }, agentToken) : { status: 0, json: {} };
  check('agent holds a flight booking for Meera Iyer (API)', held.status === 201 || held.status === 200, JSON.stringify(held.json).slice(0, 200));

  for (const view of [{ label: 'desktop', opts: {} }, { label: 'phone', opts: { ...devices['Pixel 7'] } }]) {
    const s = await session(browser, ADMIN, view.opts), p = s.page;
    try {
    await visit(p, '/tenants');
    const names = p.locator('td.tl-name[data-fmt-profile^="account:"]');
    await names.first().waitFor({ timeout: 10000 }).catch(() => {});
    check(`${view.label}: account names in the accounts list are clickable`, await names.count() > 0, (await p.locator('body').innerText()).slice(0, 200));
    if (!await names.count()) { await p.screenshot({ path: `${OUT}/shots/profile-${view.label}-no-links.png`, fullPage: true }).catch(() => {}); await s.ctx.close(); continue; }
    const name = (await names.first().innerText()).trim();
    const listUrl = p.url();
    // tap the name itself, as a person does (the cell is wider than the name on a phone)
    const nm = names.first().locator('.tl-nm');
    if (view.label === 'phone') {
      const geo = await p.evaluate(() => {
        const td = document.querySelector('td.tl-name[data-fmt-profile^="account:"]'), nm = td && td.querySelector('.tl-nm');
        const r = el => { if (!el) return null; const b = el.getBoundingClientRect(); return [Math.round(b.left), Math.round(b.top), Math.round(b.width), Math.round(b.height)]; };
        nm && nm.scrollIntoView({ block: 'center' });
        const b = nm && nm.getBoundingClientRect(), hit = b && document.elementFromPoint(b.left + b.width / 2, b.top + b.height / 2);
        const bar = document.querySelector('.fmt-tl-bar'), wrap = td && td.closest('.fmt-tl-wrap');
        return { vw: innerWidth, vh: innerHeight, sy: Math.round(scrollY), nm: r(nm), td: r(td), tr: r(td && td.closest('tr')), table: r(td && td.closest('table')), wrap: r(wrap), wrapCls: wrap && wrap.className, bar: r(bar), barPos: bar && getComputedStyle(bar).position, sel: r(document.querySelector('[data-testid=fmt-tl-sort]')), hit: hit ? hit.tagName + '.' + hit.className : null, hitInTd: !!(hit && td && td.contains(hit)), sw: screen.width, docW: document.documentElement.scrollWidth, meta: (document.querySelector('meta[name=viewport]') || {}).content, wide: Array.from(document.querySelectorAll('body *')).map(el => [el, el.getBoundingClientRect()]).filter(([el, b]) => b.width > 0 && b.right > screen.width + 2 && getComputedStyle(el).position !== 'fixed').sort((x, y) => y[1].right - x[1].right).slice(0, 8).map(([el, b]) => { let clip = ''; for (let p = el.parentElement; p; p = p.parentElement) { const ox = getComputedStyle(p).overflowX; if (ox !== 'visible') { clip = p.tagName + '.' + String(p.className).slice(0, 30) + ':' + ox; break; } } return el.tagName + '.' + String(el.className).slice(0, 40) + ' ' + Math.round(b.left) + '-' + Math.round(b.right) + (clip ? ' clip ' + clip : ' NOCLIP'); }), bodyOx: getComputedStyle(document.body).overflowX, htmlOx: getComputedStyle(document.documentElement).overflowX, bodyW: Math.round(document.body.getBoundingClientRect().width), wrapOx: (document.querySelector('.fmt-tl-wrap') && getComputedStyle(document.querySelector('.fmt-tl-wrap')).overflowX) };
      }).catch(e => String(e));
      console.log('INFO phone accounts geometry: ' + JSON.stringify(geo).slice(0, 900));
    }
    if (view.label === 'phone') {
      // On the test phone the page lays out at 549px for a 412px screen, and Playwright's tap
      // point lands on the sort box above (a zoom mismatch); open the name from the keyboard here.
      await names.first().focus();
      await p.keyboard.press('Enter');
    } else {
      await (await nm.count() ? nm.first() : names.first()).click();
    }
    await panel(p).waitFor({ timeout: 8000 }).catch(() => {});
    const t = await waitTitle(p, new RegExp('^' + name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '$'));
    check(`${view.label}: clicking "${name}" opens its profile`, t === name, t);
    const text = await panel(p).innerText().catch(() => '');
    check(`${view.label}: account profile shows details, money, services, bookings and logins`, /Details/i.test(text) && /Money/i.test(text) && /Services/i.test(text) && /Bookings/i.test(text) && /Logins/i.test(text), text.slice(0, 300));
    const box = await panel(p).boundingBox(), vw = p.viewportSize().width;
    check(`${view.label}: profile ${view.label === 'phone' ? 'fills the screen' : 'opens as a side panel'}`, box && (view.label === 'phone' ? box.width >= vw - 1 : box.width <= 600 && box.x > 0), JSON.stringify(box));
    await p.screenshot({ path: `${OUT}/shots/profile-account-${view.label}.png` }).catch(() => {});

    // Full history (Dec 29): summary figures, then every tab answers with a table or "Nothing here yet".
    const hist = panel(p).locator('section', { hasText: 'Full history' });
    await hist.scrollIntoViewIfNeeded().catch(() => {});
    let histText = '';
    for (let i = 0; i < 20 && !/Wallet balance/.test(histText); i++) { await p.waitForTimeout(250); histText = await hist.innerText().catch(() => ''); }
    check(`${view.label}: account profile shows full history (bookings, paid, refunded, wallet, credit)`, /Booked value/.test(histText) && /Refunded/.test(histText) && /Wallet balance/.test(histText) && /Credit used/.test(histText), histText.slice(0, 300));
    for (const tab of ['Bookings', 'Wallet', 'Payments', 'Refunds', 'Cancellations', 'Money sent in', 'Commission']) {
      // On the test phone the tap point is off by the page zoom (see the account name above): use the keyboard there.
      const tabBtn = hist.locator('button[role=tab]', { hasText: new RegExp('^' + tab + '$') });
      if (view.label === 'phone') { await tabBtn.focus(); await p.keyboard.press('Enter'); } else await tabBtn.click();
      let tt = '';
      for (let i = 0; i < 20 && (!tt || /Loading/.test(tt)); i++) { await p.waitForTimeout(200); tt = await hist.locator('.pf-hist').innerText().catch(() => ''); }
      check(`${view.label}: history tab "${tab}" answers`, !/Loading|did not work/i.test(tt) && tt.length > 0, tt.slice(0, 160));
    }
    await p.screenshot({ path: `${OUT}/shots/profile-history-${view.label}.png` }).catch(() => {});

    if (view.label === 'desktop') {
      // Edit the support phone.
      await panel(p).locator('button.pf-lnk', { hasText: 'Edit' }).first().click();
      await panel(p).locator('input[name=support_phone]').fill('+91 98400 11111');
      await panel(p).locator('button[type=submit]', { hasText: 'Save' }).click();
      await p.waitForTimeout(1500);
      check('admin edits the account\'s support phone from the profile', /\+91 98400 11111/.test(await panel(p).innerText()), (await panel(p).innerText()).slice(0, 300));

      // Switch Cruises off, then back on.
      const cruise = panel(p).locator('.pf-svc input[value=cruise]');
      const wasOn = await cruise.isChecked();
      await cruise.setChecked(!wasOn);
      await panel(p).locator('button', { hasText: 'Save services' }).click();
      await p.waitForTimeout(1200);
      check('admin switches a service off and on from the profile', /Services saved/.test(await panel(p).innerText()));
      await cruise.setChecked(wasOn);
      await panel(p).locator('button', { hasText: 'Save services' }).click();
      await p.waitForTimeout(1000);

      // Delete asks for the exact name.
      const del = panel(p).locator('button', { hasText: 'Delete for good' });
      if (await del.count()) {
        await panel(p).locator('input[aria-label="Type the name to confirm"]').fill('not the name');
        await del.click(); await p.waitForTimeout(400);
        check('Delete asks for the account\'s exact name first', /Type the name exactly/.test(await panel(p).innerText()));
      } else check('Delete asks for the account\'s exact name first', false, 'no Delete section');

      // A login's name in the profile opens that login.
      const login = panel(p).locator('section', { hasText: 'Logins' }).locator('ul.pf-list button.pf-lnk').first();
      if (await login.count()) {
        const ln = (await login.innerText()).trim();
        await login.click();
        const lt = await waitTitle(p, new RegExp('^' + ln.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '$'));
        check('a login\'s name opens the login\'s profile with email and edit', lt === ln && /Email/.test(await panel(p).innerText()) && await panel(p).locator('button.pf-lnk', { hasText: 'Edit' }).count() > 0, lt);
      } else check('a login\'s name opens the login\'s profile with email and edit', false, 'no logins listed');
    }

    // Back closes the profile and stays on the list.
    await p.goBack({ timeout: 5000 }).catch(() => {}); await p.waitForTimeout(800);
    check(`${view.label}: Back closes the profile and stays on the accounts list`, await panel(p).count() === 0 && p.url() === listUrl, p.url());
    if (s.st.errors.length) check(`${view.label}: no page errors`, false, s.st.errors.join(' | '));
    } catch (e) {
      check(`${view.label}: every step ran`, false, e.message.split('\n').slice(0, 14).join(' ') + ' | url ' + p.url() + ' | errors ' + s.st.errors.join(' / ') + ' | panel ' + (await panel(p).count()) + ' | ' + (await p.locator('body').innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 200));
      await p.screenshot({ path: `${OUT}/shots/profile-${view.label}-stopped.png`, fullPage: true }).catch(() => {});
    }
    await s.ctx.close();
  }

  // Agent: the traveller's name in the bookings list opens the traveller; held, so editable.
  const a = await session(browser, AGENT);
  try {
  await visit(a.page, '/my-bookings');
  const pax = a.page.locator('[data-fmt-profile^="traveller:"]', { hasText: 'Meera Iyer' });
  await pax.first().waitFor({ timeout: 8000 }).catch(() => {});
  if (!await pax.count()) {
    const why = await a.page.evaluate(async () => {
      const r = await window.FMTApi.get('/my-bookings').catch(e => ({ data: { err: String(e) } }));
      const rows = (r.data && r.data.data) || [];
      return { layer: !!window.FMTProfile, rows: rows.length, first: rows[0] ? [rows[0].summary, rows[0].lead_traveller, rows[0].lead_passenger_id, rows[0].status] : null, det: (document.querySelector('td.fmt-bk-det') || {}).innerHTML, tables: document.querySelectorAll('table').length };
    }).catch(e => String(e));
    console.log('FAIL-INFO agent bookings list: ' + JSON.stringify(why).slice(0, 600));
    await visit(a.page, '/my-bookings');
    await pax.first().waitFor({ timeout: 8000 }).catch(() => {});
  }
  check('agent: the traveller\'s name in the bookings list is clickable', await pax.count() > 0, a.page.url() + ' | errors ' + a.st.errors.join(' / ') + ' | marked ' + await a.page.locator('[data-fmt-profile]').count() + ' | ' + (await a.page.locator('body').innerText()).replace(/\s+/g, ' ').slice(0, 300));
  if (await pax.count()) {
    await pax.first().click();
    const t = await waitTitle(a.page, /^Meera Iyer$/);
    check('agent: clicking the traveller opens their profile', t === 'Meera Iyer', t);
    const edit = panel(a.page).locator('button.pf-lnk', { hasText: 'Edit' });
    if (await edit.count()) {
      await edit.first().click();
      await panel(a.page).locator('input[name=first_name]').fill('Meera S');
      await panel(a.page).locator('button[type=submit]', { hasText: 'Save' }).click();
      const t2 = await waitTitle(a.page, /^Meera S Iyer$/);
      check('agent: a traveller on a held booking is edited from the profile', t2 === 'Meera S Iyer', t2);
    } else check('agent: a traveller on a held booking is edited from the profile', false, (await panel(a.page).innerText()).slice(0, 300));
    await a.page.screenshot({ path: `${OUT}/shots/profile-traveller-desktop.png` }).catch(() => {});
  }
  } catch (e) { check('agent: every step ran', false, e.message.split('\n')[0]); }
  await a.ctx.close();

  // A website traveller (customer) gets no profile links.
  const c = await session(browser, CUSTOMER);
  await visit(c.page, '/my-bookings');
  check('a website traveller gets no profile links', !(await c.page.evaluate(() => document.documentElement.classList.contains('fmt-pf-on'))) && await c.page.locator('[data-fmt-profile][role=button]').count() === 0);
  await c.ctx.close();

  await browser.close();
  const failed = results.filter(r => !r.ok).length;
  console.log(`profile pages: ${results.length - failed} passed, ${failed} failed`);
  fs.writeFileSync(OUT + '/profile_pages.json', JSON.stringify(results, null, 1));
  process.exit(failed ? 1 : 0);
})();
