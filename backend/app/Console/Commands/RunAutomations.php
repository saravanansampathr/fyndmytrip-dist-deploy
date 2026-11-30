<?php

namespace App\Console\Commands;

use App\Domains\Automation\Services\AutomationEngine;
use Illuminate\Console\Command;

class RunAutomations extends Command
{
    protected $signature = 'automations:run';

    protected $description = 'Run every active booking automation rule once';

    public function handle(AutomationEngine $engine): int
    {
        $n = collect($engine->run())->sum(fn ($r) => count($r['matches']));
        $this->info("Automations acted on {$n} item(s).");

        return self::SUCCESS;
    }
}
