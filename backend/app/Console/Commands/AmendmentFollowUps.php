<?php

namespace App\Console\Commands;

use App\Domains\Amendments\Services\AmendmentService;
use Illuminate\Console\Command;

/**
 * Every 15 minutes (routes/console.php): looks at the supplier's system for
 * amendments it is making, emails suppliers who have not answered (every
 * "chase_every_hours"), tells managers about anything open longer than
 * "escalate_after_hours", flags expired quotes and assigns new requests.
 */
class AmendmentFollowUps extends Command
{
    protected $signature = 'amendments:follow-up';

    protected $description = 'Chase suppliers, poll supplier systems and escalate open amendments';

    public function handle(AmendmentService $service): int
    {
        $out = $service->followUps();
        $this->info(collect($out)->map(fn ($n, $k) => "{$k}: {$n}")->implode(', '));

        return self::SUCCESS;
    }
}
