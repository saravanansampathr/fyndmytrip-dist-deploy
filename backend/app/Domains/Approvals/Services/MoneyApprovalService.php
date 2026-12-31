<?php

namespace App\Domains\Approvals\Services;

use App\Domains\Approvals\Exceptions\MoneyActionFailed;
use App\Domains\Approvals\Models\MoneyApproval;
use App\Domains\Booking\Models\Booking;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Audit\Models\AuditLog;
use App\Models\User;
use App\Support\Security\SecurityEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Money approvals: staff ask, accountants / managers act within their own
 * limit, a super admin approves anything above it.
 *
 * When "Money needs approval" is on (security.two_step_money_approval), a
 * money action by a FyndMyTrip staff login (not a super admin) goes through
 * intercept():
 *   - within that login's own limit (users.money_limits, set by a super
 *     admin): it happens straight away and is logged (money_within_limit);
 *   - otherwise the exact action is stored and the API answers 202. Then
 *     1. check():   a login with "Check money requests" (money.check) who did
 *                   not ask for it. Within the checker's own limit the action
 *                   happens there and then; above it, it goes on to step 2.
 *                   A request made by a checker skips this step.
 *     2. approve(): a super admin who neither asked for it nor checked it
 *                   (a super admin may also approve before any check).
 * Only at that last step does the money move (execute()), in one
 * transaction. Anyone who may check, a super admin, or the person who asked
 * can turn a request down. A super admin's own money actions are not queued.
 * Every step is in the row and in the security trail.
 */
class MoneyApprovalService
{
    public const KINDS = [
        'wallet_deposit' => 'Approve a bank / cheque deposit into a wallet',
        'credit_limit' => 'Change a credit limit',
        'loyalty_points' => 'Add or remove loyalty points',
        'refund' => 'Refund a booking',
        'passenger_refund' => 'Refund travellers cancelled on their own',
        'failed_booking_refund' => 'Refund a paid booking that failed',
        'settlement_paid' => 'Mark a partner settlement as paid',
        'credit_interest' => 'Charge or waive interest on overdue credit',
        'gst_claim' => 'Pay GST on commission against a partner\'s GST invoice',
    ];

