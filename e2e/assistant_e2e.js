// Travel assistant chat window on the website, desktop + phone (docs/assistant/README.md).
// Needs: fresh DB (reset_db.sh), API on API_URL, frontend/ on FE_URL, and a ticketed booking whose
// contact is priya@example.com / +919812345678 (code in BOOKING_CODE), e.g. made with tinker.
//   BOOKING_CODE=FMTFL26122501 node e2e/assistant_e2e.js
const { chromium } = require('playwright');
const fs = require('fs');
const FE = process.env.FE_URL || 'http://127.0.0.1:8020', API = process.env.API_URL || 'http://127.0.0.1:8010';
const OUT = (process.env.RESULTS_DIR || '.') + '/shots', CODE = process.env.BOOKING_CODE;
fs.mkdirSync(OUT, { recursive: true });
const PHONE = { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 };
const results = [];
const check = (n, ok, d = '') => { results.push({ n, ok: !!ok }); console.log((ok ? 'PASS ' : 'FAIL ') + n + (ok ? '' : ' -> ' + d)); };
(async () => {
  const browser = await chromium.launch(process.env.CHROMIUM ? { executablePath: process.env.CHROMIUM, args: ['--no-sandbox'] } : {});
  for (const [label, opts] of [['desktop', { viewport: { width: 1366, height: 860 } }], ['phone', PHONE]]) {
    const ctx = await browser.newContext(opts); const page = await ctx.newPage(); const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    await page.route('https://api-demo.fyndmytrip.com/**', async route => {
      const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
      try { const r = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: r, headers: { ...r.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); }
    });
    await page.goto(FE + '/'); await page.waitForLoadState('networkidle').catch(() => {}); await page.waitForTimeout(800);
    // The bundle's older chat button stays in the page but hidden; only the new one shows.
    check(`${label}: one chat button`, (await page.locator('.fmt-ai-fab').count()) === 1 && (await page.locator('button[title="Chat with our assistant"]:visible').count()) <= 1
      && !(await page.locator('button[title="Chat with our assistant"]:not(.fmt-ai-fab)').first().isVisible()));
    // On the home page the button steps aside while the search form is in view (existing rule).
    await page.evaluate(() => window.scrollTo(0, 1400)); await page.waitForTimeout(700);
    await page.click('.fmt-ai-fab');
    await page.waitForSelector('.fmt-ai-bot'); await page.waitForTimeout(400);
    const greet = await page.locator('.fmt-ai-bot').first().innerText();
    check(`${label}: greeting`, /travel assistant/i.test(greet), greet);
    check(`${label}: starter chips`, (await page.locator('.fmt-ai-chip').count()) === 4);
    await page.screenshot({ path: `${OUT}/assistant-${label}-1-greeting.png` });

    const say = async t => { const n = await page.locator('.fmt-ai-bot').count(); await page.fill('.fmt-ai-input', t); await page.click('.fmt-ai-send'); await page.waitForFunction(k => document.querySelectorAll('.fmt-ai-bot').length > k, n, { timeout: 8000 }); await page.waitForTimeout(250); return page.locator('.fmt-ai-bot').last().innerText(); };

    await page.click('.fmt-ai-chip >> nth=0'); await page.waitForTimeout(900);
    const r1 = await say('Delhi to Mumbai tomorrow');
    check(`${label}: flight search answer`, /flights from Delhi to Mumbai/.test(r1), r1);
    await page.screenshot({ path: `${OUT}/assistant-${label}-2-flight-search.png` });
    await page.locator('.fmt-ai-action').last().click(); await page.waitForTimeout(1200);
    check(`${label}: link opens flight results`, /\/flights\?from=DEL&to=BOM&date=/.test(page.url()), page.url());
    if (label === 'phone') await page.click('.fmt-ai-fab');
    await page.waitForSelector('.fmt-ai-panel:not([hidden])');

    const r2 = await say('status of ' + CODE);
    check(`${label}: booking asks for email or mobile`, /email address or mobile number/.test(r2), r2);
    const r3 = await say('priya@example.com');
    check(`${label}: booking status after check`, /confirmed and ticketed/.test(r3), r3);
    await page.screenshot({ path: `${OUT}/assistant-${label}-3-booking-status.png` });

    const r4 = await say('my card is 4111 1111 1111 1111 cvv 123');
    check(`${label}: card number refused`, /don't share card numbers/.test(r4), r4);
    const mine = await page.locator('.fmt-ai-me').last().innerText();
    check(`${label}: card number masked in the chat`, !/4111/.test(mine) && /CARD NUMBER REMOVED/.test(mine), mine);
    // The booking was checked above, so a cancel becomes a ticket on it at once.
    const r5 = await say('मुझे अपनी बुकिंग रद्द करनी है');
    check(`${label}: Hindi cancel becomes a ticket for the team`, /टीम/.test(r5) && /#\d+/.test(r5), r5);
    await page.screenshot({ path: `${OUT}/assistant-${label}-4-safety-hindi.png` });
    if (label === 'phone') { const top = await page.evaluate(() => { const r = document.querySelector('.fmt-ai-send').getBoundingClientRect(); return document.elementFromPoint(r.left + 5, r.top + 5).className; }); check('phone: open chat is above the page bars', /fmt-ai-send/.test(top), top); }
    // A new visitor (no booking checked) is asked for a contact first.
    await page.evaluate(() => { localStorage.clear(); });
    await page.reload(); await page.waitForLoadState('networkidle').catch(() => {}); await page.waitForTimeout(600);
    await page.evaluate(() => window.scrollTo(0, 1400)); await page.waitForTimeout(700);
    await page.click('.fmt-ai-fab'); await page.waitForSelector('.fmt-ai-bot'); await page.waitForTimeout(300);
    const r6 = await say('I want to talk to a person');
    check(`${label}: person asks for a contact`, /mobile number or email/.test(r6), r6);
    const r7 = await say('Ravi 9876543210');
    check(`${label}: hand-off saved`, /request L\d+/.test(r7), r7);
    await page.screenshot({ path: `${OUT}/assistant-${label}-5-handoff.png` });

    // Pages without the public layout (sign-in, staff portal) never show the window.
    await page.goto(FE + '/login'); await page.waitForTimeout(1200);
    const oldHere = await page.locator('button[title="Chat with our assistant"]:not(.fmt-ai-fab)').count();
    const mineHere = await page.locator('.fmt-ai-fab:visible').count();
    check(`${label}: window shows only where the public chat would (${oldHere ? 'public' : 'not public'} page)`, mineHere === (oldHere ? 1 : 0), `old=${oldHere} mine=${mineHere}`);
    check(`${label}: no script errors`, !errors.length, errors.join(' | '));
    await ctx.close();

    // Free voice: the browser's speech recognition (faked here: it "hears" a sentence)
    // fills and sends the message, and the reply is read aloud by the device's voice.
    { const vctx = await browser.newContext(opts); const vp = await vctx.newPage();
      await vctx.addInitScript(() => {
        window.__spoken = [];
        class FakeRec { start() { setTimeout(() => { this.onresult && this.onresult({ results: [Object.assign([{ transcript: 'मुझे किसी एजेंट से बात करनी है' }], { isFinal: true })] }); this.onend && this.onend(); }, 300); } stop() {} abort() {} }
        window.SpeechRecognition = FakeRec;
        window.speechSynthesis.speak = u => window.__spoken.push({ text: u.text, lang: u.lang });
      });
      await vp.route('https://api-demo.fyndmytrip.com/**', async route => { const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
        try { const r = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: r, headers: { ...r.headers(), 'access-control-allow-origin': '*' } }); } catch (e) { await route.abort(); } });
      await vp.goto(FE + '/'); await vp.waitForLoadState('networkidle').catch(() => {});
      await vp.evaluate(() => window.scrollTo(0, 1400)); await vp.waitForTimeout(700);
      await vp.click('.fmt-ai-fab'); await vp.waitForSelector('.fmt-ai-bot'); await vp.waitForTimeout(400);
      check(`${label}: mic and read-aloud buttons show`, await vp.locator('.fmt-ai-mic').count() === 1 && await vp.locator('.fmt-ai-speaker').count() === 1);
      const n = await vp.locator('.fmt-ai-bot').count();
      await vp.selectOption('.fmt-ai-lang', 'hi');
      await vp.click('.fmt-ai-mic');
      await vp.waitForFunction(k => document.querySelectorAll('.fmt-ai-bot').length > k, n, { timeout: 8000 }); await vp.waitForTimeout(300);
      const spokenMsg = await vp.locator('.fmt-ai-me').last().innerText();
      check(`${label}: spoken words sent as a message`, /एजेंट/.test(spokenMsg), spokenMsg);
      const said = await vp.evaluate(() => window.__spoken);
      check(`${label}: reply read aloud in Hindi`, said.length >= 1 && said[said.length - 1].lang === 'hi-IN' && /टीम/.test(said[said.length - 1].text), JSON.stringify(said).slice(0, 200));
      await vp.screenshot({ path: `${OUT}/assistant-${label}-6-voice.png` });
      await vctx.close(); }
  }
  await browser.close();
  const failed = results.filter(r => !r.ok).length;
  console.log(`${results.length - failed}/${results.length} passed`);
  process.exit(failed ? 1 : 0);
})();
