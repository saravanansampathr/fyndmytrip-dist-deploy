# Bringing the old portal's data over (Multiicon "Masters")

Goal: every agent and customer of the old portal logs in to fyndmytrip.com and
finds their bookings, payments, activity and **exact wallet balance**, and
carries on from there.

## How it works

```
old portal (read-only)  ->  raw exports  ->  staging CSVs  ->  legacy:import  ->  legacy:reconcile
                             (as given)     (format below)     (dry run, then     (read-only check,
                                                                --commit)          before go-live too)
```

1. **Export** from the old portal, read-only (its own Excel/CSV exports or
   report pages). Nothing is ever changed on the old system.
2. **Map** the raw exports to the staging CSVs below. A small adapter is
   written once we have seen the real export columns.
3. **Dry run** on demo: `php artisan legacy:import <dir> --report=<dir>/report`.
   It runs the whole import in one transaction and rolls it back: every
   problem is listed, nothing is written.
4. **Import** on demo: `php artisan legacy:import <dir> --commit --report=...`.
   A database backup is taken first; the import is one transaction, so it is
   all-or-nothing.
5. **Reconcile**: `php artisan legacy:reconcile <dir> --csv=reconciliation.csv`
   compares every wallet and each agent's booking count and value with the
   export.
6. **Production**, only after Saravanan's go-ahead: same commands against the
   live database.
7. **Final sync at cut-over**: export again when the old portal stops taking
   bookings and run the same import. Only new bookings, payments and wallet
   transactions are added, and changed bookings (e.g. cancelled since) are
   updated. Then reconcile again.

`php artisan legacy:rollback <batch>` (add `--force`) undoes one batch on demo.

## Money rules

- Wallet history goes into the ledger with its **old dates**; every running
  balance is recomputed.
- If the export gives a "balance after" for each transaction, every one must
  match the recomputed figure, or the import stops.
