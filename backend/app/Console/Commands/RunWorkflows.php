<?php

namespace App\Console\Commands;

use App\Domains\Automation\Services\WorkflowEngine;
use App\Domains\Automation\Services\AutoTicketingService;
use Illuminate\Console\Command;

/** AI & automation: auto-ticketing retries and time-based workflow rules. Every minute. */
class RunWorkflows extends Command
{
    protected $signature = 'workflows:run';

    protected $description = 'Retry ticketing of paid bookings and run time-based automation rules';

    public function handle(AutoTicketingService $ticketing, WorkflowEngine $engine): int
    {
        $t = $ticketing->run();
        $n = $engine->runTimed();
        $this->info("Auto-ticketing: {$t['checked']} checked, {$t['ticketed']} ticketed, {$t['retrying']} retrying, {$t['gave_up']} handed to staff. Rules: {$n} actions.");

        return self::SUCCESS;
    }
}
