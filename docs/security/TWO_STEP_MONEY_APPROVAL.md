# Money approval (limits and two-step approval)

Asked for by Saravanan on 23 Dec 2026: staff with limited access (an
accountant or a manager) check money requests, and a super admin gives the
final approval. Later the same day: wallet top-up approval, credit and
adjustments are the super admin's powers, which the super admin can give to
accountants and managers **with a limit**; anything above a person's limit
needs a super admin's approval.

## Limits

Each FyndMyTrip staff login can have its own limit, set by a super admin on
**Money approvals → Accountants and managers** (`PUT /money-approvals/checkers/{user}`,
stored in `users.money_limits`, every change logged as `money_limit_changed`):

- **Limit ₹**: for deposits, credit limits (the new credit limit), refunds,
  failed-booking refunds and settlement payouts.
- **Points**: for adding or removing loyalty points.

**Default: no limit.** A staff login without a limit can't complete any of
these alone: everything it does waits on Money approvals for an accountant or
a super admin. A refund that could never be paid (more than was paid, or
nothing paid) is refused straight away instead of waiting.

## What it covers

Money approval (`security.two_step_money_approval`) is **on from the start**
(Saravanan, 23 Dec: "Lets not take risk. Approval starts switched on";
migration `2024_02_01_000177` switches it on on existing servers). A super
admin can switch it off on the Money approvals page. While it is on, these
actions by a FyndMyTrip **staff** login are stored instead of done, unless
they are within that person's own limit:

| Action | Screen | Code |
|---|---|---|
| Approve a bank / cheque deposit into a wallet | Offline payments | `OfflinePaymentController::approve` |
| Change a credit limit | Credit | `CreditController::update` → `applyChange` |
| Add or remove loyalty points | Loyalty | `LoyaltyController::adminAdjust` |
| Refund a booking | Reports → booking | `ReportsController::initiateRefund` |
| Refund a paid booking that failed | Failed bookings | `FailedBookingController::refund` → `performRefund` |
| Mark a partner settlement as paid | Partner gateways | `PartnerGatewayController::adminMarkSettled` → `markSettled` |

The API answers **202** with `approval_required: true`; the portal shows
"Sent for approval" and nothing changes yet.

A super admin's own actions happen straight away (they are the final
approver). Partner and agent logins are not affected: they cannot approve
deposits, and their own-gateway refunds stay with them as before.

## The steps

0. **Within the person's own limit**: it happens straight away and is logged
   (`money_within_limit`).
1. **Asked**: above the limit, the exact action is stored. One open request
   per action and subject (a second one gets 409). If the person who asked
   holds **Check money requests**, step 2 is skipped.
2. **Checked**: a staff login with the right **Check money requests**
   (`money.check`) checks it. Not the person who asked. Within the checker's
   own limit, the action is done right then and the request reads approved.
3. **Approved**: a super admin approves it. A super admin may also approve
   before anyone checked it, so with one super admin and no accountant yet,
   nothing gets stuck. Not the person who asked, and not
   the person who checked. Only now the money moves, inside one database
   transaction. If it can no longer be done (the deposit was handled
   meanwhile, the booking is no longer refundable), everything is rolled back
   and the request is recorded as failed.

Anyone who may check, a super admin, or the person who asked can turn a
request down with a reason. Every step is written to the request and to the
security trail (`money_requested`, `money_checked`, `money_approved`,
`money_rejected`, `money_failed`).

With only one super admin: the accountant checks and the super admin
approves. A super admin who checks a request cannot also approve it.

## Who checks

Super admins tick staff logins in **Money approvals → Accountants and managers**
(`GET/PUT /money-approvals/checkers`), on the same row as their limits. Only staff logins can be ticked; a
partner login never counts as a checker even if given the right.

## Code

- `app/Domains/Approvals/Services/MoneyApprovalService.php`: the rules
  (`intercept`, `check`, `approve`, `reject`, `execute`).
- `app/Domains/Approvals/Models/MoneyApproval.php`, table `money_approvals`
  (migration `2024_02_01_000175`). Stored details (for example bank account
  details for a bank refund) are encrypted and never listed.
- `app/Http/Controllers/Api/MoneyApprovalController.php`, routes `/money-approvals*`.
- Portal page: `tools/money-approvals/` (built by `tools/build_portal.sh`).
- Tests: `backend/tests/Feature/TwoStepMoneyApprovalTest.php`, browser run
  `e2e/money_approvals_e2e.js`.

The older switches `money_actions_super_admin_only` and
`back_office_super_admin_only` still exist and stay off; if either is on,
staff are blocked before a request can be made.

## Every brand, domain and device

All FyndMyTrip money for every white-label, agent and domain (deposits into
any wallet, credit limits, wallet refunds, loyalty points, settlements) is
moved only by FyndMyTrip's own staff, so these rules cover every tenant.
A partner refunding money it took through its own gateway, or a bank transfer
it paid itself, is the partner's own money and stays with that partner's admin.

The approval steps are back-office work on the web portal (desktop and phone
browsers; the page stacks on a phone). The Android and iOS apps only send
deposit requests; they show "Being checked" until a deposit is approved, so
they need no change.
