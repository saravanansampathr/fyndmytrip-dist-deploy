// Layout audit of the storefront: every template x every journey page x
// desktop (1366) and phone (390), in preview mode, with a stubbed API so it
// runs without a backend. For each screen it checks that:
//   - nothing makes the page scroll sideways,
//   - no content is cut off by a clipping box (scrollers are fine),
//   - no image is broken (photos fall back to artwork),
//   - customers never see "(Master)" / "(Default)" or the Templates link,
//   - airline monograms stay logo-sized,
//   - the phone checkout bar does not cover a form field,
//   - the currency picker does not stretch,
//   - side panels (filters, trip summary) fit the window or scroll, below any sticky header.
// Env: SF_URL (storefront served by e2e/spa_server.py), RESULTS_DIR,
// TEMPLATES=1,2,3 (default all), SHOTS=1 to save screenshots.
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const SF = process.env.SF_URL || 'http://127.0.0.1:8030';
const OUT = process.env.RESULTS_DIR || 'e2e/results';
const SHOTS = process.env.SHOTS === '1';
fs.mkdirSync(OUT + '/layout', { recursive: true });
const results = [];
const check = (name, ok, detail = '') => { results.push({ name, ok: !!ok, detail: String(detail).slice(0, 400) }); if (!ok) console.log('FAIL ' + name + '  -> ' + detail); };

const STUB = {
  '/whitelabel/current': { data: { name: 'FyndMyTrip (Master)', support_phone: '+91 80 4000 0000', support_email: 'support@fyndmytrip.com' } },
  '/currency-rates': { data: { base: 'INR', rates: { INR: 1, USD: 0.012, AED: 0.044 }, suggested: 'INR' } },
  '/coupons/active': { data: [{ code: 'SAVE500', discount_type: 'flat', value: 500, applicable_modules: ['flight'], min_booking_amount: 3000 }, { code: 'FLYFIRST10', discount_type: 'percentage', value: 10, applicable_modules: ['flight'], min_booking_amount: 1000 }] },
  '/packages': { data: [1, 2, 3, 4].map((i) => ({ slug: 'pkg-' + i, name: ['Kashmir Valley Getaway', 'Kerala Backwaters & Hills', 'Goa Beach Escape', 'Bali Island Bliss'][i - 1], duration_nights: 4, duration_days: 5, destination_city: 'Srinagar', sell_price: 24000 + i * 1000, currency: 'INR', cover_image_url: `https://picsum.photos/seed/x${i}/900/500` })) },
};

const PAGES = (q) => ({
  home: '#/?s=flight',
  results: '#/results/flight?' + q,
  details: '#/details/flight/PV2?' + q,
  travellers: '#/travellers/flight',
  payment: '#/payment/flight/PV-HELD',
  done: '#/done/flight/PV-DONE',
});

async function audit(page) {
  return page.evaluate(() => {
    const W = document.documentElement.clientWidth;
    const vis = (e) => { const s = getComputedStyle(e); return s.visibility !== 'hidden' && s.display !== 'none' && +s.opacity !== 0; };
    const skip = (e) => e.closest('svg, .k-scene, .k-art, .skip, [aria-hidden="true"], .st-sr');
    const cut = [];
    for (const e of document.querySelectorAll('#page *, #hdr *, #ftr *')) {
      if (skip(e) || !vis(e)) continue;
      const r = e.getBoundingClientRect();
      if (!r.width || !r.height) continue;
      // nearest clipping ancestor
      let a = e.parentElement; let clipped = null;
      while (a && a !== document.body) {
        const s = getComputedStyle(a);
        if (s.overflowX !== 'visible') { clipped = a; break; }
        a = a.parentElement;
      }
      if (clipped) {
        const s = getComputedStyle(clipped);
        if (s.overflowX === 'auto' || s.overflowX === 'scroll') continue; // a scroller: fine
        const cr = clipped.getBoundingClientRect();
        if (r.right > cr.right + 2 && r.left < cr.right - 4 && e.children.length === 0 && e.textContent.trim()) cut.push(`${e.tagName.toLowerCase()}.${String(e.className).slice(0, 30)} "${e.textContent.trim().slice(0, 30)}" r=${Math.round(r.right)} box=${Math.round(cr.right)}`);
      } else if (r.right > W + 2 && e.children.length === 0 && e.textContent.trim()) cut.push(`${e.tagName.toLowerCase()}.${String(e.className).slice(0, 30)} "${e.textContent.trim().slice(0, 30)}" r=${Math.round(r.right)} W=${W}`);
    }
    const imgs = [...document.querySelectorAll('img')].filter((i) => vis(i) && i.complete && !i.naturalWidth).map((i) => i.src.slice(0, 80));
    const text = document.body.innerText;
    const hdrTpl = [...document.querySelectorAll('#hdr a, #ftr a')].filter((a) => /templates/i.test(a.textContent) && vis(a)).length;
    const mono = [...document.querySelectorAll('.k-mono')].filter(vis).map((m) => m.getBoundingClientRect()).filter((r) => r.width > 64 || r.height > 64).length;
    const cur = document.querySelector('.cur-select'); const curW = cur && vis(cur) ? cur.getBoundingClientRect().width : 0;
    // Side panels that stick while the page scrolls must fit the window (or scroll on their own)
    // and must not slide under a sticky header.
    const hdr = document.querySelector('#hdr > *'); const hs = hdr && getComputedStyle(hdr).position === 'sticky' && hdr.getBoundingClientRect().width > innerWidth * 0.6 ? hdr.getBoundingClientRect().height : 0;
    const panels = [...document.querySelectorAll('#page .filters, #page .sticky, #page .mini-sum, #page .pay-dark')].filter((e) => vis(e) && getComputedStyle(e).position === 'sticky').map((e) => {
      const s = getComputedStyle(e); const tall = e.getBoundingClientRect().height > innerHeight - 8 && !['auto', 'scroll'].includes(s.overflowY);
      const under = parseFloat(s.top) < hs - 1;
      return tall || under ? `${e.className} ${tall ? 'taller than the window' : ''}${under ? ` top ${s.top} under a ${Math.round(hs)}px header` : ''}` : '';
    }).filter(Boolean);
    return { scrollW: document.documentElement.scrollWidth, W, cut: [...new Set(cut)].slice(0, 5), imgs, master: /\((master|default)\)/i.test(text), hdrTpl, mono, curW, panels };
  });
}

