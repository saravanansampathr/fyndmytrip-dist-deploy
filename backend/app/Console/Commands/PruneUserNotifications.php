<?php

namespace App\Console\Commands;

use App\Domains\Notifications\Models\UserNotification;
use Illuminate\Console\Command;

/** Daily: deletes bell lines that were read more than 90 days ago, and any older than a year. */
class PruneUserNotifications extends Command
{
    protected $signature = 'notifications:prune';

    protected $description = 'Delete old read in-app notifications';

    public function handle(): int
    {
        $n = UserNotification::query()->where(fn ($q) => $q->where('read_at', '<', now()->subDays(90))->orWhere('created_at', '<', now()->subYear()))->delete();
        $this->info("Old notifications deleted: {$n}.");

        return self::SUCCESS;
    }
}
