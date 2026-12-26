<?php

namespace App\Console\Commands;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\RefundTransaction;
use App\Domains\Booking\Services\BookingLifecycle;
use App\Domains\BookingAccounts\Services\SupplierSettlementService;
use Illuminate\Console\Command;

/**
 * One-off after the first deploy of Booking accounts: adds the supplier cost
 * line for bookings confirmed before it existed, and the expected supplier
 * refund for those since cancelled or refunded. Sends no email. Safe to run
 * again (it skips bookings that already have the lines).
 */
class BackfillSupplierCosts extends Command
{
    protected $signature = 'accounts:backfill-supplier-costs';

    protected $description = 'Add supplier cost / expected refund lines for bookings made before Booking accounts';

    public function handle(SupplierSettlementService $settlements): int
    {
        config(['booking_accounts.silent' => true]);
        $n = 0;
        Booking::withoutTenantScope()->whereIn('status', [Booking::STATUS_TICKETED, Booking::STATUS_CONFIRMED, Booking::STATUS_CANCELLED, Booking::STATUS_REFUND_PROCESSING, Booking::STATUS_REFUNDED])
            ->where('supplier_net_amount', '>', 0)->orderBy('id')->chunk(200, function ($chunk) use ($settlements, &$n) {
                foreach ($chunk as $b) {
                    $wasConfirmed = in_array($b->status, [Booking::STATUS_TICKETED, Booking::STATUS_CONFIRMED], true)
                        || $b->statusHistory()->whereIn('to_status', [Booking::STATUS_TICKETED, ...(in_array($b->module, BookingLifecycle::CONFIRM_ONLY_MODULES, true) ? [Booking::STATUS_CONFIRMED] : [])])->exists();
                    if (! $wasConfirmed || ! $settlements->recordCost($b)) {
                        continue;
                    }
                    if (! in_array($b->status, [Booking::STATUS_TICKETED, Booking::STATUS_CONFIRMED], true)) {
                        $refund = RefundTransaction::query()->withoutGlobalScopes()->where('booking_id', $b->id)->where('status', '!=', RefundTransaction::STATUS_FAILED)->latest('id')->first();
                        $settlements->expectRefund($b, $refund ? (string) $refund->requested_amount : null);
                    }
                    $n++;
                }
            });
        $this->info("Supplier lines added for {$n} booking(s).");

        return self::SUCCESS;
    }
}
