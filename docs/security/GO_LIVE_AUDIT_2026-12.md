# FyndMyTrip go-live security audit (December 2026)

Date: 2 Dec 2026. Builds on the November review in [SECURITY_REVIEW.md](SECURITY_REVIEW.md) (PR #10) and looks again at everything that moves money, plus who can open which page. Tested only on a local copy with test gateway answers; no live payment account was used.

Severity: **Critical** = money or other people's data can be taken today by an ordinary sign-up or partner login. **High** = serious abuse by a logged-in business user. **Decision** = works as built, but the rule itself should be chosen by FyndMyTrip.

## 1. Fixed in this change

| # | Sev | What was wrong | What it does now |
|---|---|---|---|
| G-1 | Critical | **Any traveller could open the back office of the site they signed up on.** Travellers sit in the same account as the site's admins (FyndMyTrip's customers in the master account, a partner's customers in the partner's account). Many admin pages only checked "same account", so a free sign-up could list every booking, payment and wallet ledger of the site, read every support ticket, see the tenant list, sales and analytics reports, inventory and supplier connections, and edit the white-label domain, branding and support email, create partner API keys and cashback rules. | A traveller login now works only on traveller pages (own profile, two-factor, privacy, own trips and cancellations, booking and paying, wallet, rewards, fare alerts, saved travellers, wishlist, reviews, own support tickets, invoices). Every other signed-in page answers 403 **by default**, so a new admin page is closed to travellers from day one (`RestrictCustomerSessions`). Support tickets are limited to the traveller's own. A test calls every signed-in page as a traveller and fails if one is open. |
| G-2 | Critical | **A small payment could confirm a bigger booking.** After opening the card/UPI page, the user could change the wallet part, add seats/meals, or apply a coupon or points; the old, smaller gateway order still confirmed the booking. | The price is checked again when the payment comes back: what the gateway took plus the wallet part must equal the booking's price at that moment, or the payment is refused (402, logged as `pay_amount_mismatch`) and the booking stays on hold. Changing the wallet split opens a new gateway order. |
| G-3 | Critical | **Agents and partners could approve their own offline deposits.** The same roles could submit and approve "I paid by NEFT" requests, so an agent could credit their own wallet with any amount and spend it on real tickets. Two approvals at the same moment could also credit twice. | Offline deposits are approved or rejected only by FyndMyTrip finance staff, never by the person who asked, and the request is locked so it is credited once. |
| G-4 | Critical | **Refunds of money never paid.** A hold that was never paid (then cancelled) could be "refunded" to a wallet in full. A partner admin could also mark a ticketed booking cancelled by hand (without cancelling with the airline) and refund it to a wallet. | A refund to a wallet or card can never be more than was actually paid for that booking and not yet refunded (`refund_over_paid` is logged). Partners can no longer cancel paid bookings by hand or refund to wallets; travellers cancel through My Trips (which cancels with the supplier), and partners refund by card only for payments their own gateway collected. |
| G-5 | Critical | **Business logins could pay themselves cashback and commission.** Any agent or partner admin could create a cashback rule of 100% (or more), and partners could set commission for their agents. Both are paid out of FyndMyTrip's margin into wallets. | Only FyndMyTrip staff create, change or delete cashback and commission rules. Cashback percentage is capped at 100% and fixed amounts at 1 crore. |
| G-6 | High | **Partner staff could change the partner's site and create API keys.** Any login inside a white-label account (including junior staff users) could edit the white-label profile/domain and issue partner API keys. | Only the partner's admin (or FyndMyTrip staff) changes the white-label profile; API keys need a partner admin or agent owner. |
| G-7 | High | **Account list leaked outside the user's branch.** The tenant list and tenant details accepted any parent id. | Non-staff see only their own branch; travellers see none. |
| G-8 | High | **Suspended users kept working.** Suspending or deactivating a login did not stop tokens already issued. | Any non-active login gets 401 on its next request and the token is deleted. |

Each fix has a test in `backend/tests/Feature/GoLiveSecurityAuditTest.php`. Existing tests that relied on the old behaviour were updated (`RefundServiceTest` bookings are now paid before they are refunded; `PartnerPricingFinanceTest` now expects partners to be refused commission rules).

## 2. Checked and sound (no change)

- Razorpay/Stripe confirmation: signature (HMAC), order id, amount and currency are all checked against the gateway's own API before a booking is confirmed. Webhooks are signature-checked, Stripe with a 5-minute timestamp window.
- Simulated payments and free wallet top-ups are off on a production server unless `PAYMENTS_ALLOW_SIMULATED=true` is set (demo only). `php artisan security:check` warns if they are on.
- Double payment/double ticketing: one request per booking at a time (`booking.lock`).
- Loyalty points: redeemed under a row lock, cannot be redeemed twice or beyond the cap.
- Passport scans: encrypted at rest and only opened with a short-lived token by the booking's owner or staff.
- Markup values cannot be negative; supplier routing is per account; the AI assistant is staff-only; sign-up always creates a traveller; tokens expire and are revoked on password change; guest checkout tokens only open their own booking.
- Partner own-gateway collection: only allowed while the partner's wallet can cover what it owes FyndMyTrip; the rest is settled from the wallet.
- Dependencies: `composer audit` reports no advisories (Laravel 12). The repository has no keys, passwords or `.env` files; `fyndmytrip-backend-deploy-full.tar.gz` at the root is an old source bundle with no secrets (can be deleted).

## 3. Decided by Saravanan on 2 Dec 2026, now built

| # | Decision | What it does now |
|---|---|---|
| D-1 | **FyndMyTrip's margin always stays; partner/agent markup goes on top.** | When a partner's or agent's own markup rule wins, FyndMyTrip's matching Master rule is added on top, so a 0% partner rule can no longer sell at supplier cost. Example: ₹5,000 fare, FyndMyTrip 4% = ₹200; agent sets 0% → ₹5,200; agent sets 2% → ₹5,300. The partner's own value is still capped at the rule above it, as before. |
| D-2 | **No bot bookings, sign-ups, leads or searches anywhere.** | One bot check (Cloudflare Turnstile recommended; reCAPTCHA and hCaptcha also work) on every public way in: all searches and seat maps, sign-in, sign-up, forgot and reset password, enquiries, newsletter, agent sign-up, guest bookings, quote replies, passport uploads, the travel assistant and review votes. A person solves it once (usually invisibly) and gets a 30-minute "human pass" with a request budget (120 by default); scripts without one get 422. Signed-in accounts are not asked again. The website, portal and phone app (a small in-app sheet using the same check page served by the API) all handle it automatically. A test fails if a new public form or search is added without the check. |
| D-3 | **Deposits, commissions and cashback are approved by FyndMyTrip finance staff only.** | As in G-3 and G-5 above. |

**To switch the bot check on** (live and demo): create a Turnstile widget in Cloudflare (free), add the website, portal, every white-label domain and the API host as allowed hostnames, then set `CAPTCHA_PROVIDER=turnstile`, `CAPTCHA_SITE_KEY` and `CAPTCHA_SECRET` in the API's `.env`. Nothing changes until then. Later, Play Integrity / App Attest can be added to the app for an even stronger check.

## 4. Before going live (unchanged from November, still open)

`APP_ENV=production`, `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`, no `PAYMENTS_ALLOW_SIMULATED` on live, real gateway keys with webhook secrets, two-factor required for admins and staff, Cloudflare in front, Turnstile keys for the sign-up/guest forms. See section 2 of [SECURITY_REVIEW.md](SECURITY_REVIEW.md).
