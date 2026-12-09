const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
// ID & business cards and Import / Export on list pages. Run via e2e/run.sh.
//  - Export: dialog on list pages, all records with the page's filters, Excel / CSV / PDF, S.No and totals,
//    status filter, only rows the user may see.
//  - Import: template, CSV and real Excel files (written by openpyxl), row checks before saving, add + update
//    by ID, server errors per row, results file, users with temporary passwords, inventory kinds, travellers.
//  - Cards: people list scoped by role, details + photo saved, 6 + 6 designs, PNG at 300 dpi with a QR code that
//    decodes to the check page (needs JSQR=path/to/jsQR.js), print sheet, revoke, public check page, phone layout.
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
const TMP = fs.mkdtempSync(path.join(require('os').tmpdir(), 'fmt-dt-'));
const results = []; const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 300) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
async function open(browser, viewport, opts) {
  const ctx = await browser.newContext(Object.assign({ viewport: viewport || { width: 1440, height: 900 }, deviceScaleFactor: viewport ? 2 : 1, acceptDownloads: true }, opts || {}));
  const page = await ctx.newPage(); const errors = [];
  page.on('pageerror', e => errors.push('pageerror: ' + e.message));
  await ctx.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers['host'];
    try { const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
  });
  return { ctx, page, errors };
}
async function login(page, email) {
  await page.goto(FE + '/login'); await page.fill('input[type=email]', email); await page.fill('input[type=password]', 'password');
  await Promise.all([page.waitForLoadState('networkidle'), page.click('button[type=submit]')]); await page.waitForTimeout(800);
}
async function go(page, p) { await page.goto(FE + p); await page.waitForLoadState('networkidle', { timeout: 45000 }); await page.waitForTimeout(700); }
async function api(page, method, url, body) {
  return page.evaluate(async ([m, u, b]) => { try { const r = await window.FMTApi.request({ method: m, url: u, data: b }); return { status: r.status, data: r.data }; } catch (e) { return { status: e.response && e.response.status, data: e.response && e.response.data }; } }, [method, url, body]);
}
async function download(page, click) { const [d] = await Promise.all([page.waitForEvent('download', { timeout: 20000 }), click()]); const f = path.join(TMP, d.suggestedFilename()); await d.saveAs(f); return f; }
function xlsxRows(file) { // read with openpyxl: proves Excel-compatible output
  return JSON.parse(execFileSync('python3', ['-I', '-c', 'import json,sys,openpyxl\nwb=openpyxl.load_workbook(sys.argv[1])\nprint(json.dumps({ws.title:[[c for c in r] for r in ws.iter_rows(values_only=True)] for ws in wb.worksheets},default=str))', file]).toString());
}
function writeXlsx(file, rows) { // a real Excel file (deflated, shared strings), like one saved from Excel
  execFileSync('python3', ['-I', '-c', 'import json,sys,openpyxl\nwb=openpyxl.Workbook();ws=wb.active\nfor r in json.loads(sys.argv[2]): ws.append(r)\nwb.save(sys.argv[1])', file, JSON.stringify(rows)]);
}
const modal = page => page.locator('[data-testid=fmt-dt-modal]');

