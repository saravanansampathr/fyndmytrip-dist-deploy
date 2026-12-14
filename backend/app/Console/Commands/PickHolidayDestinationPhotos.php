<?php

namespace App\Console\Commands;

use App\Domains\Holiday\Services\HolidayDestinations;
use App\Domains\Holiday\Services\HolidayImageMirror;
use App\Domains\Holiday\Services\HolidayPhotoCurator;
use App\Domains\Holiday\Services\HolidayStockPhotos;
use Illuminate\Console\Command;

/**
 * Picks the photo of each "Explore by destination" tile: the famous view of
 * the place (Dal Lake for Kashmir, the Burj Khalifa for Dubai), sharp,
 * licensed for commercial use and credited, copied to our storage with its
 * card-size copy. A dry run (the default) only reports; --commit saves.
 */
class PickHolidayDestinationPhotos extends Command
{
    protected $signature = 'holiday:destination-photos
        {--only= : Only this destination key (kerala, dubai, ...)}
        {--commit : Save the picks (otherwise a dry run)}';

    protected $description = 'Pick a sharp licensed photo of each holiday destination tile';

    public function handle(HolidayStockPhotos $stock, HolidayImageMirror $mirror): int
    {
        $saved = HolidayDestinations::photos();
        $missing = [];
        foreach (HolidayDestinations::all() as $key => $d) {
            if ($this->option('only') && $this->option('only') !== $key) {
                continue;
            }
            $pick = null;
            foreach ($d['photo'] as $place) {
                foreach ($stock->forPlace($place, '', 3) as $c) {
                    $url = $mirror->mirror(HolidayPhotoCurator::STOCK_SUPPLIER, $c['url']);
                    $size = $url ? $mirror->size($url) : null;
                    if ($url && $size && HolidayPhotoCurator::sharp(...$size)) {
                        $pick = ['url' => $url, 'card_url' => HolidayDestinations::cardUrl($url), 'caption' => $c['caption'], 'place' => $place];
                        break 2;
                    }
                }
            }
            if ($pick) {
                $saved[$key] = $pick;
                $this->line(sprintf('%-12s %-28s %s', $key, $pick['place'], $pick['caption']));
            } else {
                $missing[] = $key;
                $this->warn(sprintf('%-12s no sharp licensed photo found (keeps %s)', $key, isset($saved[$key]) ? 'the earlier pick' : 'the artwork'));
            }
        }
        if ($this->option('commit')) {
            HolidayDestinations::savePhotos($saved);
        }
        $this->info(($this->option('commit') ? 'Saved: ' : 'Dry run: ').count($saved).' destinations with a photo'.($missing ? ', none for '.implode(', ', $missing) : ''));

        return self::SUCCESS;
    }
}