// The phone checkout bar must not sit on top of a form field when the page
// is scrolled so that field is in view.
async function ctaCovers(page) {
  return page.evaluate(async () => {
    const bar = document.querySelector('.m-bar') || document.querySelector('.ota-cta');
    if (!bar) return '';
    const fields = [...document.querySelectorAll('#page input:not([type=hidden]):not([type=radio]):not([type=checkbox]), #page select, #page h2, #page h3')].filter((f) => f.offsetParent && !bar.contains(f));
    for (const f of fields) {
      const top = f.getBoundingClientRect().top + scrollY;
      window.scrollTo(0, Math.max(0, top - innerHeight / 2));
      await new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r)));
      const a = f.getBoundingClientRect(); const b = bar.getBoundingClientRect();
      if (b.height && a.bottom > b.top + 2 && a.top < b.bottom - 2 && a.right > b.left && a.left < b.right) return `${f.tagName} ${f.name || f.textContent.trim().slice(0, 20)}`;
    }
    return '';
  });
}

(async () => {
  const { TEMPLATES } = await import(path.resolve(__dirname, '../storefront/js/templates.js'));
  const only = (process.env.TEMPLATES || '').split(',').filter(Boolean).map(Number);
  const list = only.length ? TEMPLATES.filter((t) => only.includes(t.id)) : TEMPLATES;
  const browser = await chromium.launch();
  const day = new Date(Date.now() + 10 * 864e5).toISOString().slice(0, 10);
  const q = new URLSearchParams({ origin: 'DEL', destination: 'BOM', departure_date: day, adults: '2', cabin_class: 'economy' }).toString();
  const errors = [];
  for (const [dev, opts] of [['desktop', { viewport: { width: 1366, height: 860 } }], ['phone', { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true }]]) {
    const ctx = await browser.newContext(opts);
    await ctx.route(/api(-demo)?\.fyndmytrip\.(in|com)\/api\//, (r) => {
      const p = new URL(r.request().url()).pathname.replace(/^\/api/, '');
      const body = STUB[p];
      return body ? r.fulfill({ json: body, headers: { 'access-control-allow-origin': '*' } }) : r.fulfill({ status: 404, json: { message: 'Not found' }, headers: { 'access-control-allow-origin': '*' } });
    });
    await ctx.route(/fonts\.(googleapis|gstatic)\.com|picsum\.photos/, (r) => r.abort());
    for (const t of list) {
      const page = await ctx.newPage();
      page.on('pageerror', (e) => errors.push(`t${t.id} ${dev}: ${e.message}`));
      for (const [name, hash] of Object.entries(PAGES(q))) {
        const tag = `t${t.id} ${t.name} ${dev} ${name}`;
        const loaded = await page.goto(`${SF}/index.html?template=${t.id}&preview=1${hash}`, { waitUntil: 'networkidle' }).then(() => '', (e) => e.message.split('\n')[0]);
        await page.waitForTimeout(350);
        // A page that did not load or render would pass every check below, so it fails here.
        const rendered = !loaded && await page.waitForFunction(() => (document.querySelector('#page')?.innerText || '').trim().length > 20, null, { timeout: 8000 }).then(() => true, () => false);
        check(`${tag}: page renders`, rendered, loaded || 'empty #page');
        if (!rendered) continue;
        const a = await audit(page);
        check(`${tag}: no sideways scroll`, a.scrollW <= a.W + 1, `${a.scrollW} > ${a.W}`);
        check(`${tag}: nothing cut off`, !a.cut.length, a.cut.join(' | '));
        check(`${tag}: no broken images`, !a.imgs.length, a.imgs.join(' '));
        check(`${tag}: brand shown without (Master)`, !a.master);
        check(`${tag}: no Templates link for customers`, !a.hdrTpl, a.hdrTpl);
        check(`${tag}: airline logos stay logo-sized`, !a.mono, a.mono);
        check(`${tag}: currency picker is compact`, a.curW < 140, a.curW);
        check(`${tag}: side panels stay in the window`, !a.panels.length, a.panels.join(' | '));
        if (dev === 'phone' && ['details', 'travellers', 'payment'].includes(name)) {
          const c = await ctaCovers(page);
          check(`${tag}: checkout bar never covers a field`, !c, c);
        }
        if (SHOTS) await page.screenshot({ path: `${OUT}/layout/t${t.id}-${name}-${dev}.png`, fullPage: false });
      }
      await page.close();
    }
    await ctx.close();
  }
  check('no script errors', !errors.length, errors.slice(0, 5).join(' | '));
  await browser.close();
  const failed = results.filter((r) => !r.ok);
  fs.writeFileSync(`${OUT}/layout_audit_results.json`, JSON.stringify({ passed: results.length - failed.length, failed: failed.length, results }, null, 1));
  console.log(`layout audit: ${results.length - failed.length}/${results.length} passed`);
  process.exit(failed.length ? 1 : 0);
})();
