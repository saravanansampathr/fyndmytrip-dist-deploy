# Booking activity and accounts

Every booking and ticket keeps its full history and its money, for every service and every account (white-label partners included).

## What staff see

**Booking activity** (`/booking-activity?id=<booking id>`, or search by booking ID / supplier PNR)

- **Milestones:** started, supplier (and how long it took to answer the hold and the ticketing call), held, payment (gateway, status, test mode or live), ticket / PNR, cancelled, refund.
- **Timeline**, oldest first, with who did each step: status changes, every supplier call and its response time, payments (gateway, method, status, how long the customer took to pay), invoices and credit notes, change requests and support tickets (who raised, who handles, status, replies), money approvals (who asked, checked, approved), refunds (who started, who finished, where the money went, gateway reference), supplier money, and every email / SMS / WhatsApp sent (recipient masked).
- **Money on this booking:** paid by gateway and from the wallet, refunded to the wallet / card or UPI / bank, refunds in progress, supplier cost, supplier refund due and received, what the supplier kept, gateway charges, agent commission, margin (and margin today, before the supplier's refund arrives), and plain-language checks (underpaid, paid but not confirmed, refund pending, supplier refund late, more refunded than paid).
- **Refund the customer:** to the wallet (instant), back to the card / UPI they paid with, or to a bank account. With "Money needs two approvals" on, staff refunds wait in Money approvals as before. Card / bank refunds that the gateway did not finish by itself are marked done (with the reference) or "did not go through".
- **Supplier money:** record what the supplier refunded (amount, date, credit note / UTR); a refund lower than expected records the difference as the supplier's charge. Lines can be disputed, written off or added by hand.

Partners and agents can open the activity of their own bookings; they never see supplier costs, supplier calls or margin.

**Booking accounts** (`/booking-accounts`, FyndMyTrip super admins and staff)

- Every booking's money with filters (dates, service, status, supplier, search, "money does not add up", customer refunds in progress, supplier refunds due / late, supplier still to pay), totals and **Download CSV**.
- **Supplier dues:** refunds still owed by each supplier, late ones flagged, last reminder date.
- **Settings** (super admin): each supplier's refunds email, each gateway's charge in % (empty = shown as "not set", never guessed), GST on the charge, days until a supplier refund is late, and three switches (email the supplier on cancellation, remind it when late, email the alert list at every money step).

## Customers

When cancelling from My bookings (website and app), a booking paid by card / UPI on the gateway can be refunded to the wallet (instant) or back to the card / UPI. A booking paid from the wallet is refunded to the wallet.

## Emails (Admin settings → Messages, all editable)

| When | Customer | Supplier | Staff alert list |
|---|---|---|---|
| Refund started (card / bank) | Refund started | | Money step |
| Refund done | Refund processed (existing) | | Money step |
| Confirmed booking cancelled | Booking cancelled (existing) | Cancellation and refund request | |
| Supplier refund late (daily 10:00) | | Reminder, every 3 days | Money step |
| Supplier refund recorded | | | Money step |

## How it works (for developers)

- `app/Domains/BookingAccounts`: `SupplierCallRecorder` (wraps every `SupplierOrchestrator` hold / confirm / cancel / retrieve), `SupplierSettlementService` (cost on ticketing, expected refund on cancel / refund, settle), `BookingAccountsService` (statements from payments, wallet ledger, refunds, commission and supplier lines), `BookingActivityService` (timeline and milestones), `BookingMoneyNotifier` (emails).
- Tables: `supplier_call_logs`, `supplier_settlements` (migration `2024_02_01_000190`). Nothing in them moves money.
- Hooks: `BookingLifecycle::supplierMoney()` on every status change, `RefundService` (refund started / completed emails), `MyBookingCancellationController` (`refund_to`: `wallet` | `source`, and `refund_options` in the quote).
- API: `BookingAccountsController` (routes under `/api/admin/bookings/{id}/activity`, `/api/admin/booking-accounts*`, `/api/admin/supplier-lines/{id}/settle`).
- Portal pages: `tools/booking-accounts/` (built into `frontend/fmt-booking-accounts.js` by `tools/build_portal.sh`). Customer refund choice: `tools/frontend-margin-patch/holiday_pay.src.js` and `mobile/app/trip.tsx`.
- Commands: `accounts:supplier-refund-reminders` (scheduled daily 10:00), `accounts:backfill-supplier-costs` (one-off after the first deploy; sends nothing).
- Tests: `tests/Feature/BookingAccountsTest.php`, browser run `e2e/booking_accounts_e2e.js`.

Deploy package for a server that already runs other layers: `deploy/booking-accounts-1/` (see its script header).
