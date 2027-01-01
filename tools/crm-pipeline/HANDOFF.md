# CRM lead to cash (crm-1, Jan 2027)

Code: branch `claude/project-thread-vwnra9` (draft PR #98), built on the TripJack gaps branch
(`claude/project-thread-jryv27`, d707115e). The package is made with
`bash tools/crm-pipeline/make_package.sh d707115e <out-dir>` and holds only what changed since then.
**Order on a server:** amendment desk (amendments-1) and TripJack gaps (gaps-1) first, then this.
`check` stops if gaps-1 is not on the server.

## What it adds

| Where | Who | What |
|---|---|---|
| CRM → Leads (`/admin/leads`) | staff, white-label admins | Stage, owner and follow-up on every lead; filters (stage tabs, source, mine / not assigned, follow-up due, dates); Add a lead (calls, walk-ins); CSV with stage, owner, follow-up; **View details** on every row |
| One lead (`/admin/leads/:id`) | same | Everything the lead gave (email, mobile with call and WhatsApp links, source, offers consent, account), trip details, stage (new, contacted, prospect, quoted, payment requested, won, lost with a reason), owner, follow-up date, calls and notes, **Make a prospect**, **Make a quote** (draft in Quotes), **Ask for payment**, the booking, the full history |
| CRM → Payment requests (`/payment-requests`) | same | Every payment link: waiting / paid / expired / cancelled, amounts paid and waiting, open one to copy the link, email or WhatsApp it again, send from your own WhatsApp, or cancel it; new link without a lead |
| Customer payment page (`/pay/<link>`) | customers, no sign-in | What they pay (embassy / visa fee with no GST, service charge, GST on the service charge, total), pay by UPI, card, net banking or wallet through the same gateways as website bookings (Razorpay, Cashfree and the others), receipt with the booking code |
| Admin settings → Messages | super admin | New message "Payment request" (email, WhatsApp, SMS) with `{{pay_url}}`, `{{amount}}`, `{{breakdown}}`, `{{expires}}` |
| Invoices and GST register | everyone | Embassy / visa fees on their own invoice line "(reimbursement, no GST)" with a pure-agent note; GST only on the service charge. The GST register has a "Reimbursements (pure agent, no GST)" column and its taxable value leaves them out. Also for visas booked on the website (embassy fee from the visa's price) |

## How the money moves

1. **Ask for payment** works out GST on the service charge only and holds a booking for the total
   (status held, with its booking code from the start; supplier `OFFLINE`; supplier cost = embassy fee
   + any cost inside the charge; our margin = service charge + its GST).
2. The link goes by email / WhatsApp / SMS through Admin settings → Messages. Without a WhatsApp
   provider (or before Meta approves the template), the button "Send on my WhatsApp" opens WhatsApp on
   the staff member's phone with the message filled in.
3. The customer pays on `/pay/<link>`. The payment is checked with the gateway (same code as website
   bookings) and the booking is confirmed. From there the normal process runs: invoice (visa and
   holiday at confirm; flights, hotels and others when ticketed), gateway settlement, booking accounts,
   money audit trail, commission, confirmation email, the bell for the staff member.
4. If the customer closes the page after paying, the gateway's webhook (or its return page) records the
   payment and `crm:payment-requests` (every 5 minutes) confirms the booking.
5. An unpaid link expires on its date (default 3 days, 1 to 30); its held booking is released quietly
   (no "booking cancelled" message to someone who never booked). Cancel does the same at once.

## Server

- Migration `2024_02_01_000220_create_crm_lead_to_cash`: tables `payment_requests`, `lead_activities`;
  new columns on `marketing_leads` (stage default `new`, owner, follow-up, etc.).
- Schedule: `crm:payment-requests` every 5 minutes (already in `routes/console.php`; the server's
  existing `schedule:run` cron runs it).
- Routes: `routes/crm_staff.php` (signed in) and `routes/crm_public.php` (the pay page; the two writes
  carry the bot check), both included from `routes/api.php`.

```
upload crm.tgz to ~/deploy-uploads/, then
mkdir -p ~/deploy-uploads/crm && tar xzf ~/deploy-uploads/crm.tgz -C ~/deploy-uploads/crm
bash ~/deploy-uploads/crm/deploy-crm.sh demo check
bash ~/deploy-uploads/crm/deploy-crm.sh demo backup   # site, edited API files, database
bash ~/deploy-uploads/crm/deploy-crm.sh demo apply
bash ~/deploy-uploads/crm/deploy-crm.sh demo verify
```
Live: the same with `live`, only with Saravanan's yes. Rollback lines are at the top of `deploy-crm.sh`.

## Code map (for developers)

| Part | Files |
|---|---|
| Rules | `backend/app/Domains/Crm/Services/LeadPipelineService.php` (who sees leads, stages, owner, notes, quote), `PaymentRequestService.php` (price, hold, send, checkout, complete, cancel, expire) |
| Models | `backend/app/Domains/Crm/Models/{LeadActivity,PaymentRequest}.php`, `Domains/Marketing/Models/Lead.php` (stages) |
| API | `backend/app/Http/Controllers/Api/Crm/{LeadPipelineController,PaymentRequestController,PublicPaymentRequestController}.php` |
| Invoice lines | `backend/app/Support/CustomerFare.php` (`passThrough()`), `Domains/Settings/Services/TaxService.php` (`pure_agent_amount` in invoice details) |
| Schedule | `backend/app/Console/Commands/RunPaymentRequests.php` |
| Screens | `tools/crm-pipeline/fmt-crm.src.js` (plain JS, no build step), `patch_crm.py` (routes and menu in the compiled portal) |
| Tests | `backend/tests/Feature/CrmLeadToCashTest.php`, `e2e/crm_e2e.js` (desktop and phone) |

## Open, for Saravanan

- WhatsApp template "Payment request": needs his OK on the wording and Meta approval before the
  WhatsApp provider can send it to customers who have not written first. Until then staff use
  "Send on my WhatsApp".
- Real payments: on live, Razorpay / Cashfree live keys (already how website bookings pay). On demo,
  payments are simulated until he adds test keys.
- The mobile app: the CRM is for staff in the web portal (desktop and phone browser). Customers open
  the payment link in their phone's browser; a paid booking shows in their app's trips when it is under
  their account (leads who have an account).

## Server notes (found on the Jan 1 2027 demo run)

- The server's `python3` is 3.6. Site patch scripts must not use newer syntax (no `:=`, no
  `str.removeprefix`, no `capture_output=`). `patch_crm.py` and `name_bundle.py` run fine on it.
- The servers carry WhatsApp code that is not on this branch (for example `Lead::SOURCE_WHATSAPP`).
  `split_lead_edit.py` turns the Lead.php change into small edits that fit both versions, and
  `make_package.sh` runs it. Package shipped: crm1b.tgz (sha d6fab804…).
- The home folder on the server is `/home/saisaran1987`; upload to `~/deploy-uploads` there.
