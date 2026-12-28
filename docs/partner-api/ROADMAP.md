# FyndMyTrip Partner API: what exists and what to build

Written Dec 27, 2026, from the code on the live branch. FyndMyTrip plans to
give its booking API to many partners (agencies, OTAs, corporate tools).
This page says what a partner can already do, what is missing before the
first real partner, and the order we recommend. Decisions that are the
owner's are listed at the end.

## What exists today

All under `/api/partner/v1` on the API host (live: `api.fyndmytrip.com`,
demo: the demo API). Code: `backend/app/Http/Controllers/Api/PartnerApiController.php`,
`backend/app/Http/Middleware/AuthenticatePartnerApi.php`, routes at the end
of `backend/routes/api.php`, spec `backend/docs/partner-api.openapi.json`,
tests `backend/tests/Feature/PartnerApiTest.php`.

| Area | What it does today |
|---|---|
| Accounts | A partner is a tenant of type `api_partner` with an `api_user`. Admin issues credentials in the tenant screen (`/tenants/{id}/api-credentials`). |
| Keys and sign-in | `client_id` + `client_secret` (secret shown once, stored hashed) swapped at `POST /token` for a one-hour bearer token. Revoke, reactivate and new secret all cut old tokens at once. |
| Limits | Per credential: allowed services, one bound website domain (checked for browser calls), requests per minute (`X-RateLimit-*` headers, 429). Token endpoint throttled per IP. Bad secrets logged as security events. |
| Services | Search, hold and confirm for flights, hotels, bus, cabs, insurance, cruises, activities. Same engines as the portal, so suppliers, markup and booking rules match. |
| Money | Prepaid partner wallet. Confirm pays the full booking total from it; a short wallet answers 402. `GET /me` shows the balance. |
| Prices | The partner's own markup rules apply. Search results never show our net (supplier) price. |
| After booking | List, read, cancellation quote, cancel. |
| Webhooks | `booking.confirmed`, `ticketed`, `cancelled`, `refunded`, `failed`. Signed (HMAC SHA-256 over timestamp and body), retried for 24 hours, a URL is switched off after 20 failures in a row. |
| Docs | `GET /docs` (readable reference) and `GET /openapi.json`. |

The note at the top of `ApiPartnerCredentialController.php` still says the
gateway is not built; that note is out of date (the gateway above exists).

## Built on Dec 28, 2026 (items 1 to 3 below; not deployed yet)

* **Test and live keys.** Each key has `environment` (`test` or `live`).
  A server takes only its own kind (`PARTNER_API_ENVIRONMENT` in `.env`,
  `config/partner_api.php`): set `test` on the demo API, keep `live` on the
  live API. A key made with no choice gets the server's own kind. Checked at
  `POST /token` and on every call; `GET /me` shows the key's environment.
* **Safe retries.** `Idempotency-Key` header on every hold, confirm and
  cancel (`app/Http/Middleware/EnsurePartnerIdempotency.php`, table
  `partner_idempotency_keys`). A resend with the same key returns the first
  answer with `Idempotent-Replayed: true`; a different request with a used
  key gets 422; a resend while the first is still running gets 409. Short
  wallet (402), busy (409/423), rate-limit (429) and server-error answers
  are not kept, so the partner can retry after them. Keys are kept 24 hours
  and pruned daily at 03:10.
* **Server IP list.** `allowed_ips` on each key: single IPv4/IPv6 addresses
  or CIDR ranges, up to 20. Empty means any address. Checked at
  `POST /token` and on every call.
* Admin sets `environment` and `allowed_ips` through the existing
  `/tenants/{id}/api-credentials` calls. The admin screen does not show the
  two fields yet.
* Deploy: run `php artisan migrate --force` (migration 000196), and add
  `PARTNER_API_ENVIRONMENT=test` to the demo API's `.env`.
* Tests: `backend/tests/Feature/PartnerApiTest.php`.

## What is missing before the first real partner

1. **Sandbox keys.** There is one kind of key. Partners need test keys that
   reach only test suppliers (TripJack UAT etc.) and a play wallet, and live
   keys that work only on the live host. Plan: an `environment` (test / live)
   on each credential; the demo API accepts only test keys, the live API only
   live keys.
2. **Safe retries (Idempotency-Key).** If a partner's network drops and it
   resends hold, confirm or cancel, a second booking or payment could follow.
   Plan: an `Idempotency-Key` header stored for 24 hours; a repeat returns
   the first answer.
3. **Server IP allow-list.** Server-to-server calls are checked by secret
   only. TripJack makes every partner whitelist its IPv4; we should too.
   Plan: optional list of IPs per credential.
4. **Lookup data.** Partners need our codes before they can search: airports,
   bus cities, hotel cities and hotel ids with content, countries and
   nationalities, insurance destinations. Plan: read-only `/static/*` calls.
5. **Documents over the API.** Ticket, voucher and policy PDFs and the GST
   invoice exist for the portal (`/flights/bookings/{id}/ticket.pdf` etc.)
   but not under `/partner/v1`. Plan: `GET /bookings/{id}/documents`.
6. **Wallet statement.** Only the balance is shown. Plan: `GET /wallet/transactions`.
7. **Certification before live keys.** Like TripJack (12 test cases plus
   logs before production): a checklist of test bookings in the sandbox,
   checked by our team, then live keys.
8. **Search load on our suppliers.** Every partner search becomes a
   supplier search from our server's one IP. TripJack's bus API allows 30
   searches a minute per IP and 100 calls a minute in all, shared by every
   partner and our own website. Plan: short search caching, per-partner
   daily search quotas and a look-to-book ratio (searches per booking).
9. **More webhook events.** `booking.held`, `booking.expired`,
   `booking.schedule_changed`, `wallet.low_balance`.
10. **Postman collection and error-code list** next to the docs.

## Later

* Self-service developer page on fyndmytrip.com (sign up, sandbox keys at
  once, live keys after certification).
* Holidays and visa (our own catalogue) as partner services.
* Train, recharge and bill payments once a supplier is signed.
* Credit (pay later) for trusted partners, under the money-approval rules
  (master admin grants, limits per person, super admin above the limit).

## Recommended order

1. Items 1 to 3 (sandbox keys, safe retries, IP allow-list): without these a
   partner can't test safely and we can't stop double bookings.
2. Items 4 to 7 (lookup data, documents, wallet statement, certification):
   what a partner's developer needs to finish an integration.
3. Items 8 to 10 (search limits, more events, Postman): before the second or
   third partner, when search load grows.

Real fares still depend on supplier access: partners can only buy what our
suppliers sell, so TripJack (and later Akbar) production keys come first for
flights, hotels, bus, cabs and insurance.

## Decisions for the owner

* Decided Dec 27, 2026 (Saravanan): partners get every service the API has
  from the start: flights, hotels, bus, cabs, insurance, cruises and
  activities. Cruises and activities come from FyndMyTrip's own listings;
  the other five depend on TripJack (and later Akbar) production access for
  real fares.
* How partners pay us: our markup on each booking, a fixed fee per ticket,
  a monthly plan, or a mix.
* Prepaid wallet only, or credit for some partners.
