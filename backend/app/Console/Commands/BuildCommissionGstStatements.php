<?php

namespace App\Console\Commands;

use App\Domains\PartnerFinance\Services\CommissionGstClaimService;
use Illuminate\Console\Command;

/**
 * Monthly (2nd, 06:00): last month's GST-on-commission statements for every
 * GST-registered partner. Does nothing while GST on commission is switched off.
 *   php artisan commission-gst:statements                  last month
 *   php artisan commission-gst:statements --period=2027-01
 */
class BuildCommissionGstStatements extends Command
{
    protected $signature = 'commission-gst:statements {--period= : YYYY-MM (default last month)}';

    protected $description = 'Build the monthly GST-on-commission statements for partners';

    public function handle(CommissionGstClaimService $claims): int
    {
        if (! $claims->enabled()) {
            $this->info('GST on commission is switched off (Partner finance settings). Nothing built.');

            return self::SUCCESS;
        }
        $period = (string) ($this->option('period') ?: now()->subMonthNoOverflow()->format('Y-m'));
        $this->info("Statements for {$period}: ".$claims->buildMonth($period).'.');

        return self::SUCCESS;
    }
}
