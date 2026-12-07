const { chromium } = require('playwright');
const fs = require('fs');
const os = require('os');
const path = require('path');
const zlib = require('zlib');
// White-label mobile apps: the Acme partner admin sets up their own app
// (branding + live preview, icon checks, store accounts, listing, screenshots,
// reviewer login), sends it for build; the platform admin sees it in the
// partners list, moves store steps along and downloads the build config.
// Also: menu only for admins, agents are turned away, phone layout fits.
// Run via e2e/run.sh (needs e2e/mobile_apps_seed.php).
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = process.env.RESULTS_DIR || '.';
const results = []; const check = (n, ok, d = '') => { results.push({ n, ok: !!ok, d: String(d).slice(0, 300) }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };

function png(w, h, alpha, rgb = [0, 85, 170]) {
  const T = Array.from({ length: 256 }, (_, n) => { let c = n; for (let k = 0; k < 8; k++) c = c & 1 ? 0xedb88320 ^ (c >>> 1) : c >>> 1; return c >>> 0; });
  const crc = (b) => { let c = 0xffffffff; for (const x of b) c = T[(c ^ x) & 255] ^ (c >>> 8); return (c ^ 0xffffffff) >>> 0; };
  const chunk = (t, d) => { const tb = Buffer.from(t, 'latin1'), l = Buffer.alloc(4), c = Buffer.alloc(4); l.writeUInt32BE(d.length); c.writeUInt32BE(crc(Buffer.concat([tb, d]))); return Buffer.concat([l, tb, d, c]); };
  const ih = Buffer.alloc(13); ih.writeUInt32BE(w, 0); ih.writeUInt32BE(h, 4); ih[8] = 8; ih[9] = alpha ? 6 : 2;
  const px = Buffer.from(alpha ? [...rgb, 255] : rgb);
  const row = Buffer.concat([Buffer.from([0]), Buffer.concat(Array(w).fill(px))]);
  return Buffer.concat([Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]), chunk('IHDR', ih), chunk('IDAT', zlib.deflateSync(Buffer.concat(Array(h).fill(row)))), chunk('IEND', Buffer.alloc(0))]);
}
const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'ma-'));
const file = (name, buf) => { const p = path.join(tmp, name); fs.writeFileSync(p, buf); return p; };

async function open(browser, viewport) {
  const ctx = await browser.newContext({ viewport: viewport || { width: 1440, height: 900 }, deviceScaleFactor: viewport ? 2 : 1, acceptDownloads: true });
  const page = await ctx.newPage(); const errors = [];
  page.on('pageerror', e => errors.push('pageerror: ' + e.message));
  await page.route('https://api-demo.fyndmytrip.com/**', async route => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers['host'];
    try { const resp = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
  });
  return { ctx, page, errors };
}
async function login(page, email) {
  await page.goto(FE + '/login'); await page.fill('input[type=email]', email); await page.fill('input[type=password]', 'password');
  await Promise.all([page.waitForLoadState('networkidle'), page.click('button[type=submit]')]); await page.waitForTimeout(800);
}
const tid = id => `[data-testid="${id}"]`;
const ok = (page, key) => page.locator(tid('ma-check-' + key)).getAttribute('data-ok').then(v => v === '1', () => false);
const msg = page => page.locator('p.text-emerald-600, p.text-red-600').last().textContent().catch(() => '');
const fits = page => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1);

