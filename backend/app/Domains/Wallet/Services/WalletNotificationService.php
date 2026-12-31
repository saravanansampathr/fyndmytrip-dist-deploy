<?php

namespace App\Domains\Wallet\Services;

use App\Domains\Notifications\Services\BrandedMail;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Models\User;
use App\Domains\Tenancy\Models\Tenant;
use App\Support\TenantMailBranding;

/**
 * "All transactions and change need to drop email to respective users, Not
 * to the margins or markup kept to them" — every wallet ledger entry and
 * every credit change emails the wallet's own owner (never platform staff),
 * and never mentions markup/commission/net-supplier-cost: WalletLedgerEntry
 * and the credit fields on Wallet simply don't carry that data, so there is
 * nothing margin-shaped for this class to leak by construction.
 *
 * Deliberately mail()-not-queue()d, same as AuthController's password reset
 * code — this environment has no queue worker running on cPanel shared
 * hosting, only the sync driver. Every call is wrapped so a mail hiccup
 * (SMTP timeout, etc.) can never fail the booking/payment/credit-change it
 * is reporting on; failures are reported to the log instead.
 *
 * Only OWNER_USER wallets resolve to a single person's inbox. An
 * OWNER_TENANT wallet (a reseller's commission-payout wallet, credited by
 * CommissionService) has no one individual owner, so it's silently skipped
 * here rather than guessed at.
 */
class WalletNotificationService
{
    public function notifyLedgerEntry(WalletLedgerEntry $entry): void
    {
        $wallet = $entry->wallet;
        $user = $this->resolveOwnerUser($wallet);
        $this->bell($entry, $wallet, $user);

        // Guest checkout users have no email (see GuestCheckoutService).
        if (! $user || ! $user->email) {
            return;
        }

        $verb = $entry->entry_type === WalletLedgerEntry::CREDIT ? 'credited' : 'debited';
        $label = self::REFERENCE_LABELS[$entry->reference_type] ?? ucfirst(str_replace('_', ' ', $entry->reference_type));
        $tenant = $wallet->tenant_id ? Tenant::query()->find($wallet->tenant_id) : null;
        $branding = TenantMailBranding::resolve($tenant);

        $this->send(
            $user->email,
            "Wallet {$verb}: ₹{$entry->amount}",
            "Hello {$user->name},\n\nYour {$branding['brand_name']} wallet was {$verb} for a {$label}.\n\n"
                ."Amount {$verb}: ₹{$entry->amount}\n"
                ."New balance: ₹{$entry->running_balance}\n"
                .'Date: '.($entry->created_at ?? now())->format('d M Y, g:i A')
                .($entry->remarks ? "\n\nRemarks: {$entry->remarks}" : '')
                ."\n\nIf this wasn't you, please contact support immediately.",
            $tenant,
        );
    }

    public function notifyCreditChange(Wallet $wallet, array $old, ?string $remarks = null): void
    {
        $user = $this->resolveOwnerUser($wallet);
        if ($user && (string) ($old['credit_limit'] ?? '') !== (string) $wallet->credit_limit) {
            app(\App\Domains\Notifications\Services\InAppNotifier::class)->notify($user, 'credit_limit', 'Your credit limit is now ₹'.number_format((float) $wallet->credit_limit, 2),
                $remarks, '/credit-bills', 'wallet', $wallet->id);
        }

        // Guest checkout users have no email (see GuestCheckoutService).
        if (! $user || ! $user->email) {
            return;
        }

        $tenant = $wallet->tenant_id ? Tenant::query()->find($wallet->tenant_id) : null;
        $branding = TenantMailBranding::resolve($tenant);
        $lines = ["Hello {$user->name},", '', "Your {$branding['brand_name']} credit terms have been updated.", ''];
        $header = count($lines);

        if ($old['credit_limit'] !== (string) $wallet->credit_limit) {
            $lines[] = "Credit limit: ₹{$old['credit_limit']} → ₹{$wallet->credit_limit}";
        }
        if ($old['credit_status'] !== $wallet->credit_status) {
            $lines[] = 'Credit status: '.ucfirst($old['credit_status']).' → '.ucfirst($wallet->credit_status);
        }
        if ($old['credit_terms'] !== $wallet->credit_terms) {
            $lines[] = 'Payment terms: '.ucfirst($old['credit_terms']).' → '.ucfirst($wallet->credit_terms);
        }
        $newDueAt = $wallet->credit_next_due_at?->toDateString();
        if ($old['credit_next_due_at'] !== $newDueAt) {
            $lines[] = 'Next due date: '.($old['credit_next_due_at'] ?: '—').' → '.($wallet->credit_next_due_at?->format('d M Y') ?? '—');
        }

        if (count($lines) === $header) {
            return; // Nothing actually changed — no-op update, no email.
        }

        if ($remarks) {
            $lines[] = '';
            $lines[] = "Note from our team: {$remarks}";
        }

        $this->send($user->email, 'Your credit terms have been updated', implode("\n", $lines), $tenant);
    }

