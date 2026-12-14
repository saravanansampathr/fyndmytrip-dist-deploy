<?php

namespace App\Domains\Holiday\Services;

use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Holiday\Models\HolidayPackagePriceChange;
use App\Domains\Holiday\Models\HolidayPackageRate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Brings a supplier's holiday catalogue (Akbar Travels, Journeymeister, ...)
 * into our holiday packages, priced at the supplier's price plus our margin.
 *
 * One package per (supplier_code, supplier_package_ref): a second import of
 * the same feed updates the packages it made, never duplicates them.
 *
 * Prices
 *  - The supplier's price per adult (twin sharing) is kept as source_price
 *    and becomes the package's net (cost) price. Our margin is the package's
 *    markup_percent (10% unless --markup says otherwise), so
 *    sell_price = source_price × 1.10. Occupancy prices, month/season rates
 *    and fixed departures carry the supplier's price too and get the same
 *    margin on top.
 *  - On a re-import, a margin an admin changed by hand on a package is kept;
 *    only the supplier's price moves. --reset-markup puts every package of
 *    the feed back on the import margin.
 *  - Every change of price is written to the package's price history.
 *  - Partners and agents add their own markup on top of this price at
 *    booking (MarkupService); FyndMyTrip's margin is never reduced by them.
 *
 * Content
 *  - Descriptions must be our own words: the feed carries the text we wrote,
 *    not the supplier's copy.
 *  - Photos are only kept when the feed says we may use them
 *    (images_licensed: true, or --images-licensed for a whole feed the
 *    supplier gave us for resale). Otherwise the package shows our own
 *    destination artwork.
 *
 * New packages start as draft (not on sale) unless the status says otherwise;
 * packages already on sale keep their status. Packages of the supplier that
 * are no longer in the feed are paused only with pause_missing.
 */
class HolidayCatalogImporter
{
    public const DEFAULT_MARKUP = '10.00';

    protected const OCCUPANCY_KEYS = ['adult_sharing', 'adult_single', 'child_with_bed', 'child_without_bed', 'infant'];

    protected const CATEGORY_LIMIT = 100;

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array{supplier: string, commit?: bool, curate_photos?: bool, markup?: string, status?: string, images_licensed?: bool, mirror_images?: bool, reset_markup?: bool, pause_missing?: bool, tenant_id?: ?int, share_on_platform_site?: bool}  $options
     * @return array{created: int, updated: int, unchanged: int, paused: int, errors: array<int, string>, packages: array<int, array<string, mixed>>, committed: bool}
     */
    public function import(array $rows, array $options): array
    {
        $supplier = (string) $options['supplier'];
        if (! in_array($supplier, HolidayPackage::SUPPLIERS, true) || $supplier === HolidayPackage::SUPPLIER_MANUAL) {
            throw new \InvalidArgumentException("Unknown supplier '{$supplier}'. Use one of: ".implode(', ', array_diff(HolidayPackage::SUPPLIERS, [HolidayPackage::SUPPLIER_MANUAL])));
        }
        $markup = (string) BigDecimal::of((string) ($options['markup'] ?? self::DEFAULT_MARKUP))->toScale(2, RoundingMode::HALF_UP);
        if (BigDecimal::of($markup)->isLessThan(0)) {
            throw new \InvalidArgumentException('The margin cannot be negative.');
        }

        $report = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'paused' => 0, 'errors' => [], 'packages' => [], 'committed' => false];

        // Check every row first: a feed with a bad row writes nothing.
        $clean = [];
        $seen = [];
        foreach (array_values($rows) as $i => $row) {
            $line = $i + 1;
            try {
                $item = $this->normalise($row);
            } catch (\InvalidArgumentException $e) {
                $report['errors'][$line] = $e->getMessage();

                continue;
            }
            if (isset($seen[$item['ref']])) {
                $report['errors'][$line] = "Reference {$item['ref']} appears twice in the feed (also row {$seen[$item['ref']]}).";

                continue;
            }
            $seen[$item['ref']] = $line;
            $clean[] = $item;
        }
        if ($report['errors']) {
            return $report;
        }