(async () => {
  fs.mkdirSync(OUT + '/shots', { recursive: true });
  const browser = await chromium.launch();
  let { ctx, page, errors } = await open(browser);

  // Partner admin.
  await login(page, 'admin@acmetravel.fyndmytrip.com');
  check('Mobile app in the partner menu', await page.locator('a[href="/mobile-app"]').count() > 0);
  await page.goto(FE + '/mobile-app'); await page.waitForLoadState('networkidle');
  check('editor loads', await page.waitForSelector(tid('ma-editor'), { timeout: 10000 }).then(() => true, () => false));
  check('suggested app ID from the partner site', (await page.inputValue(tid('ma-app_id'))) === 'com.acmetravel.app', await page.inputValue(tid('ma-app_id')));
  check('send for build is off until ready', await page.locator(tid('ma-submit')).isDisabled());
  check('missing items listed', /App icon/.test(await page.locator(tid('ma-missing')).textContent()));
  check('preview shows', await page.locator(tid('ma-preview')).isVisible());

  // Branding.
  await page.fill(tid('ma-app_name'), 'Acme Travel');
  await page.fill(tid('ma-primary_color'), '#0055aa');
  await page.fill(tid('ma-secondary_color'), '#102a43');
  const heroColor = await page.locator(tid('ma-preview')).locator('div').nth(1).evaluate(e => getComputedStyle(e).backgroundColor);
  check('preview repaints with the main colour', heroColor === 'rgb(0, 85, 170)', heroColor);
  await page.click(tid('ma-save')); await page.waitForTimeout(800);
  check('branding saved', /Saved/.test(await msg(page)), await msg(page));

  // Icon checks.
  await page.setInputFiles(tid('ma-upload-icon'), file('small.png', png(512, 512)));
  await page.waitForTimeout(1000);
  check('wrong icon size refused', /1024/.test(await msg(page)), await msg(page));
  await page.setInputFiles(tid('ma-upload-icon'), file('alpha.png', png(1024, 1024, true)));
  await page.waitForTimeout(1000);
  check('transparent icon refused', /transparency/.test(await msg(page)), await msg(page));
  await page.setInputFiles(tid('ma-upload-icon'), file('icon.png', png(1024, 1024)));
  await page.waitForTimeout(1200);
  check('good icon accepted', await ok(page, 'icon'));
  check('icon shows in the preview', await page.locator(tid('ma-preview')).locator('img[alt="App icon"]').count() === 1);
  check('build items all done', await page.locator(tid('ma-missing')).count() === 0);
  await page.screenshot({ path: OUT + '/shots/mobile-app-01-branding.png', fullPage: true });

  // Send for build.
  await page.click(tid('ma-submit')); await page.waitForTimeout(1000);
  check('sent for build', /Sent for build/.test(await page.locator(tid('ma-status')).textContent()), await page.locator(tid('ma-status')).textContent());

  // Store accounts.
  await page.click(tid('ma-tab-stores'));
  await page.locator('input[maxlength="10"]').fill('AB12CD34EF');
  await page.check(tid('ma-apple_access_granted'));
  await page.fill(tid('ma-play_developer_id'), '1234567890123');
  await page.check(tid('ma-play_access_granted'));
  await page.click(tid('ma-save')); await page.waitForTimeout(800);
  check('Apple team and access ticked', (await ok(page, 'apple_team')) && (await ok(page, 'apple_access')));
  check('Play account and invite ticked', (await ok(page, 'play_account')) && (await ok(page, 'play_access')));
  await page.click(tid('ma-play-ours'));
  check('Play: publish under ours hides own-account fields', await page.locator(tid('ma-play_developer_id')).count() === 0);
  await page.click(tid('ma-play-partner'));

  // Listing, screenshots, reviewer.
  await page.click(tid('ma-tab-listing'));
  await page.fill(tid('ma-short_description'), 'Flights, hotels and holidays from Acme Travel');
  await page.fill(tid('ma-full_description'), 'Acme Travel has helped families in Pune travel since 2009. Book flights, hotels, buses and our own guided holidays, pay in parts, and reach our team on WhatsApp any time.');
  await page.fill(tid('ma-support_email'), 'help@acmetravel.example');
  await page.fill(tid('ma-reviewer_email'), 'review@acmetravel.fyndmytrip.com');
  await page.fill(tid('ma-reviewer_password'), 'password');
  await page.click(tid('ma-save')); await page.waitForTimeout(800);
  check('listing items done', (await ok(page, 'short_description')) && (await ok(page, 'full_description')) && (await ok(page, 'distinct')));
  check('reviewer login accepted', await ok(page, 'reviewer'));
  check('saving unchanged branding after sending does not ask for a new build', !/new build is needed/.test(await page.locator(tid('ma-editor')).textContent()));
  check('reviewer password not shown back', (await page.inputValue(tid('ma-reviewer_password'))) === '' && /Saved/.test(await page.getAttribute(tid('ma-reviewer_password'), 'placeholder')));
  for (let i = 0; i < 3; i++) { await page.setInputFiles(tid('ma-upload-screenshot'), file(`ios${i}.png`, png(1290, 2796, false, [240, 240, 250]))); await page.waitForTimeout(900); }
  for (let i = 0; i < 2; i++) { await page.setInputFiles(tid('ma-upload-screenshot'), file(`and${i}.png`, png(1080, 1920, false, [240, 250, 240]))); await page.waitForTimeout(900); }
  check('five screenshots listed', await page.locator(tid('ma-shots')).locator('img').count() === 5);
  check('screenshots fit each store', (await ok(page, 'shots_apple')) && (await ok(page, 'shots_play')));
  check('ready for the stores', /\b(\d+) of \1\b/.test(await page.locator(tid('ma-ready-count')).textContent()), await page.locator(tid('ma-ready-count')).textContent());
  await page.screenshot({ path: OUT + '/shots/mobile-app-02-listing.png', fullPage: true });
  await page.click(tid('ma-tab-guide'));
  check('approval guide', /4\.2\.6/.test(await page.locator(tid('ma-guide')).textContent()));
  await page.click(tid('ma-tab-progress'));
  check('partner sees store steps (read only)', await page.locator(tid('ma-steps')).locator('select').count() === 0);
  check('partner has no build-config download', await page.locator(tid('ma-download')).count() === 0);
  check('no page errors (partner)', errors.length === 0, errors.join(' | '));
  await ctx.close();

  // Phone layout for the partner admin.
  ({ ctx, page, errors } = await open(browser, { width: 390, height: 844 }));
  await login(page, 'admin@acmetravel.fyndmytrip.com');
  await page.goto(FE + '/mobile-app'); await page.waitForSelector(tid('ma-editor'), { timeout: 10000 }).catch(() => {});
  check('phone: no sideways scroll (branding)', await fits(page));
  await page.click(tid('ma-tab-listing')); await page.waitForTimeout(300);
  check('phone: no sideways scroll (listing)', await fits(page));
  await page.screenshot({ path: OUT + '/shots/mobile-app-03-phone.png', fullPage: true });
  await ctx.close();

  // Agents are turned away.
  ({ ctx, page, errors } = await open(browser));
  await login(page, 'agent@acmetravel.fyndmytrip.com');
  check('no Mobile app menu for agents', await page.locator('a[href="/mobile-app"]').count() === 0);
  await ctx.close();

  // Platform admin.
  ({ ctx, page, errors } = await open(browser));
  await login(page, 'admin@fyndmytrip.com');
  await page.goto(FE + '/mobile-app'); await page.waitForLoadState('networkidle');
  check('partners list loads', await page.waitForSelector(tid('ma-list'), { timeout: 10000 }).then(() => true, () => false));
  const row = page.locator(tid('ma-list')).locator('tr', { hasText: 'Acme Travel' }).first();
  check('Acme listed as sent for build', /Sent for build/.test(await row.textContent()), await row.textContent());
  await page.screenshot({ path: OUT + '/shots/mobile-app-04-admin-list.png', fullPage: true });
  await row.locator('button').click();
  await page.waitForSelector(tid('ma-editor'), { timeout: 10000 });
  const [dl] = await Promise.all([page.waitForEvent('download', { timeout: 8000 }).catch(() => null), page.click(tid('ma-download'))]);
  let cfg = null;
  if (dl) { try { cfg = JSON.parse(fs.readFileSync(await dl.path(), 'utf8')).data; } catch { /* checked below */ } }
  check('build config downloads', cfg && cfg.app_id === 'com.acmetravel.app' && cfg.storefront_host === 'acmetravel.fyndmytrip.com', cfg && JSON.stringify(cfg).slice(0, 200));
  check('build config carries the reviewer login', cfg && cfg.review && cfg.review.password === 'password');
  await page.click(tid('ma-tab-progress'));
  await page.locator(tid('ma-steps')).locator('select').nth(3).selectOption('done');
  await page.locator('select').filter({ has: page.locator('option[value="testing"]') }).first().selectOption('testing');
  await page.click(tid('ma-save')); await page.waitForTimeout(900);
  check('staff moves it to testing', /testing/i.test(await page.locator(tid('ma-status')).textContent()), await page.locator(tid('ma-status')).textContent());
  await page.screenshot({ path: OUT + '/shots/mobile-app-05-admin-progress.png', fullPage: true });
  check('no page errors (admin)', errors.length === 0, errors.join(' | '));
  await ctx.close();

  // The partner sees the step done.
  ({ ctx, page, errors } = await open(browser));
  await login(page, 'admin@acmetravel.fyndmytrip.com');
  await page.goto(FE + '/mobile-app'); await page.waitForSelector(tid('ma-editor'), { timeout: 10000 });
  await page.click(tid('ma-tab-progress'));
  check('partner sees test builds done', /Done/.test(await page.locator(tid('ma-steps')).locator('div', { hasText: 'Test builds' }).last().textContent().catch(() => '')) || /Done/.test(await page.locator(tid('ma-steps')).textContent()));
  await ctx.close();

  await browser.close();
  fs.rmSync(tmp, { recursive: true, force: true });
  fs.writeFileSync(OUT + '/ui_mobile_apps_results.json', JSON.stringify(results, null, 2));
  const failed = results.filter(r => !r.ok);
  console.log(`\nmobile apps: ${results.length - failed.length}/${results.length} passed`);
  process.exit(failed.length ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
