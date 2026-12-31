<?php

namespace App\Console\Commands;

use App\Domains\Wallet\Services\CreditInterestService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Nightly: interest for yesterday on every partner wallet whose credit is past its
 * due date and still drawn. Running it twice for a day adds nothing.
 *   php artisan credit:accrue-interest              yesterday
 *   php artisan credit:accrue-interest --date=2027-01-05
 */
class AccrueCreditInterest extends Command
{
    protected $signature = 'credit:accrue-interest {--date= : The day to accrue (default yesterday)}';

    protected $description = 'Add the day\'s interest on overdue partner credit';

    public function handle(CreditInterestService $interest): int
    {
        $day = $this->option('date') ? Carbon::parse((string) $this->option('date')) : now()->subDay();
        $n = $interest->accrue($day);
        $this->info("Interest added for {$day->toDateString()} on {$n} wallet(s) at {$interest->ratePercent()}% a year.");

        return self::SUCCESS;
    }
}