    /** @return array{credit_limit: string, credit_terms: string, credit_next_due_at: string|null, credit_status: string} */
    public function snapshotCredit(Wallet $wallet): array
    {
        return [
            'credit_limit' => (string) $wallet->credit_limit,
            'credit_terms' => $wallet->credit_terms,
            'credit_next_due_at' => $wallet->credit_next_due_at?->toDateString(),
            'credit_status' => $wallet->credit_status,
        ];
    }

    /**
     * The bell (gaps-2): a person's wallet tells its owner; an account wallet (commission,
     * GST on commission) tells the account's admins.
     */
    protected function bell(WalletLedgerEntry $entry, Wallet $wallet, ?User $user): void
    {
        $bell = app(\App\Domains\Notifications\Services\InAppNotifier::class);
        $people = $user ? collect([$user]) : ($wallet->owner_type === Wallet::OWNER_TENANT ? $bell->accountAdmins($wallet->owner_id) : collect());
        if ($people->isEmpty() || $people->every(fn (User $u) => $u->role === User::ROLE_CUSTOMER && $entry->reference_type === WalletLedgerEntry::REF_BOOKING_PAYMENT)) {
            return; // a customer paying for its own booking already gets the booking line
        }
        $label = self::REFERENCE_LABELS[$entry->reference_type] ?? ucfirst(str_replace('_', ' ', $entry->reference_type));
        $verb = $entry->entry_type === WalletLedgerEntry::CREDIT ? 'added to' : 'taken from';
        $bell->notify($people, 'wallet_'.$entry->entry_type, '₹'.number_format((float) $entry->amount, 2)." {$verb} your wallet ({$label})",
            $entry->remarks ? mb_substr((string) $entry->remarks, 0, 200) : null, '/wallet', 'wallet_entry', $entry->id);
    }

    protected function resolveOwnerUser(Wallet $wallet): ?User
    {
        $owner = $wallet->owner;

        return $owner instanceof User ? $owner : null;
    }

    protected function send(string $to, string $subject, string $body, ?Tenant $tenant): void
    {
        try {
            BrandedMail::send($to, $subject, $body, $tenant, [
                'event' => str_contains($subject, 'credit terms') ? 'wallet_credit' : 'wallet',
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    protected const REFERENCE_LABELS = [
        'gst_claim' => 'GST on commission',
        'topup' => 'wallet top-up',
        'booking_payment' => 'booking payment',
        'refund' => 'refund',
        'cashback' => 'cashback',
        'commission_payout' => 'commission payout',
        'adjustment' => 'manual adjustment',
        'offline_payment' => 'offline payment approved',
        'group_deposit' => 'group booking deposit',
        'group_balance' => 'group booking balance payment',
        'hotel_group_deposit' => 'hotel group booking deposit',
        'hotel_group_balance' => 'hotel group booking balance payment',
    ];
}
