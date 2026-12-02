<?php

namespace App\Console\Commands;

use App\Domains\Travellers\Services\PassportScanService;
use Illuminate\Console\Command;

/**
 * Deletes uploaded passports once they are no longer needed: uploads never
 * used in a booking after config('passport.unlinked_hours'), and booked ones
 * config('passport.days_after_travel') days after the trip.
 */
class PurgePassportScans extends Command
{
    protected $signature = 'passports:purge';

    protected $description = 'Delete uploaded passport files that are past their keep-until date';

    public function handle(PassportScanService $scans): int
    {
        $this->info('Deleted '.$scans->purge().' passport upload(s).');

        return self::SUCCESS;
    }
}
