<?php

namespace App\Console\Commands;

use App\Domains\Automation\Services\AutomationEngine;
use App\Domains\Automation\Services\AutoTicketingService;
use Illuminate\Console\Command;

/** AI & automation: auto-ticketing retries and time-based workflow rules. Every minute. */
class RunAutomations extends Command
{
    protected $signature = 'automation:run';

    protected $description = 'Retry ticketing of paid bookings and run time-based automation rules';

    public function handle(AutoTicketingService $ticketing, AutomationEngine $engine): int
    {
        $t = $ticketing->run();
        $n = $engine->runTimed();
        $this->info("Auto-ticketing: {$t['checked']} checked, {$t['ticketed']} ticketed, {$t['retrying']} retrying, {$t['gave_up']} handed to staff. Rules: {$n} actions.");

        return self::SUCCESS;
    }
}
