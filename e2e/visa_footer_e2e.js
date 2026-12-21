// Popular visas (picture + flag cards, no photo credits, region chips, Show all, View visa / Ask our visa desk) and the SEO footer Explore columns, desktop + phone.
const { chromium } = require('playwright');
const OUT = process.env.RESULTS_DIR || '.';
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
let fails = 0, passes = 0; const ok = (c, m) => { if (c) passes++; else { fails++; console.log('FAIL', m); } };
async function page(b, w, h, mobile) {
  const p = await b.newPage({ viewport: { width: w, height: h }, deviceScaleFactor: 2, isMobile: !!mobile, hasTouch: !!mobile });
  const errs = []; p.on('pageerror', e => errs.push(String(e)));
  await p.route('https://api-demo.fyndmytrip.com/**', async r => { const q = r.request(); try { const resp = await r.fetch({ url: q.url().replace('https://api-demo.fyndmytrip.com', API) }); await r.fulfill({ response: resp, headers: { ...resp.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await r.abort(); } });
  p.errs = errs; return p;
}
(async () => {
  const b = await chromium.launch();
  for (const [tag, w, h, m] of [['desktop', 1366, 900], ['phone', 390, 844, 1]]) {
    const p = await page(b, w, h, m);
    await p.goto(FE + '/visa', { waitUntil: 'networkidle' }); await p.waitForTimeout(1200);
    const sec = await p.$('.fsp-vt-grid');
    ok(sec, tag + ' visa grid present');
    if (!sec) { await p.screenshot({ path: `${OUT}/visa-${tag}-page.png`, fullPage: true }); continue; }
    await sec.scrollIntoViewIfNeeded(); await p.waitForTimeout(1500);
    // force lazy images
    await p.$$eval('.fsp-vt-media>img', ims => ims.forEach(i => i.loading = 'eager')); await p.waitForTimeout(1500);
    const n = await p.$$eval('.fsp-vt', e => e.length); ok(n === 16, tag + ' 16 tiles shown, got ' + n);
    const imgs = await p.$$eval('.fsp-vt-media>img', e => e.map(i => [i.currentSrc, i.naturalWidth]));
    // photos that need a credit are never shown: a tile has our own photo or our drawn artwork
    ok(imgs.length === n && imgs.every(([s, nw]) => nw > 0 && (/\/img\/art\/.+\.svg$/.test(s) || !/visa-photos|wikimedia/i.test(s))), tag + ' every tile has a picture, none needing a credit ' + JSON.stringify(imgs.slice(0, 4)));
    const flags = await p.$$eval('.fsp-vt .fsp-flag', e => e.map(i => i.naturalWidth || (i.complete ? 1 : 0)));
    ok(flags.length >= n && flags.every(x => x > 0), tag + ' flags loaded ' + flags.length);
    const live = await p.$$eval('.fsp-vt', e => e.slice(0, 6).map(t => t.querySelector('h3').textContent + '|' + t.querySelector('.fsp-vt-price').textContent));
    console.log(tag, 'first tiles', live.join(' ; '));
    // countries without a live product show our service charge instead (is-svc), not a price
    ok(await p.$$eval('.fsp-vt-price:not(.is-ask):not(.is-svc)', e => e.length) === 6, tag + ' 6 live priced countries');
    const credits = await p.$$eval('.fsp-vt [class*=credit]', e => e.length); ok(credits === 0 && !/Wikimedia|CC BY|This Photo/.test(await p.$eval('main', m => m.innerText)), tag + ' no photo credits ' + credits);
    const sw = await p.evaluate(() => document.documentElement.scrollWidth - innerWidth); ok(sw <= 0, tag + ' no side scroll ' + sw);
    await p.addStyleTag({content:'header,.fsx-svcbar,#fsx-svcbar,[class*=sticky]{position:static!important}'}); await p.waitForTimeout(300);
    const box = await p.$('.fsp-vt-grid'); const par = await box.evaluateHandle(e => e.closest('section') || e.parentElement);
    await par.asElement().screenshot({ path: `${OUT}/visa-after-${tag}.png` });
    // region chip
    const chips = await p.$$eval('.fsp-vt-regions button', e => e.map(x => x.textContent)); console.log(tag, 'chips', chips.join(','));
    const eu = await p.$('.fsp-vt-regions button:has-text("Europe")');
    if (eu) { await eu.click(); await p.waitForTimeout(400); const names = await p.$$eval('.fsp-vt h3', e => e.map(x => x.textContent)); ok(names.length > 5 && names.some(x => /France|Italy|Germany/.test(x)) && !names.some(x => /Thailand|Dubai|Emirates/.test(x)), tag + ' Europe filter ' + names.slice(0,4)); }
    const all = await p.$('.fsp-vt-regions button:first-child'); await all.click(); await p.waitForTimeout(300);
    const more = await p.$('.fsp-vt-more'); ok(more, tag + ' show all button');
    if (more) { const t = await more.textContent(); await more.click(); await p.waitForTimeout(800); const n2 = await p.$$eval('.fsp-vt', e => e.length); ok(n2 >= 45, tag + ' show all -> ' + n2 + ' (' + t + ')'); }
    const ask = await p.$$eval('a.fsp-vt-btn.is-ghost', e => e.map(a => a.getAttribute('href'))); ok(ask.length > 30 && ask.every(h => /^\/contact-us\?topic=visa&country=/.test(h)), tag + ' ask links ' + ask[0]);
    if (tag === 'desktop') {
      const btn = await p.$('.fsp-vt button.fsp-vt-btn:not(.is-ghost)'); const nm = await btn.evaluate(e => e.closest('.fsp-vt').querySelector('h3').textContent);
      await btn.click(); await p.waitForTimeout(2500);
      console.log('after View visa:', p.url(), nm);
      await p.screenshot({ path: `${OUT}/visa-results-${tag}.png` });
      const cards = await p.$$eval('.fsp-visa', e => e.length); ok(cards > 0, 'view visa shows result cards ' + cards);
      const cimg = await p.$$eval('.fsp-visa img', e => e.map(i => i.naturalWidth)); console.log('result imgs', cimg.join(','));
      const card = await p.$('.fsp-visa'); if (card) { await card.scrollIntoViewIfNeeded(); await p.waitForTimeout(800); await card.screenshot({ path: `${OUT}/visa-card-after.png` }); }
    }
    ok(p.errs.length === 0, tag + ' page errors ' + p.errs.join('|'));
    // home footer
    await p.goto(FE + '/', { waitUntil: 'networkidle' }); await p.waitForTimeout(1500);
    const g = await p.$('.fhp-fgrid'); ok(g, tag + ' footer grid');
    if (g) {
      await g.scrollIntoViewIfNeeded(); await p.waitForTimeout(1500);
      const cols = await p.$$eval('.fhp-fgrid .fhp-fcol', e => e.map(c => (c.firstElementChild||{}).textContent + ':' + c.querySelectorAll('a').length));
      console.log(tag, 'footer cols', cols.join(' | '));
      ok(cols.length >= 6, tag + ' >=6 footer columns');
      const hrefs = await p.$$eval('.fhp-fgrid a', e => e.map(a => a.getAttribute('href')));
      ok(hrefs.every(h => h && h.startsWith('/')), tag + ' footer links internal');
      ok(new Set(hrefs).size === hrefs.length, tag + ' footer no duplicate links ' + (hrefs.length - new Set(hrefs).size));
      const live = await p.$('.fhp-flive') || g; await live.screenshot({ path: `${OUT}/footer-after-${tag}.png` });
      const sw2 = await p.evaluate(() => document.documentElement.scrollWidth - innerWidth); ok(sw2 <= 0, tag + ' home no side scroll');
      if (tag === 'desktop') { const links = await p.$$eval('.fhp-fgrid a', e => e.slice(0, 200).map(a => a.getAttribute('href'))); require('fs').writeFileSync(OUT + '/footer-links.txt', links.join('\n')); }
    }
    await p.close();
  }
  console.log(`passes ${passes} fails ${fails}`); await b.close(); process.exit(fails ? 1 : 0);
})();
