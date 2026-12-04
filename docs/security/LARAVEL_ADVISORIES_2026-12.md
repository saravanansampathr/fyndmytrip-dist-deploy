# Laravel advisories, 3 Dec 2026

`composer audit` (the `deps` job in `.github/workflows/security.yml`) started failing on
3 Dec 2026 for two new `laravel/framework` advisories. Both are fixed by moving from
12.71.0 to **12.75.0** (`composer.json` now requires `^12.74`). Composer also took the
patch releases guzzlehttp/guzzle 7.17.2, league/commonmark 2.10.11 and nesbot/carbon
3.15.2 along with it. No code changes were needed.

| Advisory | Severity | Fixed in | What it was |
|---|---|---|---|
| CVE-2026-142611 / GHSA-cq3g-fj94-c8p3 | Medium | 12.73.0 | An array element whose key is `""` (JSON `{"rates": {"": {...}}}`) skipped `Rule::forEach()`, `array:keys` and wildcard parameters such as `required_if:rates.*.rate_type,...` |
| CVE-2026-142612 / GHSA-8h64-cpq2-9h2g | High | 12.74.0 | A small JSON body with one very long key over a big array made `TrimStrings` / `ConvertEmptyStringsToNull` burn CPU and memory before routing and auth. Unauthenticated; a few requests could tie up every PHP worker |

## Were we exposed?

**DoS (142612): yes, on every route.** We use Laravel's default global middleware, so any
public POST (sign-in, search, guest booking) went through the slow path before throttle,
bot check or auth. 12.74 caps the total key size at 20 MB and answers 413.

**Empty-key bypass (142611): one place, no money impact.** We checked every `x.*` rule in
`app/`. Plain per-element rules (`items.*.net_amount => min:0`, `travelers.*.occupancy_type
=> in:...`, `passengers.*.first_name => required`, loyalty `services.*.earn_percent`)
were already applied to an empty key on 12.71, so prices, traveller types and rates were
never skipped. We don't use `Rule::forEach()` or `array:keys` anywhere. The only wildcard
parameters are the holiday rate rules in `HolidayPackageController`
(`rates.*.month|start_date|end_date => required_if:rates.*.rate_type,...`). On 12.71 a
staff or partner package editor could save a month/season/departure rate with no month or
dates under key `""`. That rate never priced anything, because
`HolidayPackageRate::covers()` needs the month or both dates, so travellers were never
charged a wrong price. On 12.75 the save is refused with 422.

## Tests

`backend/tests/Feature/LaravelAdvisoryRegressionTest.php` (9 tests):

- the framework is at 12.74.0 or later;
- the holiday rate case above is refused (fails on 12.71);
- an amplified-key JSON body to `/api/auth/login` gets 413 within 5 s (fails on 12.71);
- guards that stay green: an empty-key holiday traveller, quote line with a negative net,
  nameless flight passenger and out-of-range loyalty rate are all refused, nothing is
  booked or charged, and ordinary JSON bodies still pass.
