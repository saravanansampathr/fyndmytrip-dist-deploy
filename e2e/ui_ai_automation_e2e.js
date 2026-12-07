// AI & automation page, in a browser, against the local API with
// e2e/ai_automation_seed.php loaded (8 weeks of history):
//  - menu entry for admins only; page loads with briefing, KPIs, forecast
//    chart, anomalies (yesterday's failures), demand ideas, segments;
//  - Auto-ticketing: the queue lists the retrying booking; "Run now"
//    tickets the paid booking the supplier refused; settings save;
//  - Workflows: add a ready-made rule, switch it on, test it on past
//    bookings, build a custom rule in the editor;
//  - Ask your data: a plain question returns an answer and a chart;
//  - Your AI: built-in by default, saving "none" keeps it free;
//  - phone width: no sideways scrolling. Screenshots to RESULTS_DIR/ai.
// Env: API_URL, FE_URL, RESULTS_DIR. Run via e2e/run.sh.
const { chromium } = require('playwright');
const fs = require('fs');
const path = require('path');

const API = process.env.API_URL || 'http://127.0.0.1:8010';
const FE = process.env.FE_URL || 'http://127.0.0.1:8020';
const OUT = path.join(process.env.RESULTS_DIR || 'e2e/results', 'ai');
fs.mkdirSync(OUT, { recursive: true });
const results = [];
const check = (name, ok, detail = '') => { results.push({ name, ok: !!ok, detail: String(detail).slice(0, 300) }); console.log((ok ? 'PASS ' : 'FAIL ') + name + (ok ? '' : '  -> ' + detail)); };

async function context(browser, opts = {}) {
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 }, deviceScaleFactor: 2, ...opts });
  await ctx.route('https://api-demo.fyndmytrip.com/**', async (route) => {
    const req = route.request(); const headers = { ...req.headers() }; delete headers.host;
    try { const r = await route.fetch({ url: req.url().replace('https://api-demo.fyndmytrip.com', API), headers }); await route.fulfill({ response: r, headers: { ...r.headers(), 'access-control-allow-origin': '*' } }); } catch { await route.abort(); }
  });
  await ctx.route(/fonts\.(googleapis|gstatic)\.com|picsum\.photos/, (r) => r.abort());
  return ctx;
}
const settle = async (p, ms = 600) => { await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(ms); };
async function login(p, email) {
  await p.goto(FE + '/login');
  await p.fill('input[type=email]', email); await p.fill('input[type=password]', 'password');
  await p.click('button[type=submit]'); await settle(p, 1200);
}
const shot = (p, name, full = true) => p.screenshot({ path: path.join(OUT, name), fullPage: full });

