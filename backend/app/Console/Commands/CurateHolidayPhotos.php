<?php

namespace App\Console\Commands;

use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Holiday\Services\HolidayPhotoCurator;
use Illuminate\Console\Command;

/**
 * Makes every imported holiday package show sharp photos: drops supplier
 * photos too small for the page, puts the best one on the cover, tops up
 * with licensed high-resolution destination photos, and makes the smaller
 * card copies. A dry run (the default) only reports; --commit saves.
 */
class CurateHolidayPhotos extends Command
{
    protected $signature = 'holiday:photos
        {--supplier= : Only this supplier\'s packages (akbar, journeymeister, ...)}
        {--slug= : Only this package}
        {--no-top-up : Do not add destination photos}
        {--refresh-stock : Pick the destination photos again instead of keeping earlier picks}
        {--commit : Save the changes (otherwise a dry run)}';

    protected $description = 'Keep only sharp photos on holiday packages and top up with licensed high-resolution ones';

    public function handle(HolidayPhotoCurator $curator): int
    {
        $q = HolidayPackage::query()->withoutGlobalScopes()->whereNotNull('supplier_code')->where('supplier_code', '!=', '')
            ->when($this->option('supplier'), fn ($q, $s) => $q->where('supplier_code', $s))
            ->when($this->option('slug'), fn ($q, $s) => $q->where('slug', $s))
            ->whereIn('status', [HolidayPackage::STATUS_ACTIVE, HolidayPackage::STATUS_DRAFT])
            ->orderBy('id');
        // How many packages show each photo now, so destination photos are
        // spread out instead of the same one opening every package to a place.
        $curator->useCounts(\App\Domains\Holiday\Models\HolidayPackageMedia::query()
            ->whereHas('holidayPackage', fn ($p) => $p->withoutGlobalScopes()->whereIn('status', [HolidayPackage::STATUS_ACTIVE, HolidayPackage::STATUS_DRAFT]))
            ->where('media_type', 'image')->selectRaw('url, count(distinct holiday_package_id) as n')->groupBy('url')->pluck('n', 'url')
            ->map(fn ($n) => (int) $n)->all(), HolidayPackage::query()->withoutGlobalScopes()
            ->whereIn('status', [HolidayPackage::STATUS_ACTIVE, HolidayPackage::STATUS_DRAFT])->whereNotNull('cover_image_url')
            ->selectRaw('cover_image_url, count(*) as n')->groupBy('cover_image_url')->pluck('n', 'cover_image_url')->map(fn ($n) => (int) $n)->all());
        $t = ['packages' => 0, 'changed' => 0, 'dropped' => 0, 'added' => 0, 'no_photo' => 0];
        $q->with('media')->chunkById(50, function ($packages) use ($curator, &$t) {
            foreach ($packages as $p) {
                $r = $curator->applyTo($p, (bool) $this->option('commit'), ! $this->option('no-top-up'), (bool) $this->option('refresh-stock'));
                $t['packages']++;
                $t['changed'] += $r['changed'] ? 1 : 0;
                $t['dropped'] += $r['dropped'];
                $t['added'] += $r['added'];
                $t['no_photo'] += $r['photos'] === [] ? 1 : 0;
                $this->line(sprintf('%-60s kept %d, dropped %d, added %d%s', $p->slug, $r['kept'], $r['dropped'], $r['added'], $r['photos'] === [] ? ' NO SHARP PHOTO' : ''));
            }
        });
        $this->info(($this->option('commit') ? 'Saved: ' : 'Dry run: ').json_encode($t));

        return self::SUCCESS;
    }
}
