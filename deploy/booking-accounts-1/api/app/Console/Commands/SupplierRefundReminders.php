<?php

namespace App\Console\Commands;

use App\Domains\BookingAccounts\Models\SupplierSettlement;
use App\Domains\BookingAccounts\Services\BookingMoneyNotifier;
use App\Domains\Settings\Services\SettingsService;
use Illuminate\Console\Command;

/**
 * Daily: every supplier refund past its due date gets a reminder email to
 * the supplier (at most once every 3 days per booking) and a line to the
 * staff alert list. Off with "Remind the supplier when a refund is late"
 * in Booking accounts → Settings.
 */
class SupplierRefundReminders extends Command
{
    protected $signature = 'accounts:supplier-refund-reminders {--dry-run : list them, send nothing}';

    protected $description = 'Remind suppliers (and staff) about refunds past their due date';

    public function handle(SettingsService $settings, BookingMoneyNotifier $notifier): int
    {
        if (! $settings->value('booking_accounts', 'remind_supplier_when_late', true)) {
            $this->info('Reminders are switched off in Booking accounts settings.');

            return self::SUCCESS;
        }
        $late = SupplierSettlement::query()->where('kind', SupplierSettlement::KIND_REFUND)->where('status', SupplierSettlement::STATUS_EXPECTED)
            ->whereDate('expected_on', '<', today())
            ->where(fn ($q) => $q->whereNull('reminded_at')->orWhere('reminded_at', '<', now()->subDays(3)))
            ->orderBy('expected_on')->limit(200)->get();

        foreach ($late as $row) {
            $this->line("{$row->supplier_code} booking #{$row->booking_id}: {$row->currency} {$row->expected_amount}, due {$row->expected_on->toDateString()}");
            if (! $this->option('dry-run')) {
                $notifier->supplierRefundLate($row);
                $row->update(['reminded_at' => now()]);
            }
        }
        $this->info($late->count().' late supplier refund(s).');

        return self::SUCCESS;
    }
}