(async () => {
  const browser = await chromium.launch();
  const errors = [];
  const ctx = await context(browser); const p = await ctx.newPage();
  p.on('pageerror', (e) => errors.push(e.message));
  await login(p, 'admin@fyndmytrip.com');

  check('menu has AI & automation for super admin', await p.locator('a[href="/ai-automation"]').count() > 0);
  await p.goto(FE + '/ai-automation'); await settle(p, 1500);
  await p.waitForSelector('[data-testid=fai-briefing]', { timeout: 20000 }).catch(() => {});
  const brief = await p.locator('[data-testid=fai-briefing] li').allTextContents();
  check('briefing has lines', brief.length >= 3, brief.join(' | '));
  check('briefing mentions the forecast', brief.some((l) => /Expected next 7 days/.test(l)), brief[0]);
  check('forecast chart drawn', await p.locator('svg.fai-chart path.fai-fc').count() === 1);
  const anomalies = await p.locator('[data-testid=fai-anomalies] li').allTextContents();
  check('anomaly: yesterday\'s failed bookings', anomalies.some((t) => /Failed bookings/.test(t)), anomalies.join(' | '));
  check('demand idea for a searched-but-not-booked route', (await p.textContent('.fai-page')).includes('DEL → BKK'));
  check('customer segments donut', await p.locator('.fai-donut svg circle').count() >= 3);
  await shot(p, '01-insights-desktop.png');
  await p.click('.fai-seg button:has-text("Sales")'); await p.waitForTimeout(200);
  check('forecast switches to sales', await p.locator('.fai-seg button.on').textContent() === 'Sales');

  // Auto-ticketing
  await p.click('[data-testid=fai-tab-ticketing]'); await settle(p, 300);
  const queue = await p.locator('[data-testid=fai-queue] tbody tr').allTextContents();
  check('queue shows the retrying booking', queue.some((t) => /Retrying/.test(t) && /timeout/.test(t)), queue.join(' | '));
  await shot(p, '02-auto-ticketing-queue.png');
  await p.click('button:has-text("Run now")'); await settle(p, 800);
  const msg = await p.locator('.fai-msg').first().textContent();
  check('Run now tickets the refused paid booking', /1 ticketed/.test(msg), msg);
  const runs = await p.locator('.fai-log li').allTextContents();
  check('activity log shows the rescue', runs.some((t) => /Ticketed automatically on attempt 1/.test(t)), runs.slice(0, 3).join(' | '));
  await p.fill('input[value="2, 5, 15, 30"]', '1, 3, 10');
  await p.click('[data-testid=fai-save-settings]'); await settle(p, 300);
  check('settings saved', /Saved/.test(await p.locator('.fai-msg').first().textContent()));
  await shot(p, '03-auto-ticketing-after-run.png');

  // Workflows
  await p.click('[data-testid=fai-tab-workflows]'); await settle(p, 500);
  await p.click('[data-testid=fai-recipe-vip_alert]'); await settle(p, 500);
  check('recipe added switched off', await p.locator('[data-testid=fai-rules] li').count() === 1 && await p.locator('[data-testid=fai-rules] li.on').count() === 0);
  await p.click('[data-testid=fai-rules] .fai-switch i'); await settle(p, 500);
  check('rule switched on', await p.locator('[data-testid=fai-rules] li.on').count() === 1);
  await p.click('button:has-text("Test on past bookings")'); await settle(p, 500);
  const prev = await p.locator('.fai-prev').textContent().catch(() => '');
  check('dry run on past bookings', /would have acted on \d+ bookings/.test(prev), prev);
  await p.click('[data-testid=fai-recipe-pay_nudge]'); await settle(p, 400);
  await shot(p, '04-workflows.png');
  await p.click('[data-testid=fai-new-rule]'); await settle(p, 300);
  await p.fill('[data-testid=fai-rule-editor] input[placeholder^="e.g."]', 'Hotel upsell for Dubai flyers');
  await p.selectOption('[data-testid=fai-rule-editor] select >> nth=0', 'booking_ticketed');
  await p.click('[data-testid=fai-rule-editor] .fai-chips button:has-text("Flights")');
  await p.selectOption('[data-testid=fai-rule-editor] label:has-text("Domestic / international") select', 'yes');
  await p.fill('[data-testid=fai-rule-editor] label:has-text("Subject") input', 'Your stay in {{travel_date}}?');
  await p.fill('[data-testid=fai-rule-editor] textarea', 'Hi {{customer_name}}, your flight {{booking_code}} is booked. Add a hotel and save 10%: {{manage_url}}');
  await shot(p, '05-rule-editor.png');
  await p.click('[data-testid=fai-rule-save]'); await settle(p, 600);
  check('custom rule saved', (await p.locator('[data-testid=fai-rules] li').allTextContents()).some((t) => /Hotel upsell/.test(t) && /international/.test(t)));

  // Ask your data
  await p.click('[data-testid=fai-tab-ask]'); await settle(p, 300);
  await p.fill('[data-testid=fai-ask-input]', 'Sales by service last 30 days'); await p.click('.fai-ask button'); await settle(p, 600);
  const ans = await p.locator('[data-testid=fai-answer]').textContent().catch(() => '');
  check('ask: answer with total and top service', /Sales, last 30 days: ₹[\d,]+\. Top: /.test(ans), ans);
  check('ask: bar chart', await p.locator('.fai-bar').count() >= 3);
  await shot(p, '06-ask-your-data.png');
  await p.click('.fai-chips button:has-text("Daily bookings last 30 days")'); await settle(p, 600);
  check('ask: daily question draws a line chart', await p.locator('svg.fai-chart').count() === 1);

  // Your AI
  await p.click('[data-testid=fai-tab-ai]'); await settle(p, 300);
  check('AI defaults to the free built-in mode', await p.locator('.fai-radios label.on').textContent().then((t) => /No AI service/.test(t)));
  await p.click('.fai-radios label:has-text("OpenAI-style")'); await p.waitForTimeout(150);
  check('self-hosted / OpenAI-style form shows address + model', await p.locator('input[placeholder="https://api.groq.com/openai/v1"]').count() === 1);
  await shot(p, '07-your-ai-optional.png');
  await p.click('.fai-radios label:has-text("No AI service")');
  await p.click('[data-testid=fai-provider-save]'); await settle(p, 400);
  check('saving "none" keeps it free', /Built-in rules only/.test(await p.locator('.fai-msg').last().textContent()));

  // Phone
  const ph = await context(browser, { viewport: { width: 390, height: 844 }, deviceScaleFactor: 3, isMobile: true, hasTouch: true });
  const pp = await ph.newPage(); pp.on('pageerror', (e) => errors.push('phone: ' + e.message));
  await login(pp, 'admin@fyndmytrip.com');
  await pp.goto(FE + '/ai-automation'); await settle(pp, 1500);
  const over = await pp.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  check('phone: no sideways scrolling', over <= 1, over);
  await pp.screenshot({ path: path.join(OUT, '08-phone-insights.png'), fullPage: false });
  await ph.close();

  // Agent: no menu entry, page refuses.
  const ag = await context(browser); const ap = await ag.newPage();
  await login(ap, 'agent@fyndmytrip.com');
  check('agent has no AI & automation menu', await ap.locator('a[href="/ai-automation"]').count() === 0);
  await ag.close();

  check('no page errors', errors.length === 0, errors.join(' | '));
  await browser.close();
  fs.writeFileSync(path.join(OUT, 'ai_results.json'), JSON.stringify(results, null, 2));
  const failed = results.filter((r) => !r.ok).length;
  console.log(`${results.length - failed}/${results.length} AI & automation checks passed`);
  process.exit(failed ? 1 : 0);
})();