    public function __construct(protected SettingsService $settings) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->value('security', 'two_step_money_approval', false);
    }

    /**
     * Only FyndMyTrip's own staff logins are queued. A super admin is the
     * final approver, and a partner's own refunds and deposits stay with
     * that partner's admin, as before.
     */
    public function needsApproval(User $actor): bool
    {
        return $this->enabled() && $actor->isPlatformStaff() && ! $actor->isSuperAdmin();
    }

    /**
     * Null when the action may go ahead now; otherwise the 202 answer for a
     * request that has been stored for checking and final approval.
     */
    public function intercept(User $actor, string $kind, string $subjectType, int $subjectId, ?int $tenantId, string $amount, string $summary, array $payload, ?string $note = null): ?JsonResponse
    {
        if (! $this->needsApproval($actor)) {
            return null;
        }
        abort_unless(isset(self::KINDS[$kind]), 500, 'Unknown money action.');

        if ($this->withinLimit($actor, $kind, $amount)) {
            SecurityEvents::record('money_within_limit', ['label' => mb_substr($summary, 0, 200), 'kind' => $kind, 'amount' => $amount,
                'limit' => $this->limitFor($actor, $kind), 'by' => $actor->email], $actor->id, $tenantId);

            return null;
        }

        $open = MoneyApproval::query()->where('kind', $kind)->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)->whereIn('status', MoneyApproval::OPEN)->first();
        abort_if($open, 409, 'This is already waiting for approval (request #'.($open?->id).').');

        // An accountant / manager above their own limit goes straight to a super admin.
        $byChecker = $this->canCheck($actor);
        $a = MoneyApproval::query()->create([
            'kind' => $kind, 'subject_type' => $subjectType, 'subject_id' => $subjectId, 'tenant_id' => $tenantId,
            'amount' => $amount, 'summary' => mb_substr($summary, 0, 255), 'payload' => $payload,
            'status' => $byChecker ? MoneyApproval::STATUS_PENDING_FINAL : MoneyApproval::STATUS_PENDING_CHECK,
            'requested_by_user_id' => $actor->id,
            'request_note' => $note !== null ? mb_substr($note, 0, 500) : null,
        ]);
        $this->record('money_requested', $a, $actor);

        return response()->json([
            'message' => $byChecker
                ? 'This is above your limit, so it was sent to a super admin for approval. Nothing has changed yet.'
                : 'Sent for approval: an accountant or manager checks it, and a super admin approves it if it is above their limit. Nothing has changed yet.',
            'approval_required' => true,
            'data' => $this->view($a),
        ], 202);
    }

    /**
     * The checker's step. Within the checker's own limit the action is done
     * now; above it the request waits for a super admin.
     */
    public function check(MoneyApproval $approval, User $by, ?string $note = null): MoneyApproval
    {
        abort_unless($this->canCheck($by), 403, 'You do not have the "Check money requests" right.');

        return $this->finish($approval, $by, $note, function (MoneyApproval $a) use ($by, $note) {
            abort_unless($a->status === MoneyApproval::STATUS_PENDING_CHECK, 409, 'This request is not waiting for a check.');
            abort_if($a->requested_by_user_id === $by->id, 403, 'You asked for this, so someone else must check it.');
            $within = $this->withinLimit($by, $a->kind, (string) $a->amount);
            $a->update(['status' => MoneyApproval::STATUS_PENDING_FINAL, 'checked_by_user_id' => $by->id, 'checked_at' => now(),
                'check_note' => $note !== null ? mb_substr($note, 0, 500) : null]);
            $this->record('money_checked', $a, $by);
            if ($within) { // done on the checker's own limit: counts toward their daily total
                SecurityEvents::record('money_within_limit', ['label' => mb_substr((string) $a->summary, 0, 200), 'kind' => $a->kind, 'amount' => (string) $a->amount,
                    'limit' => $this->limitFor($by, $a->kind), 'by' => $by->email, 'request_id' => $a->id], $by->id, $a->tenant_id);
            }

            return $within;
        });
    }

    public function approve(MoneyApproval $approval, User $by, ?string $note = null): MoneyApproval
    {
        abort_unless($by->isSuperAdmin(), 403, 'Only a super admin gives the final approval.');

        return $this->finish($approval, $by, $note, function (MoneyApproval $a) use ($by) {
            // A super admin may approve without waiting for a check (with one
            // super admin and no accountant yet, nothing would move otherwise),
            // but never a request they asked for or checked themselves.
            abort_unless($a->isOpen(), 409, 'This request is already done.');
            abort_if($a->requested_by_user_id === $by->id, 403, 'You asked for this, so another super admin must approve it.');
            abort_if($a->checked_by_user_id === $by->id, 403, 'You checked this, so another super admin must approve it.');

            return true;
        });
    }

    /**
     * Locks the request, runs $prepare (the step's own rules; true means
     * "do the money action now"), then does the action in the same
     * transaction. If the action fails everything is rolled back and only
     * the failure is written down.
     */
    protected function finish(MoneyApproval $approval, User $by, ?string $note, callable $prepare): MoneyApproval
    {
        try {
            return DB::transaction(function () use ($approval, $by, $note, $prepare) {
                $a = MoneyApproval::query()->whereKey($approval->id)->lockForUpdate()->firstOrFail();
                if (! $prepare($a)) {
                    return $a;
                }

                try {
                    $result = $this->execute($a, $by);
                } catch (Throwable $e) {
                    throw new MoneyActionFailed($e->getMessage(), 0, $e);
                }

                $a->update(['status' => MoneyApproval::STATUS_APPROVED, 'approved_by_user_id' => $by->id, 'approved_at' => now(),
                    'approval_note' => $note !== null ? mb_substr($note, 0, 500) : null, 'executed_at' => now(), 'result' => mb_substr($result, 0, 500)]);
                $this->record('money_approved', $a, $by);

                return $a;
            });
        } catch (MoneyActionFailed $e) {
            MoneyApproval::query()->whereKey($approval->id)->update(['status' => MoneyApproval::STATUS_FAILED, 'approved_by_user_id' => $by->id,
                'approved_at' => now(), 'result' => mb_substr('Failed: '.$e->getMessage(), 0, 500)]);
            $this->record('money_failed', $approval->fresh(), $by);

            throw new HttpException(422, 'The money action could not be done: '.$e->getMessage(), $e);
        }
    }

    public function reject(MoneyApproval $approval, User $by, string $reason): MoneyApproval
    {
        return DB::transaction(function () use ($approval, $by, $reason) {
            $a = MoneyApproval::query()->whereKey($approval->id)->lockForUpdate()->firstOrFail();
            abort_unless($a->isOpen(), 409, 'This request is already done.');
            abort_unless($this->canCheck($by) || $a->requested_by_user_id === $by->id, 403,
                'Only a checker, a super admin or the person who asked can turn this down.');
            $a->update(['status' => MoneyApproval::STATUS_REJECTED, 'rejected_by_user_id' => $by->id, 'rejected_at' => now(),
                'rejection_reason' => mb_substr($reason, 0, 500)]);
            $this->record('money_rejected', $a, $by);

            return $a;
        });
    }

    /**
     * Checkers are FyndMyTrip logins with the "Check money requests" right
     * (super admins hold every right). A partner login is never a checker,
     * even if it were given the right by mistake.
     */
    public function canCheck(User $user): bool
    {
        return $user->isPlatformStaff() && $user->hasPermission('money.check');
    }

    /**
     * A staff login's own limit for this kind of action: rupees for money,
     * points for loyalty points. Null = no limit set (everything goes to a
     * super admin). Super admins have no limit; they approve.
     */
    public function limitFor(User $user, string $kind): ?float
    {
        $key = $kind === 'loyalty_points' ? 'points' : 'amount';
        $v = ((array) ($user->money_limits ?? []))[$key] ?? null;

        return $v === null ? null : (float) $v;
    }

    /**
     * The most a staff login may do on their own in any 24 hours, added up
     * (rupees, or points for loyalty points). Null = no daily total, only the
     * per-action limit. Without it five ₹49,999 approvals in a day all pass a
     * ₹50,000 limit (audit SEC-7, 30 Dec 2026).
     */
    public function dailyLimitFor(User $user, string $kind): ?float
    {
        $key = $kind === 'loyalty_points' ? 'daily_points' : 'daily_amount';
        $v = ((array) ($user->money_limits ?? []))[$key] ?? null;

        return $v === null ? null : (float) $v;
    }

    /** What this login did on their own in the last 24 hours, in the unit of $kind. */
    public function usedToday(User $user, string $kind): float
    {
        $points = $kind === 'loyalty_points';

        return (float) AuditLog::query()->where('user_id', $user->id)->where('action', 'money_within_limit')
            ->where('created_at', '>=', now()->subDay())->get(['changes'])
            ->filter(fn ($row) => (($row->changes['kind'] ?? '') === 'loyalty_points') === $points)
            ->sum(fn ($row) => abs((float) ($row->changes['amount'] ?? 0)));
    }

    public function withinLimit(User $user, string $kind, string $amount): bool
    {
        if ($user->isSuperAdmin() || ! $user->isPlatformStaff()) {
            return false;
        }
        $limit = $this->limitFor($user, $kind);
        if ($limit === null || abs((float) $amount) > $limit) {
            return false;
        }
        $daily = $this->dailyLimitFor($user, $kind);

        return $daily === null || $this->usedToday($user, $kind) + abs((float) $amount) <= $daily;
    }

    /** What the list and the 202 answer show (never the stored bank details). */
    public function view(MoneyApproval $a): array
    {
        $name = fn (?User $u) => $u ? ['id' => $u->id, 'name' => $u->name, 'email' => $u->email] : null;

        return [
            'id' => $a->id, 'kind' => $a->kind, 'kind_label' => self::KINDS[$a->kind] ?? $a->kind,
            'subject_type' => $a->subject_type, 'subject_id' => $a->subject_id, 'tenant_id' => $a->tenant_id,
            'amount' => (string) $a->amount, 'currency' => $a->currency, 'summary' => $a->summary, 'status' => $a->status,
            'requested_by' => $name($a->requestedBy), 'request_note' => $a->request_note, 'requested_at' => $a->created_at?->toIso8601String(),
            'checked_by' => $name($a->checkedBy), 'checked_at' => $a->checked_at?->toIso8601String(), 'check_note' => $a->check_note,
            'approved_by' => $name($a->approvedBy), 'approved_at' => $a->approved_at?->toIso8601String(), 'approval_note' => $a->approval_note,
            'rejected_by' => $name($a->rejectedBy), 'rejected_at' => $a->rejected_at?->toIso8601String(), 'rejection_reason' => $a->rejection_reason,
            'result' => $a->result,
        ];
    }

    /** Does the stored action, as the approving super admin. Returns a line for the record. */
    protected function execute(MoneyApproval $a, User $by): string
    {
        $p = (array) $a->payload;

        switch ($a->kind) {
            case 'wallet_deposit':
                $req = \App\Domains\Payments\Models\OfflinePaymentRequest::withoutTenantScope()->findOrFail($a->subject_id);
                app(\App\Domains\Payments\Services\OfflinePaymentService::class)->approve($req, $by);

                return 'Deposit approved and wallet credited.';

            case 'credit_limit':
                $target = User::query()->findOrFail($a->subject_id);
                app(\App\Http\Controllers\Api\CreditController::class)->applyChange($target, $p, $by);

                return 'Credit limit set to '.$p['credit_limit'].'.';

            case 'loyalty_points':
                $target = User::query()->findOrFail($a->subject_id);
                app(\App\Domains\Loyalty\Services\LoyaltyService::class)->adjust($target, (int) $p['points'], (string) $p['note'], $by->id);

                return 'Points changed by '.(int) $p['points'].'.';

            case 'refund':
                $booking = Booking::withoutTenantScope()->findOrFail($a->subject_id);
                $refund = app(\App\Domains\Booking\Services\RefundService::class)->initiate($booking, $by, (string) $p['method'], (string) $p['amount'], (array) ($p['details'] ?? []));

                return 'Refund #'.$refund->id.' ('.$refund->method.') started.';

            case 'passenger_refund':
                $c = \App\Domains\Booking\Models\PassengerCancellation::query()->findOrFail($a->subject_id);
                $c = app(\App\Domains\Booking\Services\PassengerCancellationService::class)->confirm($c, $by, (string) $p['amount'], $p['note'] ?? null);

                return 'Travellers cancelled; refund #'.($c->refund_transaction_id ?? '-').' made.';

            case 'failed_booking_refund':
                $booking = Booking::withoutTenantScope()->findOrFail($a->subject_id);
                $refund = app(\App\Http\Controllers\Api\FailedBookingController::class)->performRefund($booking, $p, $by);

                return 'Refund #'.$refund->id.' ('.$refund->method.') started.';

            case 'credit_interest':
                $target = User::query()->findOrFail($a->subject_id);

                return app(\App\Http\Controllers\Api\CreditController::class)->settleInterest($target, (string) $p['action'], $by, $p['reason'] ?? null);

            case 'gst_claim':
                $claim = \App\Domains\PartnerFinance\Models\CommissionGstClaim::query()->findOrFail($a->subject_id);
                $claim = app(\App\Domains\PartnerFinance\Services\CommissionGstClaimService::class)->approve($claim, $by);

                return 'GST of '.$claim->gst_amount.' paid into the partner wallet.';

            case 'settlement_paid':
                $s = \App\Domains\Payments\Models\GatewaySettlement::query()->findOrFail($a->subject_id);
                app(\App\Http\Controllers\Api\PartnerGatewayController::class)->markSettled($s, $by, $p['note'] ?? null);

                return 'Settlement marked as paid.';
        }

        throw new \RuntimeException('Unknown money action.');
    }

    protected function record(string $event, MoneyApproval $a, User $by): void
    {
        // The bell (gaps-2): checkers and super admins when something waits for them, the requester when it is done.
        $bell = app(\App\Domains\Notifications\Services\InAppNotifier::class);
        $money = ($a->currency && $a->currency !== 'INR' ? $a->currency.' ' : '₹').number_format((float) $a->amount, 2);
        $text = mb_substr((string) $a->summary, 0, 200).' · '.$money;
        match ($event) {
            'money_requested' => $bell->notify($a->status === MoneyApproval::STATUS_PENDING_FINAL ? $bell->staff()->filter(fn (User $u) => $u->isSuperAdmin())
                : $bell->staff()->filter(fn (User $u) => $u->isSuperAdmin() || $this->canCheck($u)), 'money_approval', 'Money request waiting: '.(self::KINDS[$a->kind] ?? $a->kind), $text, '/money-approvals', 'money_approval', $a->id, $by->id),
            'money_checked' => $bell->notify($bell->staff()->filter(fn (User $u) => $u->isSuperAdmin()), 'money_approval_checked', 'Checked, waiting for your approval', $text, '/money-approvals', 'money_approval', $a->id, $by->id),
            'money_approved', 'money_rejected', 'money_failed' => $bell->notify(User::query()->find($a->requested_by_user_id), $event,
                ['money_approved' => 'Approved and done', 'money_rejected' => 'Turned down', 'money_failed' => 'Could not be done'][$event].': '.(self::KINDS[$a->kind] ?? $a->kind),
                $text.($a->rejection_reason ? ' · '.$a->rejection_reason : ''), '/money-approvals', 'money_approval', $a->id, $by->id),
            default => null,
        };

        SecurityEvents::record($event, ['label' => '#'.$a->id.' '.$a->summary, 'approval_id' => $a->id, 'kind' => $a->kind,
            'amount' => (string) $a->amount, 'status' => $a->status, 'by' => $by->email], $by->id, $a->tenant_id);
    }
}