- The history must add up to the old portal's **closing balance to the
  paisa**, or the import stops. (`--allow-balance-adjustment` posts a dated,
  labelled correction entry instead; use only with Saravanan's OK.)
- If history does not start at zero, an "Opening balance on old portal" entry
  is added first. An account with a balance but no history gets one "Balance
  brought forward from old portal" entry.
- A wallet that already has entries made on the new portal is never touched
  (the old history cannot be slotted underneath). Import before go-live.
- Credit limits come over with the balance.

## What imported bookings do and do not do

Imported bookings carry `bookings.imported_from`. They show in My Trips,
agent booking lists, reports, analytics and wallet statements, marked
`from_old_portal`.

They never:
- get a **new GST invoice number** (they were invoiced on the old portal; the
  old invoice number is shown instead, and the invoice download says so);
- trigger **emails/SMS/WhatsApp** (import writes no notifications),
  trip reminders, review requests, payment-pending or ticketing alerts,
  "stuck booking" alerts, workflows or auto-ticketing;
- earn **loyalty points**;
- allow **online self-cancel/refund** by the traveller, or refund, date
  change, reissue or status change by a partner. Travellers raise a change
  request; FyndMyTrip staff handle it by hand.

Unpaid holds on the old portal (held/pending) come over as cancelled: there
is no supplier hold behind them to pay for.

## Personal and card data

- **Card data is never imported.** Columns named like a card number, CVV/CVC,
  card expiry, PIN, OTP or password are dropped on reading (the report lists
  them). Any card-like number (13-19 digits, starting 3-6, passing the Luhn
  check) inside other text is masked to `XXXX` + last 4. Only the last 4
  digits of a card are kept, from `card_last4`.
- Passport numbers are kept only for trips still to come (stored encrypted);
  past trips keep names, not passport numbers (`--keep-past-passports`
  overrides).
- Passwords: a bcrypt hash (`$2y$`, `$2a$`, `$2b$`) keeps the old password
  working. Anything else gets an unusable random password, and the person
  signs in with "Login with OTP" or sets a password with "Forgot password?"
  (see below). No email is sent by the import.

## How moved-over people sign in

Every sign-in screen (website, white-label sites, portal, phone app) offers
three ways in, so nobody is stuck after the move:

1. **Password**: works straight away when the old portal's password hash came
   over in bcrypt form.
2. **Login with OTP**: type the email or mobile number on the account, get a
   6-digit code, enter it. No password needed, so it works on day one for
   every moved-over agent, staff user and customer.
3. **Forgot password?**: a reset code by email, then a new password.

How the one-time code works (`POST /api/auth/otp/request`, then
`POST /api/auth/otp/verify`):

- Email typed: the code goes to that email. Mobile typed: by SMS once an SMS
  provider is connected, and always to the email on the account too. Mobile
  numbers match however they were saved (98765 43210, 09876543210,
  +919876543210 ...).
- The code works once, for 10 minutes; 5 wrong tries throw it away, and wrong
  codes count towards the same sign-in lock as wrong passwords.
- One code per minute and 5 per hour for each email or number, 5 requests a
  minute from one network, and the bot check on both steps.
- The answer is the same whether or not an account exists, and nothing is
  sent for unknown, suspended or guest accounts.
- Accounts with an authenticator app (2FA) still have to enter that code.
- Each brand only signs in its own accounts, same as passwords.
- Only a keyed hash of the code is stored (`login_otps`); every request,
  sign-in and failure is in the security log.
- Admin settings -> Messages has the "Sign-in code" email and SMS text. For
  SMS in India, register the text as a DLT template and add its ID for
  `login_otp` on the SMS gateway. `OTP_LOGIN_ENABLED=false` turns the
  feature off; the other limits are under `otp_login` in config/security.php.

## People and accounts

- Agents become agent accounts under FyndMyTrip (sub-agents under their parent
  agent), each with an admin login and a wallet. Inactive agents come over
  suspended. Invalid GSTIN/PAN values are left empty and listed as warnings.
- Customers go to the FyndMyTrip site (or a white-label site via
  `site_legacy_id`). A customer whose email already has an account here is
  **linked**, not duplicated.
- A guest booking whose contact email matches a customer goes into that
  customer's My Trips; otherwise it stays on a guest record.

## Staging files

All CSV with a header row; column names are case/space-insensitive; extra
columns are ignored. Dates are read day-first (Indian style) or ISO; times are
IST. Amounts may have commas or "₹"; at most 2 decimals.

| File | Required columns | Optional columns |
|---|---|---|
| `agents.csv` | legacy_id, company_name, email | type (agent, sub_agent, white_label, api_partner), parent_legacy_id, contact_name, phone, gstin, pan, address, status, credit_limit, password_hash, created_at, agent_code, legal_name |
| `agent_users.csv` | legacy_id, agent_legacy_id, email | name, phone, role, password_hash, status, created_at |
| `customers.csv` | legacy_id, email or phone | name, password_hash, status, created_at, site_legacy_id |
| `bookings.csv` | legacy_id, module, status, booked_at, total_amount | booking_code, agent_legacy_id, booked_by_legacy_id, customer_legacy_id, travel_date_start, travel_date_end, origin, destination, carrier, flight_number, supplier, supplier_ref, ticket_numbers, is_international, currency, supplier_amount, markup_amount, commission_amount, discount_amount, extras_amount, contact_name, contact_email, contact_phone, invoice_number, cancelled_at, refund_amount, notes |
| `passengers.csv` | booking_legacy_id, name or first_name/last_name | title, type (adult/child/infant), dob, gender, passport_number, passport_expiry, passport_country, seat |
| `segments.csv` | booking_legacy_id | sequence, origin, destination, departure_at, arrival_at, carrier, flight_number, fare_basis |
| `status_history.csv` | booking_legacy_id, status, changed_at | remark |
| `payments.csv` | legacy_id, amount, status, paid_at, and booking_legacy_id or owner_type + owner_legacy_id | gateway, gateway_txn_id, currency, method, card_last4, notes |
| `wallet_transactions.csv` | legacy_id, owner_type (agent/customer), owner_legacy_id, entry_type (credit/debit, Cr/Dr), amount, created_at | balance_after, type (topup, booking, refund, cashback, commission, offline_payment, adjustment), booking_legacy_id, remarks, reference |
| `wallet_balances.csv` | owner_type, owner_legacy_id, balance | credit_limit, currency |
| `activity.csv` | legacy_id, owner_type, owner_legacy_id | action, description, ip, created_at |

Services we import: flight, hotel, bus, cab, holiday, insurance, visa, cruise,
activity. Anything else (e.g. recharge, train) is reported and stops the run
until we decide how to handle it.

Booking statuses understood: confirmed/booked/success, ticketed/issued/
completed, cancelled, refunded, failed/rejected, held/pending/blocked (come
over as cancelled). Old booking codes are kept when they do not clash;
otherwise `OLD-<legacy id>`.

## Bonton Holidays (old white-label)

FyndMyTrip's old white-label ran on Bonton Holidays (partner.bontonholidays.com).
Its data was read read-only from the partner portal's own list and ledger
screens on 2026-12-03: partners, B2C customers, flight, bus, hotel and
insurance bookings, receipts and every partner's wallet ledger from the first
entry. The raw copy is kept in the project's private backup folder, never in
this repository.

`tools/legacy/bonton_to_staging.py <raw_dir> <staging_dir> [--balance=shown|ledger]`
turns that copy into the staging CSVs above:

- FyndMyTrip's own Bonton account (agent 21053) is the white-label owner. Its
  bookings become FyndMyTrip customer bookings (matched to a customer by phone,
  otherwise guest bookings). Its Bonton wallet is our supplier account and is
  not imported.
- Every other Bonton agent becomes an agent with code `BT<bonton id>`, keeps
  its full ledger as wallet history, and signs in with forgot password or OTP.
  Bonton's "Inactive" only means no recent activity, so those agents come over
  active; blocked ones come over suspended.
- Booking amount is Bonton's purchase price; when that is 0 it falls back to
  the ledger debit, then the confirmed receipts. Partially cancelled bookings
  stay confirmed, with the Bonton status kept in the notes.
- `--balance=shown` (default) checks each wallet against the balance Bonton
  displays; `--balance=ledger` uses the ledger's own closing. Bonton's display
  differs from its ledger by a few paise for three partners, so the shown
  balance needs `--allow-balance-adjustment`, which posts a labelled correction.
- Visa bookings are not in Bonton's booking lists; they remain visible in the
  partners' wallet history.
