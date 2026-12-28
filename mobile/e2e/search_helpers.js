// Shared by the app suites: press Search and answer what the search card
// still asks for. Holidays ask for a destination, visas for the country,
// insurance for every traveller's date of birth (Dec 25 search cards): the
// app opens that picker instead of searching without it.
const tid = (id) => `[data-testid="${id}"]`;

async function completeSearch(page, timeout = 40000) {
  await page.locator(tid('search-btn')).first().click({ timeout: 15000 });
  const end = Date.now() + timeout;
  while (Date.now() < end) {
    if (await page.locator(tid('result-card')).count()) return;
    // A place picker (destination, country): take the first suggestion.
    const opt = page.locator('[data-testid*="-opt-"]').first();
    if (await opt.count() && await opt.isVisible().catch(() => false)) { await opt.click(); await page.waitForTimeout(400); continue; }
    // Insurance: every traveller's date of birth.
    const dob = page.locator(tid('dob-0'));
    if (await dob.count() && await dob.isVisible().catch(() => false)) {
      const inputs = page.locator('[data-testid^="dob-"] input, input[data-testid^="dob-"]');
      const n = await inputs.count();
      if (n) for (let i = 0; i < n; i++) await inputs.nth(i).fill('1990-05-10');
      else await dob.fill('1990-05-10').catch(async () => dob.locator('input').first().fill('1990-05-10'));
      await page.locator(tid('dobs-done')).click();
      await page.waitForTimeout(400);
      if (await page.locator(tid('search-btn')).count() && !(await page.locator(tid('result-card')).count())) await page.locator(tid('search-btn')).first().click().catch(() => {});
      continue;
    }
    // Back on the card with everything answered: search.
    const btn = page.locator(tid('search-btn')).first();
    if (await btn.count() && await btn.isVisible().catch(() => false) && !(await page.locator(tid('results-loading')).count())) {
      await page.waitForTimeout(600);
      if (!(await page.locator(tid('result-card')).count()) && await btn.isVisible().catch(() => false)) await btn.click().catch(() => {});
    }
    await page.waitForTimeout(500);
  }
  await page.locator(tid('result-card')).first().waitFor({ timeout: 1000 });
}

module.exports = { completeSearch };
