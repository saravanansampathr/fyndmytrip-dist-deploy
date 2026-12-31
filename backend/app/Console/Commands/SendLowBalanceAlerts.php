<?php

namespace App\Console\Commands;

use App\Domains\PartnerFinance\Services\LowBalanceAlertService;
use Illuminate\Console\Command;

/** Hourly: emails partners whose wallet is under the low balance level they set (once a day at most). */
class SendLowBalanceAlerts extends Command
{
    protected $signature = 'wallet:low-balance-alerts';

    protected $description = 'Email partners whose wallet is below their low balance level';

    public function handle(LowBalanceAlertService $alerts): int
    {
        $this->info('Low balance alerts sent: '.$alerts->run().'.');

        return self::SUCCESS;
    }
}
