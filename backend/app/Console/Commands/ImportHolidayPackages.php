<?php

namespace App\Console\Commands;

use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Holiday\Services\HolidayCatalogImporter;
use Illuminate\Console\Command;

/**
 * Imports a supplier's holiday packages (Akbar Travels, Journeymeister, ...)
 * from a JSON feed, priced at the supplier's price plus our margin (10%).
 * Feed format: docs/holiday-supplier-import.md. A dry run (the default)
 * checks the whole feed and shows what would change; --commit writes it.
 */
class ImportHolidayPackages extends Command
{
    protected $signature = 'holiday:import
        {file : JSON feed: an array of packages, or {"packages": [...]}}
        {--supplier= : Supplier code: akbar, journeymeister or tripjack}
        {--markup=10 : Our margin in % on the supplier price, for new packages (and all with --reset-markup)}
        {--status=draft : Status of NEW packages: draft (not on sale yet) or active}
        {--share-on-platform-site : Show new packages on the FyndMyTrip website too}
        {--images-licensed : The supplier lets us use the photos in this feed}
        {--mirror-images : Keep our own copy of each photo and show that, not the supplier address}
        {--curate-photos : With --mirror-images: show only sharp photos, topped up with licensed destination photos (see holiday:photos)}
        {--reset-markup : Put every package in the feed back on --markup, even where an admin changed it}
        {--pause-missing : Pause this supplier\'s packages that are no longer in the feed}
        {--commit : Write the changes (otherwise a dry run)}';

    protected $description = 'Import holiday packages from a supplier feed at supplier price + our margin';

    public function handle(HolidayCatalogImporter $importer): int
    {
        $file = (string) $this->argument('file');
        if (! is_readable($file)) {
            $this->error("Cannot read {$file}");

            return self::FAILURE;
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (! is_array($data)) {
            $this->error('The file is not valid JSON: '.json_last_error_msg());

            return self::FAILURE;
        }
        $rows = array_is_list($data) ? $data : ($data['packages'] ?? null);
        if (! is_array($rows) || $rows === []) {
            $this->error('No packages found in the file.');

            return self::FAILURE;
        }
        $status = (string) $this->option('status');
        if (! in_array($status, [HolidayPackage::STATUS_DRAFT, HolidayPackage::STATUS_ACTIVE], true)) {
            $this->error('--status must be draft or active.');

            return self::FAILURE;
        }

        try {
            $report = $importer->import($rows, [
                'supplier' => (string) $this->option('supplier'),
                'markup' => (string) $this->option('markup'),
                'status' => $status,
                'share_on_platform_site' => (bool) $this->option('share-on-platform-site'),
                'images_licensed' => (bool) $this->option('images-licensed'),
                'mirror_images' => (bool) $this->option('mirror-images'),
                'curate_photos' => (bool) $this->option('curate-photos') && (bool) $this->option('mirror-images'),
                'reset_markup' => (bool) $this->option('reset-markup'),
                'pause_missing' => (bool) $this->option('pause-missing'),
                'commit' => (bool) $this->option('commit'),
                'tenant_id' => null,
            ]);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($report['errors']) {
            $this->error(count($report['errors']).' row(s) have problems; nothing was imported:');
            foreach ($report['errors'] as $row => $message) {
                $this->line("  row {$row}: {$message}");
            }

            return self::FAILURE;
        }

        $this->table(['Ref', 'Package', 'Action', 'Supplier price', 'Margin %', 'Our price', 'Status', 'Photos'], array_map(fn ($p) => [
            $p['ref'], mb_strimwidth($p['name'], 0, 48, '…'), $p['action'], $p['currency'].' '.$p['source_price'], $p['markup_percent'], $p['currency'].' '.$p['sell_price'], $p['status'], $p['images'],
        ], $report['packages']));
        $this->info(sprintf('%s: %d created, %d updated, %d unchanged, %d paused.',
            $report['committed'] ? 'Imported' : 'Dry run (nothing written; add --commit)', $report['created'], $report['updated'], $report['unchanged'], $report['paused']));

        return self::SUCCESS;
    }
}