        DB::beginTransaction();
        try {
            foreach ($clean as $item) {
                $report['packages'][] = $this->upsert($item, $supplier, $markup, $options, $report);
            }

            if (! empty($options['pause_missing'])) {
                $missing = HolidayPackage::query()
                    ->where('supplier_code', $supplier)
                    ->when(array_key_exists('tenant_id', $options), fn ($q) => $options['tenant_id'] === null ? $q->whereNull('tenant_id') : $q->where('tenant_id', $options['tenant_id']))
                    ->whereNotIn('supplier_package_ref', array_keys($seen))
                    ->where('status', HolidayPackage::STATUS_ACTIVE)
                    ->get();
                foreach ($missing as $package) {
                    $package->update(['status' => HolidayPackage::STATUS_PAUSED]);
                    $report['paused']++;
                }
            }

            if (! empty($options['commit'])) {
                DB::commit();
                $report['committed'] = true;
            } else {
                DB::rollBack();
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $report;
    }

    /**
     * Recalculates selling prices from the supplier price kept on each
     * package — after a margin change, for instance. Only packages that came
     * from a supplier feed (source_price set) are touched.
     *
     * @return array{repriced: int, unchanged: int, committed: bool, packages: array<int, array<string, string>>}
     */
    public function reprice(?string $supplier, ?string $markup, bool $commit): array
    {
        $report = ['repriced' => 0, 'unchanged' => 0, 'committed' => false, 'packages' => []];
        $markup = $markup === null ? null : (string) BigDecimal::of($markup)->toScale(2, RoundingMode::HALF_UP);

        DB::beginTransaction();
        try {
            $query = HolidayPackage::query()->whereNotNull('source_price')->with('priceTiers')
                ->when($supplier, fn ($q) => $q->where('supplier_code', $supplier));
            foreach ($query->get() as $package) {
                $pct = $markup ?? (string) $package->markup_percent;
                $net = (string) $package->source_price;
                $sell = HolidayPackage::priceWithMarkup($net, $pct);
                $tiersChanged = false;
                foreach ($package->priceTiers as $tier) {
                    $tierSell = HolidayPackage::priceWithMarkup((string) $tier->net_price, $pct);
                    if ((string) $tier->sell_price !== $tierSell || (string) $tier->markup_percent !== $pct) {
                        $tier->update(['markup_percent' => $pct, 'sell_price' => $tierSell]);
                        $tiersChanged = true;
                    }
                }
                // Imported departures/seasons carry no margin of their own, so
                // they follow the package margin; a margin an admin set on a
                // single rate is left as it is.
                $old = ['net_price' => (string) $package->net_price, 'markup_percent' => (string) $package->markup_percent, 'sell_price' => (string) $package->sell_price];
                $new = ['net_price' => (string) BigDecimal::of($net)->toScale(2), 'markup_percent' => $pct, 'sell_price' => $sell];
                if ($old === $new && ! $tiersChanged) {
                    $report['unchanged']++;

                    continue;
                }
                $package->update($new);
                HolidayPackagePriceChange::log($package->id, 'base', 'Selling price recalculated from supplier price', $old, $new);
                $report['repriced']++;
                $report['packages'][] = ['ref' => (string) $package->supplier_package_ref, 'name' => $package->name, 'old' => $old['sell_price'], 'new' => $sell];
            }
            if ($commit) {
                DB::commit();
                $report['committed'] = true;
            } else {
                DB::rollBack();
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        return $report;
    }

    /** @return array<string, mixed> */
    protected function upsert(array $item, string $supplier, string $markup, array $options, array &$report): array
    {
        $tenantId = $options['tenant_id'] ?? null;
        $package = HolidayPackage::query()
            ->where('supplier_code', $supplier)
            ->where('supplier_package_ref', $item['ref'])
            ->when($tenantId === null, fn ($q) => $q->whereNull('tenant_id'), fn ($q) => $q->where('tenant_id', $tenantId))
            ->with(['priceTiers', 'rates', 'itineraryDays', 'media'])
            ->first();

        $pct = $package && empty($options['reset_markup']) ? (string) $package->markup_percent : $markup;
        $imagesOk = ! empty($options['images_licensed']) || ! empty($item['images_licensed']);
        $images = $imagesOk ? $item['images'] : [];
        // Our own copies of the photos (only when writing; a dry run just counts them).
        if ($images && ! empty($options['mirror_images']) && ! empty($options['commit'])) {
            $mirror = app(HolidayImageMirror::class);
            $images = array_values(array_filter(array_map(fn ($u) => $mirror->mirror($supplier, $u), $images)));
        }

        $attributes = [
            'name' => $item['name'],
            'package_type' => $item['package_type'],
            'booking_scope' => $item['booking_scope'],
            'category' => $item['category'],
            'destination_country' => $item['destination_country'],
            'destination_city' => $item['destination_city'],
            'route_summary' => $item['route_summary'],
            'duration_nights' => $item['duration_nights'],
            'duration_days' => $item['duration_days'],
            'max_pax_label' => $item['max_pax_label'],
            'hotel_category' => $item['hotel_category'],
            'is_fixed_departure' => $item['is_fixed_departure'],
            'valid_from' => $item['valid_from'],
            'valid_to' => $item['valid_to'],
            'book_from' => $item['book_from'],
            'book_until' => $item['book_until'],
            'booking_cutoff_days' => $item['booking_cutoff_days'],
            'currency' => $item['currency'],
            'inclusions' => $item['inclusions'],
            'exclusions' => $item['exclusions'],
            'terms' => $item['terms'],
            'source_price' => $item['price'],
            'source_currency' => $item['currency'],
            'source_url' => $item['source_url'],
            'source_checked_at' => now(),
            'synced_at' => now(),
            'net_price' => $item['price'],
            'markup_percent' => $pct,
            'sell_price' => HolidayPackage::priceWithMarkup($item['price'], $pct),
            'pricing_mode' => $item['departures'] ? HolidayPackage::PRICING_DEPARTURES : ($item['rates'] ? HolidayPackage::PRICING_SEASONAL : HolidayPackage::PRICING_FIXED),
        ];
        // Never replace a photo an admin uploaded with nothing; replace ours when licensed ones arrive.
        if ($images) {
            $attributes['cover_image_url'] = $images[0];
        }

        $isNew = ! $package;
        if ($isNew) {
            $package = new HolidayPackage([
                'tenant_id' => $tenantId,
                'supplier_code' => $supplier,
                'supplier_package_ref' => $item['ref'],
                'slug' => HolidayPackage::uniqueSlugFor($item['slug'] ?: $item['name']),
                'share_on_platform_site' => $options['share_on_platform_site'] ?? false,
                'status' => $item['status'] ?? ($options['status'] ?? HolidayPackage::STATUS_DRAFT),
            ]);
            $oldPrice = null;
        } else {
            $oldPrice = ['net_price' => (string) $package->net_price, 'markup_percent' => (string) $package->markup_percent, 'sell_price' => (string) $package->sell_price];
            if (! empty($item['status'])) {
                $attributes['status'] = $item['status'];
            }
        }

        $package->fill($attributes);
        $contentChanged = $isNew || $package->isDirty(array_diff(array_keys($attributes), ['source_checked_at', 'synced_at']));
        $package->save();

        $newPrice = ['net_price' => (string) $package->net_price, 'markup_percent' => (string) $package->markup_percent, 'sell_price' => (string) $package->sell_price];
        if ($oldPrice !== $newPrice) {
            HolidayPackagePriceChange::log($package->id, 'base', $isNew ? "Imported from {$supplier}" : "Supplier price updated ({$supplier})", $oldPrice, $newPrice);
        }

        $contentChanged = $this->syncTiers($package, $item, $pct) || $contentChanged;
        $contentChanged = $this->syncRates($package, $item) || $contentChanged;
        $contentChanged = $this->syncDays($package, $item) || $contentChanged;
        if ($images && ! empty($options['curate_photos'])) {
            // Supplier photos, then only the sharp ones (topped up with
            // licensed destination photos); changed only if the result differs.
            $before = [$package->cover_image_url, $package->media->map(fn ($m) => [$m->url, $m->caption])->values()->all()];
            $this->syncMedia($package, $images);
            $package->unsetRelation('media');
            app(HolidayPhotoCurator::class)->applyTo($package->refresh());
            $package->load('media');
            $contentChanged = $before !== [$package->cover_image_url, $package->media->map(fn ($m) => [$m->url, $m->caption])->values()->all()] || $contentChanged;
        } elseif ($images) {
            $contentChanged = $this->syncMedia($package, $images) || $contentChanged;
        }

        $report[$isNew ? 'created' : ($contentChanged ? 'updated' : 'unchanged')]++;

        return [
            'ref' => $item['ref'], 'slug' => $package->slug, 'name' => $package->name,
            'action' => $isNew ? 'created' : ($contentChanged ? 'updated' : 'unchanged'),
            'source_price' => (string) $package->source_price, 'markup_percent' => (string) $package->markup_percent,
            'sell_price' => (string) $package->sell_price, 'currency' => $package->currency, 'status' => $package->status,
            'images' => count($images),
        ];
    }

    protected function syncTiers(HolidayPackage $package, array $item, string $pct): bool
    {
        $want = [];
        foreach ($item['tiers'] as $occ => $net) {
            $want[$occ] = ['net_price' => $net, 'markup_percent' => $pct, 'sell_price' => HolidayPackage::priceWithMarkup($net, $pct), 'currency' => $item['currency']];
        }
        $have = $package->priceTiers->keyBy('occupancy_type');
        $changed = false;
        foreach ($have as $occ => $tier) {
            if (! isset($want[$occ])) {
                $tier->delete();
                $changed = true;
            }
        }
        foreach ($want as $occ => $values) {
            $tier = $have->get($occ);
            if (! $tier) {
                $package->priceTiers()->create(['occupancy_type' => $occ, 'age_label' => $item['tier_labels'][$occ] ?? null] + $values);
                $changed = true;

                continue;
            }
            $tier->fill($values + ['age_label' => $item['tier_labels'][$occ] ?? $tier->age_label]);
            if ($tier->isDirty()) {
                $old = ['net_price' => (string) $tier->getOriginal('net_price'), 'sell_price' => (string) $tier->getOriginal('sell_price')];
                $tier->save();
                HolidayPackagePriceChange::log($package->id, 'tier', "Supplier price updated ({$occ})", $old, ['net_price' => (string) $tier->net_price, 'sell_price' => (string) $tier->sell_price]);
                $changed = true;
            }
        }
        $package->unsetRelation('priceTiers');

        return $changed;
    }

    /** Departures and seasons from the feed replace the previous import's; the package margin applies. */
    protected function syncRates(HolidayPackage $package, array $item): bool
    {
        $want = [];
        foreach ($item['departures'] as $d) {
            $want[] = ['rate_type' => HolidayPackageRate::TYPE_DEPARTURE, 'label' => $d['label'], 'month' => null, 'year' => null,
                'start_date' => $d['date'], 'end_date' => $d['date'], 'seats' => $d['seats']] + $d['nets'];
        }
        foreach ($item['rates'] as $r) {
            $want[] = ['rate_type' => HolidayPackageRate::TYPE_SEASON, 'label' => $r['label'], 'month' => null, 'year' => null,
                'start_date' => $r['from'], 'end_date' => $r['to'], 'seats' => null] + $r['nets'];
        }
        $fingerprint = fn (array $rows) => collect($rows)->map(fn ($r) => implode('|', [
            $r['rate_type'], $r['label'] ?? '', (string) ($r['start_date'] ?? ''), (string) ($r['end_date'] ?? ''), (string) ($r['seats'] ?? ''),
            ...array_map(fn ($k) => $r[$k] === null ? '' : (string) BigDecimal::of((string) $r[$k])->toScale(2), ['adult_sharing_net', 'adult_single_net', 'child_with_bed_net', 'child_without_bed_net', 'infant_net']),
        ]))->sort()->values()->all();
        $existing = $package->rates->map(fn (HolidayPackageRate $r) => [
            'rate_type' => $r->rate_type, 'label' => $r->label, 'start_date' => $r->start_date?->toDateString(), 'end_date' => $r->end_date?->toDateString(),
            'seats' => $r->seats, 'adult_sharing_net' => $r->adult_sharing_net, 'adult_single_net' => $r->adult_single_net,
            'child_with_bed_net' => $r->child_with_bed_net, 'child_without_bed_net' => $r->child_without_bed_net, 'infant_net' => $r->infant_net,
        ])->all();
        if ($fingerprint($existing) === $fingerprint($want)) {
            return false;
        }
        $package->rates()->delete();
        foreach ($want as $rate) {
            $package->rates()->create($rate + ['is_active' => true, 'stop_sale' => false]);
        }
        HolidayPackagePriceChange::log($package->id, 'rates', 'Departures / seasons updated from supplier', ['count' => count($existing)], ['count' => count($want)]);

        return true;
    }

    protected function syncDays(HolidayPackage $package, array $item): bool
    {
        $existing = $package->itineraryDays->map(fn ($d) => [$d->day_number, $d->title, (string) $d->description])->values()->all();
        $want = array_map(fn ($d) => [$d['day'], $d['title'], (string) $d['description']], $item['itinerary']);
        if ($existing === $want) {
            return false;
        }
        $package->itineraryDays()->delete();
        foreach ($item['itinerary'] as $d) {
            $package->itineraryDays()->create(['day_number' => $d['day'], 'title' => $d['title'], 'description' => $d['description']]);
        }

        return true;
    }

    protected function syncMedia(HolidayPackage $package, array $images): bool
    {
        if ($package->media->pluck('url')->values()->all() === array_values($images)) {
            return false;
        }
        $package->media()->delete();
        foreach (array_values($images) as $i => $url) {
            $package->media()->create(['media_type' => 'image', 'url' => $url, 'sort_order' => $i]);
        }

        return true;
    }

    /**
     * Checks and tidies one feed row.
     *
     * @return array<string, mixed>
     */
    public function normalise(array $row): array
    {
        $get = fn (string $key, $default = null) => Arr::get($row, $key, $default);
        $text = function ($v, int $max = 191) {
            $v = is_scalar($v) ? trim(strip_tags((string) $v)) : '';
            $v = preg_replace('/\s+/u', ' ', $v);

            return $v === '' ? null : mb_substr($v, 0, $max);
        };
        $money = function ($v, string $what, bool $allowZero = false) {
            if ($v === null || $v === '') {
                return null;
            }
            $v = str_replace([',', ' ', '₹'], '', (string) $v);
            if (! is_numeric($v) || (float) $v < 0 || (! $allowZero && (float) $v == 0.0)) {
                throw new \InvalidArgumentException("{$what} is not a valid price ('{$v}').");
            }

            return (string) BigDecimal::of($v)->toScale(2, RoundingMode::HALF_UP);
        };
        $list = function ($v) {
            if (is_string($v)) {
                $v = preg_split('/\s*\|\s*|\R/u', $v);
            }

            return array_values(array_filter(array_map(fn ($x) => is_scalar($x) ? trim(strip_tags((string) $x)) : '', (array) $v), fn ($x) => $x !== ''));
        };
        $date = function ($v, string $what) {
            if ($v === null || $v === '') {
                return null;
            }
            if (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
                throw new \InvalidArgumentException("{$what} must be a date like 2026-12-31.");
            }

            return $v;
        };

        $ref = $text($get('ref') ?? $get('supplier_package_ref'), 191);
        $name = $text($get('name'));
        if (! $ref) {
            throw new \InvalidArgumentException('Missing ref (the supplier\'s package id or code).');
        }
        if (! $name) {
            throw new \InvalidArgumentException("Package {$ref}: missing name.");
        }
        $price = $money($get('price') ?? $get('source_price') ?? $get('adult_sharing'), "Package {$ref}: price");
        if ($price === null) {
            throw new \InvalidArgumentException("Package {$ref}: missing price (supplier price per adult, twin sharing).");
        }
        $nights = $get('duration_nights', $get('nights'));
        $days = $get('duration_days', $get('days'));
        if (! is_numeric($nights) || (int) $nights < 0 || ! is_numeric($days) || (int) $days < 1) {
            throw new \InvalidArgumentException("Package {$ref}: duration_nights / duration_days missing or invalid.");
        }
        $currency = strtoupper((string) ($get('currency') ?: 'INR'));
        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new \InvalidArgumentException("Package {$ref}: currency must be a 3-letter code.");
        }
        $country = $get('destination_country') ? strtoupper(trim((string) $get('destination_country'))) : null;
        if ($country !== null && ! preg_match('/^[A-Z]{2}$/', $country)) {
            throw new \InvalidArgumentException("Package {$ref}: destination_country must be a 2-letter ISO code (e.g. MY, FI).");
        }
        $scope = strtolower((string) ($get('booking_scope') ?: ($country === 'IN' ? 'domestic' : 'international')));
        if (! in_array($scope, [HolidayPackage::SCOPE_DOMESTIC, HolidayPackage::SCOPE_INTERNATIONAL], true)) {
            throw new \InvalidArgumentException("Package {$ref}: booking_scope must be domestic or international.");
        }
        $type = strtolower((string) ($get('package_type') ?: 'tour'));
        if (! in_array($type, [HolidayPackage::TYPE_TOUR, HolidayPackage::TYPE_ACTIVITY], true)) {
            throw new \InvalidArgumentException("Package {$ref}: package_type must be tour or activity.");
        }
        $status = $get('status') ? strtolower((string) $get('status')) : null;
        if ($status !== null && ! in_array($status, [HolidayPackage::STATUS_DRAFT, HolidayPackage::STATUS_ACTIVE, HolidayPackage::STATUS_PAUSED, HolidayPackage::STATUS_EXPIRED], true)) {
            throw new \InvalidArgumentException("Package {$ref}: status must be draft, active, paused or expired.");
        }

        $tiers = ['adult_sharing' => $price];
        $labels = [];
        foreach ((array) $get('tiers', []) as $occ => $tier) {
            if (! in_array($occ, self::OCCUPANCY_KEYS, true)) {
                throw new \InvalidArgumentException("Package {$ref}: unknown occupancy '{$occ}'.");
            }
            $net = is_array($tier) ? ($tier['price'] ?? null) : $tier;
            $tiers[$occ] = $money($net, "Package {$ref}: {$occ} price", $occ === 'infant');
            if (is_array($tier) && ! empty($tier['age_label'])) {
                $labels[$occ] = $text($tier['age_label'], 100);
            }
        }
        foreach (self::OCCUPANCY_KEYS as $occ) {
            if ($occ !== 'adult_sharing' && ($v = $get($occ)) !== null && $v !== '') {
                $tiers[$occ] = $money($v, "Package {$ref}: {$occ} price", $occ === 'infant');
            }
        }
        $tiers = array_filter($tiers, fn ($v) => $v !== null);
        $tiers['adult_sharing'] = $price;

        $nets = function (array $r, string $what) use ($money, $price) {
            $adult = $money($r['price'] ?? $r['adult_sharing'] ?? null, "{$what} price") ?? $price;

            return [
                'adult_sharing_net' => $adult,
                'adult_single_net' => $money($r['adult_single'] ?? null, "{$what} adult_single"),
                'child_with_bed_net' => $money($r['child_with_bed'] ?? null, "{$what} child_with_bed"),
                'child_without_bed_net' => $money($r['child_without_bed'] ?? null, "{$what} child_without_bed"),
                'infant_net' => $money($r['infant'] ?? null, "{$what} infant", true),
            ];
        };
        $departures = [];
        foreach ((array) $get('departures', []) as $j => $d) {
            $d = is_array($d) ? $d : ['date' => $d];
            $when = $date($d['date'] ?? null, "Package {$ref}: departure ".($j + 1)." date");
            if (! $when) {
                throw new \InvalidArgumentException("Package {$ref}: departure ".($j + 1).' has no date.');
            }
            $departures[] = ['date' => $when, 'label' => $text($d['label'] ?? null, 120), 'seats' => isset($d['seats']) && is_numeric($d['seats']) ? max(0, (int) $d['seats']) : null,
                'nets' => $nets($d, "Package {$ref}: departure {$when}")];
        }
        $rates = [];
        foreach ((array) $get('rates', []) as $j => $r) {
            $from = $date($r['from'] ?? null, "Package {$ref}: rate ".($j + 1).' from');
            $to = $date($r['to'] ?? null, "Package {$ref}: rate ".($j + 1).' to');
            if (! $from || ! $to || $to < $from) {
                throw new \InvalidArgumentException("Package {$ref}: rate ".($j + 1).' needs from and to dates, with to on or after from.');
            }
            $rates[] = ['from' => $from, 'to' => $to, 'label' => $text($r['label'] ?? null, 120), 'nets' => $nets($r, "Package {$ref}: rate {$from}")];
        }

        $itinerary = [];
        foreach (array_values((array) $get('itinerary', [])) as $j => $d) {
            $title = $text(is_array($d) ? ($d['title'] ?? null) : $d, 255);
            if (! $title) {
                continue;
            }
            $itinerary[] = ['day' => (int) (is_array($d) && ! empty($d['day']) ? $d['day'] : $j + 1), 'title' => $title,
                'description' => is_array($d) && isset($d['description']) ? trim(strip_tags((string) $d['description'])) : null];
        }
        if (count(array_unique(array_column($itinerary, 'day'))) !== count($itinerary)) {
            throw new \InvalidArgumentException("Package {$ref}: two itinerary entries share a day number.");
        }

        $images = array_values(array_filter($list($get('images', [])), fn ($u) => (bool) preg_match('~^https://~i', $u) && mb_strlen($u) <= 500));

        $validFrom = $date($get('valid_from'), "Package {$ref}: valid_from");
        $validTo = $date($get('valid_to'), "Package {$ref}: valid_to");
        if ($validFrom && $validTo && $validTo < $validFrom) {
            throw new \InvalidArgumentException("Package {$ref}: valid_to is before valid_from.");
        }
        $bookFrom = $date($get('book_from'), "Package {$ref}: book_from");
        $bookUntil = $date($get('book_until'), "Package {$ref}: book_until");
        if ($bookFrom && $bookUntil && $bookUntil < $bookFrom) {
            throw new \InvalidArgumentException("Package {$ref}: book_until is before book_from.");
        }
        $cutoff = $get('booking_cutoff_days');
        if ($cutoff !== null && $cutoff !== '' && (! is_numeric($cutoff) || (int) $cutoff < 0 || (int) $cutoff > 365)) {
            throw new \InvalidArgumentException("Package {$ref}: booking_cutoff_days must be 0 to 365.");
        }
        $sourceUrl = $text($get('source_url'), 500);
        if ($sourceUrl && ! preg_match('~^https?://~i', $sourceUrl)) {
            $sourceUrl = null;
        }

        return [
            'ref' => $ref,
            'name' => $name,
            'slug' => $get('slug') ? Str::slug((string) $get('slug')) : null,
            'price' => $price,
            'currency' => $currency,
            'tiers' => $tiers,
            'tier_labels' => $labels,
            'departures' => $departures,
            'rates' => $rates,
            'package_type' => $type,
            'booking_scope' => $scope,
            'category' => $text($get('category'), self::CATEGORY_LIMIT),
            'destination_country' => $country,
            'destination_city' => $text($get('destination_city')),
            'route_summary' => $text($get('route_summary'), 255),
            'duration_nights' => (int) $nights,
            'duration_days' => (int) $days,
            'max_pax_label' => $text($get('max_pax_label'), 100),
            'hotel_category' => $text($get('hotel_category'), 100),
            'is_fixed_departure' => filter_var($get('is_fixed_departure', $departures !== []), FILTER_VALIDATE_BOOLEAN),
            'valid_from' => $validFrom,
            'valid_to' => $validTo,
            'book_from' => $bookFrom,
            'book_until' => $bookUntil,
            'booking_cutoff_days' => $cutoff === null || $cutoff === '' ? null : (int) $cutoff,
            'inclusions' => $list($get('inclusions', [])),
            'exclusions' => $list($get('exclusions', [])),
            'terms' => $list($get('terms', [])),
            'itinerary' => $itinerary,
            'images' => $images,
            'images_licensed' => filter_var($get('images_licensed', false), FILTER_VALIDATE_BOOLEAN),
            'source_url' => $sourceUrl,
            'status' => $status,
        ];
    }
}
