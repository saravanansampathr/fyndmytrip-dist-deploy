# Dependency advisories, 14 Dec 2026

From 7 to 10 Dec 2026, ten new advisories against four PHP packages made `composer audit`
(the `deps` job in `.github/workflows/security.yml`) fail on main, so every open PR showed
red. All ten are fixed by patch releases. No application code changes were needed.

| Package | Before | After | composer.json |
|---|---|---|---|
| laravel/framework | 12.75.0 | **12.77.0** | `^12.77` (was `^12.74`) |
| guzzlehttp/guzzle | 7.17.2 | **7.18.0** | via Laravel |
| laravel/pint (dev only) | 1.30.4 | **1.32.3** | `^1.32.2` (was `^1.13`) |
| masterminds/html5 (via dompdf) | 2.11.0 | **2.13.0** | via dompdf |

Composer also took the patch releases that came with them: guzzlehttp/psr7 2.13.7,
league/commonmark 2.10.12, laravel/prompts 0.3.29, Symfony 7.4.26 components and
polyfills 1.44.1. No package moved a minor version on the Laravel side.

| Advisory | Package | Fixed in | What it was |
|---|---|---|---|
| GHSA-mgcq-m6gm-6rf9, GHSA-584h-q53v-xhgf | framework | 12.76.0 | A trusted proxy passed `X-Forwarded-Prefix` through unchecked, so a value like `//evil.example` moved the host of every URL Laravel generated (signed links, password-reset style mails) |
| GHSA-ghf7-h74p-xxrm | framework | 12.76.0 | Same header, unescaped inside Vite asset tags (HTML injection) |
| GHSA-95r9-r7qm-3h5q | framework | 12.76.0 | Placeholders such as `:attribute` inside wildcard array keys were expanded again in the validation message, so a small body could blow up memory |
| GHSA-fm9p-5jp3-v552 | framework | 12.76.0 | `RedirectResponse::enforceSameOrigin()` could be bypassed with a backslash in the URL |
| GHSA-4829-mfp9-g3rr | framework | 12.77.0 | Two-argument `whereRelation()`, `wherePivot()`, `whereNot()` took an operator-like value such as `<>` as the operator |
| GHSA-q8xj-qg45-4pvq | guzzle | 7.17.4 | Response header lines misread as separate headers (low) |
| GHSA-x3fj-vxgr-g763 | pint | 1.32.2 | Arbitrary file write outside the project when formatting |
| GHSA-pj59-fvjc-74pp, GHSA-6c7p-58mg-f5jv | masterminds/html5 | 2.12.0 | Quadratic parse-error work, unescaped `xmlns:*`, form-feed attributes turning into dangerous ones |

## Were we exposed?

- **X-Forwarded-Prefix: small, once `TRUSTED_PROXIES` is set** (docs/deploy/DOMAINS.md asks
  for Cloudflare's ranges on live). Cloudflare forwards a visitor's own `X-Forwarded-Prefix`
  header, so a visitor could set it. Our mail links are built from `config('app.frontend_url')`
  or, for the signed unsubscribe link, in console commands with no request, so no mail
  carried a forged host. Media URLs come from the storage disk config. The one request-built
  URL is the `servers` entry of the partner API OpenAPI spec, which goes back to the same
  caller. We don't render Vite tags (the API serves no Blade pages with assets). The fix
  still matters because any future `url()`/`route()` in a request would have been open.
- **Validation message memory: yes, on public routes** that validate arrays with `x.*`
  rules (holiday quote/booking travellers, flight passengers, search filters).
- **enforceSameOrigin, whereRelation/whereNot/wherePivot: no.** `app/` calls none of them.
  The payment return URL check in `PaymentCheckoutController` does its own host comparison.
- **Guzzle: low.** Only responses from our own suppliers, gateways and AI provider are parsed.
- **Pint: no on servers.** It is a dev tool; servers install `--no-dev`.
- **html5: low.** Only dompdf uses it, on our own ticket/invoice templates with escaped
  values. `HtmlSanitizer` (CMS pages) uses PHP's libxml, not this parser.

## Tests

`backend/tests/Feature/DecemberAdvisoryRegressionTest.php` (5 tests):

- all four packages are at or above the fixed versions;
- a forged `X-Forwarded-Prefix` (`//evil.example`, `@evil.example`, `evil.example/x`) through a
  trusted proxy leaves `URL::to()` and the signed unsubscribe link on our host;
- a `:input:attribute` wildcard key stays literal text in the validation message;
- two-argument `whereNot('email', '<>')` compares with the value `<>`;
- `enforceSameOrigin()` never sends a target that names another host, including `evil.example%5C@our-host` (browsers read that as evil.example).

The prefix, validation-message, `whereNot` and redirect tests were each checked to fail on the old lock file (Laravel 12.75.0 with Symfony http-foundation 7.4.25).

The full backend suite (456 tests) passes on the new lock file, and `composer audit --locked`
reports no advisories.

## Deploy

Not deployed. Deploying is a vendor swap like 3 Dec (memory note and
`LARAVEL_ADVISORIES_2026-12.md`): `composer install --no-dev` from this lock file, strip
`vendor/**/.git`, swap `vendor/` + `composer.json` + `composer.lock` on the server, then
`php artisan config:cache`. `.env` and `app/` are untouched.
