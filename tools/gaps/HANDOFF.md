# TripJack gaps release (Dec 31 2026)

Code: branch `claude/project-thread-jryv27` (draft PR #97). Built on the live line of Dec 31
(email-templates-2, single-name passports, credit interest). The package is made with
`bash tools/gaps/make_package.sh <live-commit> <out-dir>` and holds only what changed since then.

One package, five parts. They share the portal patch (`fmt-gaps.js`) and the routes file, so they go
together. Amendments (change requests, the invoice for paid change charges, supplier emails) are
a separate release and are not in here.

## What it adds

### 1. Partner finance and tax
| Where | Who | What |
|---|---|---|
| Menu → GST on commission (`/gst-claims`) | partners, finance | Monthly statement of commission and the GST on it; the partner uploads its GST invoice; finance pays the GST to the wallet through money approvals (kind `gst_claim`). **Off** until a super admin switches it on after the CA confirms |
| Menu → Credit bills (`/credit-bills`) | partners, finance | Bill-wise credit, ageing 0-15 / 16-30 / 31-45 / 46-60 / 60+, due dates, overdue, interest so far, CSV |
| Menu → TDS centre (`/tds-centre`) | partners, finance | Commission, TDS and paid per quarter; certificate (Form 16A or 131) uploaded by finance, downloaded by the partner |
| Menu → Account managers (`/account-managers`) | staff | Staff member who looks after each partner, shown on the partner dashboard |
| Dashboard | partners | Low balance banner and their own alert level (one email a day while under it); on-hold bookings to pay |
| Offline payments | partners | Fuller deposit form: cheque, card, credit memo, bank, branch, our account, cheque number/date, card last 4, booking |

### 2. Header bell, for every login
Bell in the portal header for staff, admins, partners and travellers: bookings, change requests,
payments and refunds, wallet and credit, deposits, money approvals, support tickets, KYC, GST and TDS,
staff alerts. Unread count, mark read, mark all read, links to the page. Kept 90 days.

### 3. Bookings and reports
| Where | What |
|---|---|
| Menu → Manage bookings (`/booking-finder`) | Tabs (all, on hold, upcoming, unconfirmed, completed, cancelled, refunds, failed), filters (service, travel/booked dates, traveller, PNR or ticket number, airline, booked by), saved filters per login, travel-date calendar, ticket number / PAN / EMD per traveller, supplier PCC (staff) |
| Menu → Download centre (`/download-centre`) | Ask for a report as CSV, see the history, download again for 30 days |

### 4. Partner staff controls
| Where | What |
|---|---|
| Menu → Staff roles and limits (`/partner-staff`) | Ready-made roles (Accounts, Counter staff quotes only / own bookings / all bookings), own-bookings scope, daily booking limit per login with today's use |
| Tenants → add a login | A partner admin confirms with a 6-digit code emailed to them (setting `security.partner_user_add_code`, on) |
| Profile, Website & branding, Legal details | GSTIN must be a real one and carry the account's PAN; GSTIN, PAN and legal name lock for the partner once verified (staff can still change them) |
| Margin rules | Per-traveller margin can differ for a child and an infant |

### 5. Features no other portal has
| Where | Who | What |
|---|---|---|
| Menu → My earnings (`/my-earnings`) | partners | Net-net margin per booking: customer paid, cost, own markup, commission after TDS, TDS to claim back, net and margin %; by month; CSV |
| Menu → GST input credit match (`/gst-match`) | partners | Our invoices and credit notes to them for a month with the tax split; upload GSTR-2B (portal JSON or CSV) to see matched / tax differs / not in 2B yet |
| Menu → Suggested credit limits (`/credit-suggestions`) | finance | Suggested limit per partner from 90 days of spend and on-time payment; only a suggestion, limits still change on Credit management through money approvals |

### Staff mailbox (`/mailbox`)
Each login reads and sends its own webmail (cPanel or any IMAP/SMTP server) inside the portal.
- The super admin sets the company mail server once (Mailbox → Mailbox settings → Company mail server); staff then type only their address and password. "Only these servers" limits which servers may be used.
- The password is checked with the mail server before saving, stored encrypted with the app key, and never shown again.
- Only the login itself can open its mail. A super admin (for FyndMyTrip staff) or a partner admin (for its own logins) can connect a mailbox but cannot read it.
- Mail ports only (IMAP 993/143, SMTP 465/587/25/2525), encrypted connections only, public addresses only. Email HTML shows in a sandboxed frame with no scripts; outside pictures stay hidden until "Show pictures".
- Sent mail is copied to the Sent folder. Attachments up to 20 MB.

### Fix that ships with it (affects live today)
`WalletService`: a credit to a wallet below zero that stays below zero (a partner on credit paying back
part of it, a refund or commission to such a wallet) was refused as "insufficient balance". Now only
debits are held to the credit floor.

## Off by default / waits for someone
- GST on commission: super admin switches it on after the CA confirms (Admin finance settings).
- Monthly credit statement emails: `finance.credit_statement_emails`, off.
- Our bank account names on the deposit form: `PUT /api/admin/finance-settings {our_bank_accounts: [...]}`.
- Mailbox: needs the company mail server name (Mailbox settings) before staff connect.

## Schedule (cron already runs `schedule:run`)
`wallet:low-balance-alerts` hourly at :41 · `commission-gst:statements` 2nd 06:00 · `credit:statements` 1st 08:00 (only when on) · `notifications:prune` 03:40 · `downloads:prune` 03:50.

## Deploy (demo first; live only on Saravanan's yes)
1. Upload `gaps.tgz` to `~/deploy-uploads/`, then `cd ~/deploy-uploads && mkdir -p gaps && tar xzf gaps.tgz -C gaps`.
2. `bash ~/deploy-uploads/gaps/deploy-gaps.sh demo check` → CHECK-OK (stops if any anchor or file differs)
3. `... demo backup` → BACKUP-OK (site, edited API files and database dump in `~/deploy-backups/gaps-demo`)
4. `... demo apply` → APPLY-OK (new files, anchored edits, five migrations, caches, site patch, bundle renamed)
5. `... demo verify` → VERIFY-OK (tables, schedules, 401 without login on the new API paths, 200 on every new page)

Live: the same four steps with `live`. Rollback is in the header of `deploy-gaps.sh`.

## Notes for whoever runs it
- If the amendments release went first, its edits to the same files stay: these edits are anchored and `check` stops if an anchor is gone. Regenerate the package from the new live commit in that case.
- Nothing sends money by itself. GST is paid only when finance approves an invoice; suggested limits change nothing.
- The new admin paths are in `seo/pages.json` routes and private (the patch adds them), or the server answers 404.
- These are web portal screens; they work on desktop and in a phone browser, for every partner site (white-label included). The Android and iOS app screens are not part of this release.
