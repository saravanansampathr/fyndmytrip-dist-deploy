<?php

namespace App\Domains\Payments\Services;

use App\Domains\Notifications\Services\BrandedMail;
use App\Domains\Payments\Models\OfflinePaymentRequest;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Offline payment capture (Platform Roadmap): a partner/agent transferred
 * funds outside the platform (NEFT/RTGS/IMPS/UPI/cash deposit/netbanking/
 * other) and is telling us so, attaching proof, for staff to verify against
 * their own bank statement before it becomes real wallet balance. See
 * OfflinePaymentRequest's docblock and OfflinePaymentController.
 */
class OfflinePaymentService
{
    public function __construct(protected WalletService $walletService) {}

    /**
     * @param array<int, UploadedFile> $attachments
     */
    public function submit(User $submittedBy, Wallet $wallet, array $data, array $attachments = []): OfflinePaymentRequest
    {
        return DB::transaction(function () use ($submittedBy, $wallet, $data, $attachments) {
            abort_if($this->sameReferenceExists((string) $data['transaction_ref_number']), 422,
                'A payment with this bank reference has already been sent for checking. Please contact support if it was a different transfer.');
            $request = OfflinePaymentRequest::query()->create([
                'tenant_id' => $wallet->tenant_id,
                'wallet_id' => $wallet->id,
                'requested_by_user_id' => $submittedBy->id,
                'payment_mode' => $data['payment_mode'],
                'amount' => $data['amount'],
                'transaction_date' => $data['transaction_date'],
                'transaction_ref_number' => $data['transaction_ref_number'],
                'bank_name' => $data['bank_name'] ?? null,
                'branch' => $data['branch'] ?? null,
                'our_bank_account' => $data['our_bank_account'] ?? null,
                'cheque_number' => $data['cheque_number'] ?? null,
                'cheque_date' => $data['cheque_date'] ?? null,
                'card_last4' => $data['card_last4'] ?? null,
                'booking_reference' => isset($data['booking_reference']) ? strtoupper(trim((string) $data['booking_reference'])) : null,
                'remarks' => $data['remarks'] ?? null,
            ]);

            foreach ($attachments as $file) {
                $this->storeAttachment($request, $file);
            }

            return $request->load('attachments');
        });
    }

    protected function storeAttachment(OfflinePaymentRequest $request, UploadedFile $file): void
    {
        // Pictures redrawn (no hidden data or GPS); type checked by UploadGuard::rule().
        $file = \App\Support\Security\UploadGuard::clean($file);
        // Private disk — never publicly served directly; see
        // OfflinePaymentController::downloadAttachment() for the only
        // access path, gated by ownership/review permission.
        $path = $file->storeAs(
            "offline-payments/{$request->id}",
            // Extension from the file's real content, never the name the
            // uploader chose (a "receipt.php" stays harmless).
            Str::uuid().'.'.($file->guessExtension() ?: 'bin'),
            'local',
        );

        $request->attachments()->create([
            'disk_path' => $path,
            'original_filename' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType(),
            'size_bytes' => $file->getSize(),
        ]);
    }

    public function approve(OfflinePaymentRequest $request, User $reviewer): OfflinePaymentRequest
    {
        abort_unless($request->isPending(), 422, 'This request has already been reviewed.');

        return DB::transaction(function () use ($request, $reviewer) {
            // Two approvals at the same moment (double click, two staff)
            // must not credit the wallet twice: lock the request and check again.
            $locked = OfflinePaymentRequest::withoutTenantScope()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->isPending(), 422, 'This request has already been reviewed.');
            $request->setRawAttributes($locked->getAttributes(), true);

            abort_if($this->sameReferenceExists((string) $request->transaction_ref_number, $request->id, [OfflinePaymentRequest::STATUS_APPROVED]), 422,
                'Another payment with this bank reference was already approved. Check the bank statement before crediting it again.');

            $wallet = Wallet::withoutTenantScope()->lockForUpdate()->findOrFail($request->wallet_id);

            $entry = $this->walletService->credit(
                $wallet,
                (string) $request->amount,
                WalletLedgerEntry::REF_OFFLINE_PAYMENT,
                $request->id,
                "Offline payment verified — {$request->payment_mode} ref {$request->transaction_ref_number}",
                $reviewer->id,
            );

            $request->update([
                'status' => OfflinePaymentRequest::STATUS_APPROVED,
                'reviewed_by_user_id' => $reviewer->id,
                'reviewed_at' => now(),
                'wallet_ledger_entry_id' => $entry->id,
            ]);

            return $request;
        });
    }

    /**
     * One bank reference (UTR / UPI ref / cheque no.) is one receipt: it can't
     * be sent for checking or approved twice, from any account (audit
     * 29 Dec 2026, SEC-6). Spaces and case are ignored.
     *
     * @param array<int, string>|null $statuses defaults to pending + approved
     */
    public function sameReferenceExists(string $reference, ?int $exceptId = null, ?array $statuses = null): bool
    {
        $normalised = strtoupper(preg_replace('/\s+/', '', $reference) ?? '');
        if ($normalised === '') {
            return false;
        }

        return OfflinePaymentRequest::withoutTenantScope()
            ->whereIn('status', $statuses ?? [OfflinePaymentRequest::STATUS_PENDING, OfflinePaymentRequest::STATUS_APPROVED])
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->whereRaw("UPPER(REPLACE(transaction_ref_number, ' ', '')) = ?", [$normalised])
            ->exists();
    }

    public function reject(OfflinePaymentRequest $request, User $reviewer, string $reason): OfflinePaymentRequest
    {
        abort_unless($request->isPending(), 422, 'This request has already been reviewed.');

        $updated = OfflinePaymentRequest::withoutTenantScope()->whereKey($request->id)
            ->where('status', OfflinePaymentRequest::STATUS_PENDING)
            ->update(['status' => OfflinePaymentRequest::STATUS_REJECTED]);
        abort_unless($updated === 1, 422, 'This request has already been reviewed.');

        $request->update([
            'status' => OfflinePaymentRequest::STATUS_REJECTED,
            'reviewed_by_user_id' => $reviewer->id,
            'reviewed_at' => now(),
            'rejection_reason' => $reason,
        ]);

        $this->notifyRejection($request);

        return $request;
    }

    /**
     * Rejection moves no money — WalletService's own notifier never fires
     * for it, so this is the one offline-payment path that has to send its
     * own email (approval rides WalletService::credit()'s existing hook).
     */
    protected function notifyRejection(OfflinePaymentRequest $request): void
    {
        $user = $request->requestedBy;

        if (! $user) {
            return;
        }

        try {
            BrandedMail::send(
                $user->email,
                'Your offline payment request was not approved',
                "Hello {$user->name},\n\nYour offline payment claim could not be verified and was not credited to your wallet.\n\n"
                    ."Amount: ₹{$request->amount}\nPayment mode: {$request->payment_mode}\nReference: {$request->transaction_ref_number}\n\n"
                    ."Reason: {$request->rejection_reason}\n\nIf you believe this is a mistake, please contact support with your transaction proof.",
                $request->tenant_id ? \App\Domains\Tenancy\Models\Tenant::query()->find($request->tenant_id) : null,
                ['event' => 'offline_payment'],
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
