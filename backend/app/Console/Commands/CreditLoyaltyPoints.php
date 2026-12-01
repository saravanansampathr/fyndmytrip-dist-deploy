<?php

namespace App\Console\Commands;

use App\Domains\Loyalty\Services\LoyaltyService;
use Illuminate\Console\Command;

/** Daily: loyalty points for customers whose trip has ended (Admin settings → Rewards, "after the trip"). */
class CreditLoyaltyPoints extends Command
{
    protected $signature = 'loyalty:credit-trips {--lookback=45 : Only trips that ended within this many days}';

    protected $description = 'Give customers their loyalty points for completed trips';

    public function handle(LoyaltyService $loyalty): int
    {
        $n = $loyalty->creditCompletedTrips((int) $this->option('lookback'));
        $this->info("Points credited for {$n} bookings.");

        return self::SUCCESS;
    }
}
