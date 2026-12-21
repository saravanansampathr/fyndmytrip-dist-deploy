// Popular visas (picture + flag cards, no photo credits, region chips, search, Show all, View visa / Visa details panel with the visa terms; no not-an-embassy notice on the cards) and the SEO footer Explore columns, desktop + phone.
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
    if (more) { const t = await more.textContent(); await more.click(); await p.waitForTimeout(800); const n2 = await p.$$eval('.fsp-vt', e => e.length); ok(n2 >= 190, tag + ' show all -> ' + n2 + ' (' + t + ')'); }
    const det = await p.$$eval('button.fsp-vt-btn.is-ghost', e => e.map(a => a.textContent)); ok(det.length > 150 && det.every(t => t === 'Visa details'), tag + ' visa details buttons ' + det.length);
    ok(!(await p.$('.fsp-vt-grid [data-testid=fsp-visa-disclaimer]')) && !/not an embassy/i.test(await p.$eval('.fsp-vt-grid', g => g.innerText)), tag + ' no not-an-embassy notice on the cards (owner, 20 Dec)');
    // search
    const sq = await p.$('.fsp-vt-search input'); ok(sq, tag + ' country search box');
    await sq.fill('peru'); await p.waitForTimeout(400);
    const hits = await p.$$eval('.fsp-vt h3', e => e.map(x => x.textContent)); ok(hits.length === 1 && /Peru/.test(hits[0]), tag + ' search peru -> ' + hits.join(','));
    await sq.fill('zzzz'); await p.waitForTimeout(300); ok(await p.$('.fsp-vt-none a[href^="/contact-us?topic=visa"]'), tag + ' no-match message links to the visa desk');
    await sq.fill('cote'); await p.waitForTimeout(300); ok((await p.$$('.fsp-vt')).length >= 1, tag + ' accent-free search finds Côte d\'Ivoire');
    await sq.fill('peru'); await p.waitForTimeout(300);
    // details panel
    await p.click('.fsp-vt button.fsp-vt-btn.is-ghost'); await p.waitForSelector('[data-testid=fsp-visa-info]'); await p.waitForTimeout(1200);
    const info = await p.$eval('[data-testid=fsp-visa-info]', d => ({ t: d.querySelectorAll('.fsp-vi-type').length, docs: d.querySelectorAll('.fsp-vi-docs li').length, dd: d.querySelectorAll('.fsp-vi-dd li').length, disc: !!d.querySelector('[data-testid=fsp-visa-terms]'), credit: !!d.querySelector('[class*=credit]'), text: d.innerText }));
    ok(info.t >= 1 && info.docs >= 3 && info.dd >= 6 && info.disc && !info.credit, tag + ' details panel: types ' + info.t + ', docs ' + info.docs + ', dos/donts ' + info.dd + ', visa terms ' + info.disc + ', credit ' + info.credit);
    ok(!/akbar|journey ?meister|atlys|₹\s?\d|rs\.?\s?\d/i.test(info.text), tag + ' details show no supplier names or supplier prices');
    ok(!/money[ -]?back|100\s*%|guaranteed|assured/i.test(info.text), tag + ' details make no guaranteed-visa promise');
    await p.screenshot({ path: `${OUT}/visa-details-${tag}.png` }); await p.evaluate(() => document.querySelectorAll('.fsp-vi,.fsp-vi-back,.fsp-vi-body').forEach(d => d.scrollTop = d.scrollHeight)); await p.waitForTimeout(300); await p.screenshot({ path: `${OUT}/visa-details-end-${tag}.png` });
    const sw3 = await p.evaluate(() => document.documentElement.scrollWidth - innerWidth); ok(sw3 <= 0, tag + ' details no side scroll');
    await p.keyboard.press('Escape'); await p.waitForTimeout(300); ok(!(await p.$('[data-testid=fsp-visa-info]')), tag + ' Escape closes details');
    await sq.fill(''); await p.waitForTimeout(300);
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
