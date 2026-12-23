# Two-step money approval

Asked for by Saravanan on 23 Dec 2026: staff with limited access (an
accountant or a manager) check money requests, and a super admin gives the
final approval.

## What it covers

When **Money needs two approvals** is on (`security.two_step_money_approval`,
switched on the Money approvals page by a super admin), these actions by a
FyndMyTrip **staff** login are stored instead of done:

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

1. **Asked**: a staff login presses the button. One open request per action
   and subject (a second one gets 409).
2. **Checked**: a staff login with the right **Check money requests**
   (`money.check`) checks it. Not the person who asked.
3. **Approved**: a super admin approves it. Not the person who asked, and not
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

Super admins tick staff logins in **Money approvals → Who checks**
(`GET/PUT /money-approvals/checkers`). Only staff logins can be ticked; a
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
