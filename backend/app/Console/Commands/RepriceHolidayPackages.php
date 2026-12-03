<?php

namespace App\Console\Commands;

use App\Domains\Holiday\Services\HolidayCatalogImporter;
use Illuminate\Console\Command;

/**
 * Recalculates the selling price of imported holiday packages from the
 * supplier price kept on each one (source_price), optionally with a new
 * margin. Dry run unless --commit.
 */
class RepriceHolidayPackages extends Command
{
    protected $signature = 'holiday:reprice
        {--supplier= : Only this supplier\'s packages (akbar, journeymeister, ...)}
        {--markup= : New margin % (default: keep each package\'s own margin)}
        {--commit : Write the changes (otherwise a dry run)}';

    protected $description = 'Recalculate imported holiday package prices from the supplier price';

    public function handle(HolidayCatalogImporter $importer): int
    {
        $markup = $this->option('markup');
        if ($markup !== null && (! is_numeric($markup) || (float) $markup < 0)) {
            $this->error('--markup must be a number of 0 or more.');

            return self::FAILURE;
        }
        $report = $importer->reprice($this->option('supplier') ?: null, $markup === null ? null : (string) $markup, (bool) $this->option('commit'));
        if ($report['packages']) {
            $this->table(['Ref', 'Package', 'Old price', 'New price'], array_map(fn ($p) => [$p['ref'], mb_strimwidth($p['name'], 0, 48, '…'), $p['old'], $p['new']], $report['packages']));
        }
        $this->info(sprintf('%s: %d repriced, %d unchanged.', $report['committed'] ? 'Saved' : 'Dry run (add --commit)', $report['repriced'], $report['unchanged']));

        return self::SUCCESS;
    }
}