(async () => {
  fs.mkdirSync(OUT + '/shots', { recursive: true });
  const browser = await chromium.launch();
  let { ctx, page, errors } = await open(browser);
  await login(page, 'admin@fyndmytrip.com');

  // ---------------------------------------------------------------- export
  await go(page, '/markup-rules');
  check('toolbar under the title', await page.locator('h1 + [data-testid=fmt-dt-bar]').count() === 1);
  const ruleCount = (await api(page, 'get', '/markup-rules', null)).data.data.length;
  await page.click('[data-testid=fmt-dt-export]');
  await page.waitForSelector('[data-testid=fmt-dt-count]', { timeout: 15000 });
  check('export loads every record', (await page.textContent('[data-testid=fmt-dt-count]')).includes(ruleCount + ' records'), await page.textContent('[data-testid=fmt-dt-count]'));
  check('column picker lists fields', await page.locator('[data-testid=fmt-dt-cols] input').count() > 5);
  await page.screenshot({ path: OUT + '/shots/dt_export_dialog.png' });
  let f = await download(page, () => page.click('[data-testid=fmt-dt-export-go]'));
  let wb = xlsxRows(f), sh = Object.values(wb)[0];
  const hasTotal = sh[sh.length - 1][0] === 'Total';
  check('Excel export opens in Excel (openpyxl)', /\.xlsx$/.test(f) && sh.length === ruleCount + 1 + (hasTotal ? 1 : 0), `${sh.length} rows for ${ruleCount}`);
  check('S.No column first', sh[0][0] === 'S.No' && sh[1][0] === 1 && sh[ruleCount][0] === ruleCount);
  // Margin rules keep amounts inside config, so a totals row only appears when a money column has numbers.
  const moneyCols = sh[0].map((h, i) => [h, i]).filter(([h, i]) => /amount|price|fare|fee/i.test(String(h)) && sh.slice(1, ruleCount + 1).some(r => typeof r[i] === 'number'));
  check('totals row only when money columns have numbers', hasTotal === (moneyCols.length > 0), JSON.stringify(moneyCols));
  check('no secrets exported', !JSON.stringify(sh[0]).match(/password|token|secret/i));

  // CSV + status filter on the visa page.
  await go(page, '/admin/visa-products');
  await page.click('[data-testid=fmt-dt-export]');
  await page.waitForSelector('[data-testid=fmt-dt-count]', { timeout: 15000 });
  await modal(page).locator('label:has-text("CSV")').click();
  const statuses = await page.locator('[data-testid=fmt-dt-status] option').allTextContents();
  check('status filter offered with counts', statuses.length > 1 && /\(\d+\)/.test(statuses[1]), statuses.join('|'));
  await page.selectOption('[data-testid=fmt-dt-status]', { index: 1 });
  const want = Number((statuses[1].match(/\((\d+)\)/) || [])[1]);
  f = await download(page, () => page.click('[data-testid=fmt-dt-export-go]'));
  const csv = fs.readFileSync(f, 'utf8');
  check('CSV totals row for fees/prices', /\r\nTotal,/.test(csv), csv.split(/\r\n/).slice(-2).join(' | '));
  check('CSV export with BOM, filtered by status', csv.charCodeAt(0) === 0xfeff && csv.trim().split(/\r\n/).length === want + 1 + (/\r\nTotal,/.test(csv) ? 1 : 0), `${csv.trim().split(/\r\n/).length} lines, want ${want}`);

  // PDF opens a print window with the table.
  await page.click('[data-testid=fmt-dt-export]');
  await page.waitForSelector('[data-testid=fmt-dt-count]', { timeout: 15000 });
  await modal(page).locator('label:has-text("PDF")').click();
  const [pdfWin] = await Promise.all([ctx.waitForEvent('page'), page.click('[data-testid=fmt-dt-export-go]')]);
  await pdfWin.waitForLoadState();
  check('PDF print window has the table', await pdfWin.locator('table tbody tr').count() >= 1 && /records/.test(await pdfWin.textContent('body')));
  await pdfWin.screenshot({ path: OUT + '/shots/dt_pdf.png' }); await pdfWin.close();

  // ---------------------------------------------------------------- import: margin rules (CSV + update)
  await go(page, '/markup-rules');
  await page.click('[data-testid=fmt-dt-import]');
  f = await download(page, () => page.click('[data-testid=fmt-dt-tpl-xlsx]'));
  wb = xlsxRows(f);
  check('template has Import + Help sheets', wb.Import && wb.Help && wb.Import[0].includes('module') && wb.Import[0][0] === 'id', Object.keys(wb).join(','));
  const csvIn = path.join(TMP, 'rules.csv');
  fs.writeFileSync(csvIn, 'name,module,rule_type,applies_to_role,percentage,amount,booking_scope,is_active,valid_from\n' +
    'E2E import A,flight,percentage,b2c,4,,both,yes,01/01/2027\n' +
    'E2E import B,hotel,flat_per_pnr,agent,,150,domestic,no,\n' +
    'E2E bad row,ship,percentage,b2c,,,both,maybe,\n');
  await page.setInputFiles('[data-testid=fmt-dt-file]', csvIn);
  await page.waitForSelector('[data-testid=fmt-dt-check]');
  const chk = await page.textContent('[data-testid=fmt-dt-check]');
  check('rows checked before saving (2 ready, 1 with mistakes)', /3 rows checked\. 2 ready/.test(chk) && /1 with mistakes/.test(chk), chk);
  check('mistakes explained', /Service must be one of/.test(await modal(page).textContent()) && /Active must be yes or no/.test(await modal(page).textContent()));
  await page.screenshot({ path: OUT + '/shots/dt_import_check.png' });
  await page.click('[data-testid=fmt-dt-import-go]');
  await page.waitForSelector('[data-testid=fmt-dt-results]:not([hidden])', { timeout: 30000 });
  let after = (await api(page, 'get', '/markup-rules', null)).data.data;
  const a = after.find(r => r.name === 'E2E import A'), bRule = after.find(r => r.name === 'E2E import B');
  check('import added the 2 good rules', a && bRule && after.length === ruleCount + 2, after.length);
  check('values converted (dd/mm/yyyy date, flat amount, yes/no)', a && String(a.valid_from || '').startsWith('2027-01-01') && bRule && bRule.is_active === false, JSON.stringify(a && a.valid_from));
  f = await download(page, () => page.click('[data-testid=fmt-dt-results]'));
  const res = Object.values(xlsxRows(f))[0];
  check('results file: saved + skipped rows', res.filter(r => r[1] === 'Saved').length === 2 && res.filter(r => r[1] === 'Skipped').length === 1, JSON.stringify(res));
  await modal(page).locator('button:has-text("Close")').click(); await page.waitForLoadState('networkidle');
  // Update by ID from an Excel file written by openpyxl (deflated, shared strings).
  const xIn = path.join(TMP, 'rules-update.xlsx');
  writeXlsx(xIn, [['id', 'Name', 'module', 'rule_type', 'applies_to_role', 'percentage', 'Amount'], [a.id, 'E2E import A renamed', 'flight', 'percentage', 'b2c', 6, ''], ['', 'E2E bad server', 'flight', 'flat_per_destination', 'b2c', '', 100]]);
  await go(page, '/markup-rules');
  await page.click('[data-testid=fmt-dt-import]');
  await page.setInputFiles('[data-testid=fmt-dt-file]', xIn);
  await page.waitForSelector('[data-testid=fmt-dt-check]');
  check('Excel file read, header by label or key, update detected', /1 update existing/.test(await page.textContent('[data-testid=fmt-dt-check]')), await page.textContent('[data-testid=fmt-dt-check]'));
  await page.click('[data-testid=fmt-dt-import-go]');
  await page.waitForSelector('[data-testid=fmt-dt-results]:not([hidden])', { timeout: 30000 });
  const doneTxt = await modal(page).textContent();
  after = (await api(page, 'get', '/markup-rules', null)).data.data;
  check('update by ID changed the rule', after.find(r => r.id === a.id).name === 'E2E import A renamed' && Number(after.find(r => r.id === a.id).config.percentage) === 6);
  check('server refusal shown per row', /1 saved, 1 failed/.test(doneTxt) && /Why it failed/.test(doneTxt), doneTxt.slice(0, 300));
  // Close reloads the page when something was saved; wait for that before moving on.
  await Promise.all([page.waitForEvent('load', { timeout: 15000 }).catch(() => {}), modal(page).locator('button:has-text("Close")').click()]);

  // ---------------------------------------------------------------- import: users (temporary passwords)
  await go(page, '/tenants/3/users');
  await page.click('[data-testid=fmt-dt-import]');
  const uIn = path.join(TMP, 'users.csv');
  fs.writeFileSync(uIn, 'name,email,phone,role\nImport One,import.one@example.com,9000000001,staff_user\nImport Two,import.two@example.com,,staff_user\n');
  await page.setInputFiles('[data-testid=fmt-dt-file]', uIn);
  await page.click('[data-testid=fmt-dt-import-go]');
  await page.waitForSelector('[data-testid=fmt-dt-results]:not([hidden])', { timeout: 30000 });
  check('users imported with a warning about passwords', /2 saved, 0 failed/.test(await modal(page).textContent()) && /temporary password/.test(await modal(page).textContent()));
  f = await download(page, () => page.click('[data-testid=fmt-dt-results]'));
  const ures = Object.values(xlsxRows(f))[0];
  check('results file has each temporary password', ures[0].includes('Temporary password') && ures.slice(1).every(r => r[4] && String(r[4]).length >= 10), JSON.stringify(ures[0]));
  await modal(page).locator('button:has-text("Close")').click();

  // ---------------------------------------------------------------- import: inventory kinds + visa
  await go(page, '/admin/inventory');
  await page.click('[data-testid=fmt-dt-import]');
  await page.selectOption('[data-testid=fmt-dt-kind]', 'buses');
  const bIn = path.join(TMP, 'bus.csv');
  fs.writeFileSync(bIn, 'title,net_price,origin,destination,travel_date,capacity,status\nChennai Bengaluru sleeper,850,Chennai,Bengaluru,2027-02-10,36,active\n');
  await page.setInputFiles('[data-testid=fmt-dt-file]', bIn);
  await page.click('[data-testid=fmt-dt-import-go]');
  await page.waitForSelector('[data-testid=fmt-dt-results]:not([hidden])', { timeout: 30000 });
  const buses = (await api(page, 'get', '/inventory/buses', null)).data.data;
  check('inventory import goes to the chosen kind', buses.some(x => x.title === 'Chennai Bengaluru sleeper' && x.origin === 'Chennai'), JSON.stringify(buses).slice(0, 200));
  await modal(page).locator('button:has-text("Close")').click();

  await go(page, '/admin/visa-products');
  await page.click('[data-testid=fmt-dt-import]');
  const vIn = path.join(TMP, 'visa.xlsx');
  writeXlsx(vIn, [['destination_country', 'destination_country_name', 'visa_type', 'net_price', 'documents_required', 'status'], ['SG', 'Singapore', 'E2E 30 days tourist', 2400, 'Passport front; Photo', 'active']]);
  await page.setInputFiles('[data-testid=fmt-dt-file]', vIn);
  await page.click('[data-testid=fmt-dt-import-go]');
  await page.waitForSelector('[data-testid=fmt-dt-results]:not([hidden])', { timeout: 30000 });
  const visas = (await api(page, 'get', '/visa-products?per_page=200', null)).data.data;
  const sg = visas.find(v => v.visa_type === 'E2E 30 days tourist');
  check('visa import with a list column', sg && Array.isArray(sg.documents_required) && sg.documents_required.length === 2, JSON.stringify(sg && sg.documents_required));
  await modal(page).locator('button:has-text("Close")').click();

  // ---------------------------------------------------------------- ID & business cards (admin)
  await go(page, '/id-cards');
  check('ID cards in menu', await page.locator('a[href="/id-cards"]').count() > 0);
  await page.waitForSelector('[data-testid=fc-preview] svg', { timeout: 15000 });
  check('people list shows staff and partners, not customers', await page.locator('[data-testid=fc-people] .fc-p').count() >= 6 && !/customer@/i.test(await page.textContent('[data-testid=fc-people]')));
  check('6 ID designs', await page.locator('[data-testid=fc-templates] .fc-tpl').count() === 6);
  await page.locator('[data-testid=fc-people] .fc-p:has-text("Downtown Agent")').click();
  await page.waitForTimeout(800);
  const form = page.locator('[data-testid=fc-form]');
  await form.locator('label:has-text("Designation") input').fill('Senior Travel Consultant');
  await form.locator('label:has-text("Employee / agent ID") input').fill('ACME-0042');
  await form.locator('label:has-text("Blood group") select').selectOption('B+');
  await form.locator('label:has-text("Emergency phone") input').fill('+91 98400 12345');
  await form.locator('label:has-text("Valid until") input').fill('2027-12-31');
  await page.click('[data-testid=fc-save]');
  await page.waitForSelector('.fc-msg.ok', { timeout: 10000 });
  const prevTxt = await page.textContent('[data-testid=fc-preview]');
  check('preview shows saved details', /Senior Travel Consultant/i.test(prevTxt) && /ACME-0042/.test(prevTxt) && /B\+/.test(prevTxt), prevTxt.slice(0, 200));
  // photo
  const png = path.join(TMP, 'face.png');
  fs.writeFileSync(png, Buffer.from(await page.evaluate(() => { const c = document.createElement('canvas'); c.width = 300; c.height = 400; const g = c.getContext('2d'); g.fillStyle = '#e8c39e'; g.fillRect(0, 0, 300, 400); g.fillStyle = '#333'; g.beginPath(); g.arc(150, 160, 80, 0, 7); g.fill(); return c.toDataURL('image/png').split(',')[1]; }), 'base64'));
  await page.setInputFiles('[data-testid=fc-photo-input]', png);
  await page.waitForSelector('text=Photo saved.', { timeout: 15000 });
  check('photo drawn on the card', await page.locator('[data-testid=fc-preview] image[href^="data:image/jpeg"]').count() >= 1);
  for (const t of ['aurora', 'corporate', 'bold', 'wave', 'minimal', 'classic']) {
    await page.click(`[data-testid=fc-templates] [data-tpl=${t}]`);
    if (t !== 'classic') await page.locator('[data-testid=fc-preview]').screenshot({ path: OUT + `/shots/card_id_${t}.png` });
  }
  check('design switch keeps details', /ACME-0042/.test(await page.textContent('[data-testid=fc-preview]')));
  await page.screenshot({ path: OUT + '/shots/cards_page.png', fullPage: true });
  f = await download(page, () => page.click('[data-testid=fc-png-front]'));
  const pngBuf = fs.readFileSync(f);
  check('PNG at 300 dpi (638 x 1011)', pngBuf.slice(1, 4).toString() === 'PNG' && pngBuf.readUInt32BE(16) === 638 && pngBuf.readUInt32BE(20) === 1011, `${pngBuf.readUInt32BE(16)}x${pngBuf.readUInt32BE(20)}`);
  // back side carries the QR code; decode it.
  const backSvg = await page.locator('[data-testid=fc-preview] figure').nth(1).innerHTML();
  let verifyUrl = null;
  if (process.env.JSQR && fs.existsSync(process.env.JSQR)) {
    await page.addScriptTag({ path: process.env.JSQR });
    verifyUrl = await page.evaluate(async () => {
      const svg = document.querySelectorAll('[data-testid=fc-preview] figure')[1].querySelector('svg').outerHTML;
      const b = await window.FMTCards.toPng(svg); const bmp = await createImageBitmap(b);
      const c = document.createElement('canvas'); c.width = bmp.width; c.height = bmp.height; const g = c.getContext('2d'); g.drawImage(bmp, 0, 0);
      const d = g.getImageData(0, 0, c.width, c.height); const r = window.jsQR(d.data, c.width, c.height); return r && r.data;
    });
    check('QR on the back decodes to the check page', /\/verify-card\/[A-Za-z0-9]{40}$/.test(verifyUrl || ''), verifyUrl);
  } else check('QR present on the back (set JSQR to decode it)', /shape-rendering="crispEdges"/.test(backSvg));
  const [sheet] = await Promise.all([ctx.waitForEvent('page'), page.click('[data-testid=fc-print]')]);
  await sheet.waitForLoadState();
  check('print sheet: front page + mirrored back page', await sheet.locator('section.pg').count() === 2 && await sheet.locator('section.pg svg').count() === 2);
  await sheet.close();
  // several people on one sheet
  for (const n of ['Downtown Agent', 'Kiosk 3 Sub-Agent', 'Acme Partner Admin']) await page.locator(`[data-testid=fc-people] .fc-p:has-text("${n}") input[type=checkbox]`).check();
  const [sheet2] = await Promise.all([ctx.waitForEvent('page'), page.click('[data-testid=fc-print-selected]')]);
  await sheet2.waitForLoadState();
  check('print 3 selected: 3 fronts + 3 backs on A4', await sheet2.locator('section.pg').nth(0).locator('svg').count() === 3 && await sheet2.locator('section.pg').count() === 2);
  await sheet2.screenshot({ path: OUT + '/shots/cards_print_sheet.png', fullPage: true }); await sheet2.close();
  // business cards
  await page.click('.fc-tab[data-kind=bc]');
  check('6 business card designs', await page.locator('[data-testid=fc-templates] .fc-tpl').count() === 6);
  for (const t of ['clean', 'split', 'gradient', 'mono', 'ribbon', 'portrait']) {
    await page.click(`[data-testid=fc-templates] [data-tpl=${t}]`);
    await page.locator('[data-testid=fc-preview]').screenshot({ path: OUT + `/shots/card_bc_${t}.png` });
  }
  if (process.env.JSQR && fs.existsSync(process.env.JSQR)) {
    const vc = await page.evaluate(async () => {
      const svg = document.querySelectorAll('[data-testid=fc-preview] figure')[1].querySelector('svg').outerHTML;
      const b = await window.FMTCards.toPng(svg); const bmp = await createImageBitmap(b);
      const c = document.createElement('canvas'); c.width = bmp.width; c.height = bmp.height; const g = c.getContext('2d'); g.drawImage(bmp, 0, 0);
      const d = g.getImageData(0, 0, c.width, c.height); const r = window.jsQR(d.data, c.width, c.height); return r && r.data;
    });
    check('business card QR saves the contact (vCard)', /BEGIN:VCARD/.test(vc || '') && /FN:Downtown Agent/.test(vc || '') && /TITLE:Senior Travel Consultant/.test(vc || ''), vc);
  }
  // revoke -> public check page
  await page.click('.fc-tab[data-kind=id]');
  page.once('dialog', d => d.accept());
  await page.click('button:has-text("Revoke card")');
  await page.waitForSelector('text=This card is revoked', { timeout: 10000 });
  check('revoked card flagged', true);
  const token = verifyUrl ? verifyUrl.split('/').pop() : null;
  if (token) {
    const pub = await open(browser);
    await go(pub.page, '/verify-card/' + token);
    await pub.page.waitForSelector('[data-testid=fc-verify] h2', { timeout: 10000 });
    check('public check page says no longer valid', /no longer valid/i.test(await pub.page.textContent('[data-testid=fc-verify]')));
    await page.click('button:has-text("Reinstate card")'); await page.waitForTimeout(800);
    await go(pub.page, '/verify-card/' + token);
    await pub.page.waitForSelector('[data-testid=fc-verify] h2', { timeout: 10000 });
    const vt = await pub.page.textContent('[data-testid=fc-verify]');
    check('public check page: valid, name, company, no email', /Valid card/.test(vt) && /Downtown Agent/.test(vt) && /ACME-0042/.test(vt) && !/@/.test(vt), vt);
    await pub.page.setViewportSize({ width: 390, height: 844 });
    await pub.page.screenshot({ path: OUT + '/shots/card_verify_phone.png' });
    await go(pub.page, '/verify-card/abcdefghijklmnopqrstuvwxyz0123456789ABCD');
    await pub.page.waitForSelector('[data-testid=fc-verify] h2', { timeout: 10000 });
    check('unknown card: not recognised', /not recognised/.test(await pub.page.textContent('[data-testid=fc-verify]')));
    check('no page errors (public)', !pub.errors.length, pub.errors.join(' | '));
    await pub.ctx.close();
  }
  check('no page errors (admin)', !errors.length, errors.join(' | '));
  await ctx.close();

  // ---------------------------------------------------------------- agent + staff user + customer
  ({ ctx, page, errors } = await open(browser));
  await login(page, 'agent@acmetravel.fyndmytrip.com');
  await go(page, '/id-cards');
  await page.waitForSelector('[data-testid=fc-people] .fc-p', { timeout: 15000 });
  const agentPeople = await page.textContent('[data-testid=fc-people]');
  check('agent sees own branch and sub-agents only', /Downtown Agent/.test(agentPeople) && /Kiosk 3/.test(agentPeople) && !/Afynd|Acme Partner Admin|Direct Agent/.test(agentPeople), agentPeople.slice(0, 200));
  await ctx.close();

  ({ ctx, page, errors } = await open(browser));
  await login(page, 'customer@fyndmytrip.com');
  await go(page, '/my-travellers');
  check('customer: Import on saved travellers', await page.locator('[data-testid=fmt-dt-import]').count() === 1);
  await page.click('[data-testid=fmt-dt-import]');
  const tIn = path.join(TMP, 'trav.csv');
  fs.writeFileSync(tIn, 'title,first_name,last_name,gender,dob,nationality,passport_number,passport_expiry_date\nMr,Arun,Kumar,male,12/05/1988,IN,Z1234567,2031-04-30\nMs,Anita,Kumar,female,1990-07-01,IN,,\n');
  await page.setInputFiles('[data-testid=fmt-dt-file]', tIn);
  await page.click('[data-testid=fmt-dt-import-go]');
  await page.waitForSelector('[data-testid=fmt-dt-results]:not([hidden])', { timeout: 30000 });
  const trav = (await api(page, 'get', '/my/travellers', null)).data.data;
  check('customer imported own travellers', trav.filter(t => /Kumar/.test(t.last_name)).length === 2 && trav.some(t => t.dob && t.dob.startsWith('1988-05-12')), JSON.stringify(trav).slice(0, 200));
  await modal(page).locator('button:has-text("Close")').click(); await page.waitForLoadState('networkidle'); await page.waitForTimeout(800);
  check('customer: Export on own list', await page.locator('[data-testid=fmt-dt-export]').count() === 1);
  await go(page, '/id-cards');
  check('customer: no cards', await page.locator('.fc-p').count() === 0);
  // phone layout of the dialog
  await page.setViewportSize({ width: 390, height: 844 });
  await go(page, '/my-travellers');
  await page.click('[data-testid=fmt-dt-export]');
  await page.waitForTimeout(1500);
  const sw = await page.evaluate(() => document.documentElement.scrollWidth);
  check('phone: export dialog fits (no sideways scroll)', sw <= 392, sw);
  await page.screenshot({ path: OUT + '/shots/dt_export_phone.png' });
  check('no page errors (customer)', !errors.length, errors.join(' | '));
  await ctx.close();

  // Phone layout of the cards page.
  ({ ctx, page, errors } = await open(browser, { width: 390, height: 844 }));
  await login(page, 'admin@fyndmytrip.com');
  await go(page, '/id-cards');
  await page.waitForSelector('[data-testid=fc-preview] svg', { timeout: 15000 });
  const sw2 = await page.evaluate(() => document.documentElement.scrollWidth);
  check('phone: cards page fits', sw2 <= 392, sw2);
  await page.screenshot({ path: OUT + '/shots/cards_phone.png', fullPage: true });
  await ctx.close();

  await browser.close();
  fs.writeFileSync(OUT + '/ui_cards_data_transfer_results.json', JSON.stringify(results, null, 2));
  const bad = results.filter(r => !r.ok);
  console.log(`${results.length - bad.length}/${results.length} passed`);
  process.exit(bad.length ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
