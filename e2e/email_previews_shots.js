// Screenshots of every email preview (php artisan email:previews) as a desktop mail
// window (1100px), a phone (390px) and a phone in dark mode, plus checks that each
// email fits the phone width (no sideways scrolling) and has its logo and signature.
//
//   PREVIEW_URL=http://127.0.0.1:8040 OUT_DIR=e2e/results/email-shots node e2e/email_previews_shots.js
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const base = process.env.PREVIEW_URL || 'http://127.0.0.1:8040';
const out = process.env.OUT_DIR || 'e2e/results/email-shots';
const KEY = (process.env.KEY_EMAILS || 'fyndmytrip-visa_checklist.html,fyndmytrip-holiday_details.html,fyndmytrip-login_otp.html,fyndmytrip-password_reset.html,fyndmytrip-booking_confirmed.html,partner-visa_checklist.html').split(',');
fs.mkdirSync(out, { recursive: true });

(async () => {
  const browser = await chromium.launch();
  const index = await (await fetch(base + '/index.html')).text();
  const files = [...index.matchAll(/href="([^"]+\.html)"/g)].map((m) => m[1]);
  const views = [
    { name: 'desktop', viewport: { width: 1100, height: 900 }, scheme: 'light' },
    { name: 'phone', viewport: { width: 390, height: 844 }, scheme: 'light', mobile: true },
    { name: 'phone-dark', viewport: { width: 390, height: 844 }, scheme: 'dark', mobile: true },
  ];
  const problems = [];
  for (const v of views) {
    const ctx = await browser.newContext({ viewport: v.viewport, colorScheme: v.scheme, deviceScaleFactor: v.mobile ? 2 : 1, isMobile: !!v.mobile, hasTouch: !!v.mobile });
    const page = await ctx.newPage();
    for (const f of files) {
      await page.goto(`${base}/${f}`, { waitUntil: 'networkidle' });
      const info = await page.evaluate(() => ({
        overflow: document.documentElement.scrollWidth - window.innerWidth,
        brokenImages: [...document.images].filter((i) => i.offsetParent !== null && i.width > 2 && !i.naturalWidth).map((i) => i.src),
        signature: document.body.innerText.includes('Warm regards'),
      }));
      if (info.overflow > 1) problems.push(`${f} (${v.name}): ${info.overflow}px wider than the screen`);
      if (info.brokenImages.length) problems.push(`${f} (${v.name}): images not loading ${info.brokenImages.join(', ')}`);
      if (!info.signature) problems.push(`${f} (${v.name}): no signature`);
      await page.screenshot({ path: path.join(out, `${v.name}--${f.replace('.html', '.png')}`), fullPage: true });
      if (KEY.includes(f)) {
        // Small JPEG copies of the key emails: the workflow prints them into its log
        // (artifact downloads are not reachable from every place the team works).
        fs.mkdirSync(path.join(out, 'key'), { recursive: true });
        await page.screenshot({ path: path.join(out, 'key', `${v.name}--${f.replace('.html', '.jpg')}`), fullPage: true, type: 'jpeg', quality: 62 });
      }
    }
    await ctx.close();
  }
  await browser.close();
  fs.writeFileSync(path.join(out, 'problems.txt'), problems.join('\n') || 'none');
  console.log(`${files.length} emails x ${views.length} views. Problems: ${problems.length}`);
  problems.forEach((p) => console.log('FAIL ' + p));
  process.exit(problems.length ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(1); });
