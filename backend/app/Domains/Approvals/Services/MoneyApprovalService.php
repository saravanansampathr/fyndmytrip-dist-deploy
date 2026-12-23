<?php

namespace App\Domains\Approvals\Services;

use App\Domains\Approvals\Exceptions\MoneyActionFailed;
use App\Domains\Approvals\Models\MoneyApproval;
use App\Domains\Booking\Models\Booking;
use App\Domains\Settings\Services\SettingsService;
use App\Models\User;
use App\Support\Security\SecurityEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Two-step money approval: maker, checker, final approver.
 *
 * When Admin settings → Security & health → "Money needs two approvals" is
 * on, a money action by a FyndMyTrip staff login (not a super admin) does
 * not happen straight away. The controller calls intercept(), which stores exactly what would be
 * done and answers 202. Then:
 *   1. check():   a login with the "Check money requests" right (money.check,
 *                 e.g. an accountant or manager) who did not ask for it;
 *   2. approve(): a super admin who neither asked for it nor checked it;
 *                 only now does the money move (execute()).
 * Anyone with the right, a super admin, or the person who asked can reject.
 * A super admin's own money actions are not queued: they are the final
 * approver. Every step is in the row and in the security trail.
 */
class MoneyApprovalService
{
    public const KINDS = [
        'wallet_deposit' => 'Approve a bank / cheque deposit into a wallet',
        'credit_limit' => 'Change a credit limit',
        'loyalty_points' => 'Add or remove loyalty points',
        'refund' => 'Refund a booking',
        'failed_booking_refund' => 'Refund a paid booking that failed',
        'settlement_paid' => 'Mark a partner settlement as paid',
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

        $open = MoneyApproval::query()->where('kind', $kind)->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)->whereIn('status', MoneyApproval::OPEN)->first();
        abort_if($open, 409, 'This is already waiting for approval (request #'.($open?->id).').');

        $a = MoneyApproval::query()->create([
            'kind' => $kind, 'subject_type' => $subjectType, 'subject_id' => $subjectId, 'tenant_id' => $tenantId,
            'amount' => $amount, 'summary' => mb_substr($summary, 0, 255), 'payload' => $payload,
            'status' => MoneyApproval::STATUS_PENDING_CHECK, 'requested_by_user_id' => $actor->id,
            'request_note' => $note !== null ? mb_substr($note, 0, 500) : null,
        ]);
        $this->record('money_requested', $a, $actor);

        return response()->json([
            'message' => 'Sent for approval: an accountant or manager checks it, then a super admin approves it. Nothing has changed yet.',
            'approval_required' => true,
            'data' => $this->view($a),
        ], 202);
    }

    public function check(MoneyApproval $approval, User $by, ?string $note = null): MoneyApproval
    {
        abort_unless($this->canCheck($by), 403, 'You do not have the "Check money requests" right.');

        return DB::transaction(function () use ($approval, $by, $note) {
            $a = MoneyApproval::query()->whereKey($approval->id)->lockForUpdate()->firstOrFail();
            abort_unless($a->status === MoneyApproval::STATUS_PENDING_CHECK, 409, 'This request is not waiting for a check.');
            abort_if($a->requested_by_user_id === $by->id, 403, 'You asked for this, so someone else must check it.');
            $a->update(['status' => MoneyApproval::STATUS_PENDING_FINAL, 'checked_by_user_id' => $by->id, 'checked_at' => now(),
                'check_note' => $note !== null ? mb_substr($note, 0, 500) : null]);
            $this->record('money_checked', $a, $by);

            return $a;
        });
    }

    public function approve(MoneyApproval $approval, User $by, ?string $note = null): MoneyApproval
    {
        abort_unless($by->isSuperAdmin(), 403, 'Only a super admin gives the final approval.');

        try {
            return DB::transaction(function () use ($approval, $by, $note) {
                $a = MoneyApproval::query()->whereKey($approval->id)->lockForUpdate()->firstOrFail();
                abort_unless($a->status === MoneyApproval::STATUS_PENDING_FINAL, 409, 'This request has not been checked yet, or is already done.');
                abort_if($a->requested_by_user_id === $by->id, 403, 'You asked for this, so another super admin must approve it.');
                abort_if($a->checked_by_user_id === $by->id, 403, 'You checked this, so another super admin must approve it.');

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
            // The transaction above is rolled back by now, so nothing of the
            // action stays; only the failure is written down.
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

            case 'failed_booking_refund':
                $booking = Booking::withoutTenantScope()->findOrFail($a->subject_id);
                $refund = app(\App\Http\Controllers\Api\FailedBookingController::class)->performRefund($booking, $p, $by);

                return 'Refund #'.$refund->id.' ('.$refund->method.') started.';

            case 'settlement_paid':
                $s = \App\Domains\Payments\Models\GatewaySettlement::query()->findOrFail($a->subject_id);
                app(\App\Http\Controllers\Api\PartnerGatewayController::class)->markSettled($s, $by, $p['note'] ?? null);

                return 'Settlement marked as paid.';
        }

        throw new \RuntimeException('Unknown money action.');
    }

    protected function record(string $event, MoneyApproval $a, User $by): void
    {
        SecurityEvents::record($event, ['label' => '#'.$a->id.' '.$a->summary, 'approval_id' => $a->id, 'kind' => $a->kind,
            'amount' => (string) $a->amount, 'status' => $a->status, 'by' => $by->email], $by->id, $a->tenant_id);
    }
}
