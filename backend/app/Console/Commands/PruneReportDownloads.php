<?php

namespace App\Console\Commands;

use App\Domains\Reporting\Services\DownloadCentreService;
use Illuminate\Console\Command;

/** Daily: deletes download centre files older than 30 days. */
class PruneReportDownloads extends Command
{
    protected $signature = 'downloads:prune';

    protected $description = 'Delete download centre files older than 30 days';

    public function handle(DownloadCentreService $centre): int
    {
        $this->info('Old downloads deleted: '.$centre->prune().'.');

        return self::SUCCESS;
    }
}
