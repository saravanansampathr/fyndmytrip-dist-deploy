<?php

namespace App\Http\Controllers\Api;

use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Holiday\Models\HolidayPackageItineraryDay;
use App\Domains\Holiday\Models\HolidayPackageMedia;
use App\Domains\Holiday\Models\HolidayPackagePriceChange;
use App\Domains\Holiday\Models\HolidayPackagePriceTier;
use App\Domains\Holiday\Models\HolidayPackageRate;
use App\Http\Controllers\Concerns\FiltersByDateRangePreset;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The Holiday Management (DMC) admin CRM screen: staff/partner admins
 * manage the package catalog (name, itinerary, inclusions/exclusions,
 * pricing). Mirrors CashbackRuleController/PaymentMethodRouteController's
 * tenant-scoping pattern exactly — non-platform-staff only ever manage
 * their own tenant's packages, platform staff can also curate the
 * platform-wide (tenant_id NULL) shared catalog every tenant sells from.
 */
class HolidayPackageController extends Controller
{
    use FiltersByDateRangePreset;

    public function index(Request $request)
    {
        $user = $request->user();
        if (! $request->filled('q') && $request->filled('search')) {
            $request->query->set('q', $request->query('search'));
        }

        $dateFilterActive = $request->filled('range') || $request->filled('from') || $request->filled('to');
        [$from, $to] = $dateFilterActive ? $this->resolveDateRangePreset($request) : [null, null];

        $packages = HolidayPackage::query()
            ->when(! $user->isPlatformStaff(), fn ($q) => $q->where('tenant_id', $user->tenant_id))
            ->when($request->filled('status') && $request->query('status') !== 'all', fn ($q) => $q->whereIn('status', explode(',', (string) $request->string('status'))))
            ->when($dateFilterActive, fn ($q) => $q->whereBetween('created_at', [$from, $to]))
            ->when($request->filled('q'), function ($q) use ($request) {
                $term = '%'.$request->string('q').'%';
                $q->where(function ($sub) use ($term) {
                    $sub->where('name', 'like', $term)
                        ->orWhere('destination_city', 'like', $term)
                        ->orWhere('destination_country', 'like', $term)
                        ->orWhere('route_summary', 'like', $term);
                });
            })
            ->withCount('itineraryDays')
            ->orderByDesc('created_at')
            ->paginate(max(1, min($request->integer('per_page', 25), 500)));

        return response()->json($packages);
    }

    public function show(Request $request, HolidayPackage $holidayPackage)
    {
        $this->authorizeAccess($request->user(), $holidayPackage);

        $holidayPackage->load(['itineraryDays', 'priceTiers', 'media', 'rates']);

        return response()->json(['data' => $holidayPackage]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $data = $this->validated($request, $user);

        $package = DB::transaction(function () use ($data, $request) {
            $package = HolidayPackage::query()->create($data['package']);
            $this->syncItineraryDays($package, $data['itinerary_days']);
            $this->syncPriceTiers($package, $data['price_tiers']);
            $this->syncRates($package, $data['rates']);
            $this->syncMedia($package, $data['media']);
            HolidayPackagePriceChange::log($package->id, 'base', 'Package created at '.$package->currency.' '.$package->net_price.' net + '.$package->markup_percent.'%', null, $this->basePrice($package));

            return $package;
        });

        return response()->json(['data' => $package->load(['itineraryDays', 'priceTiers', 'media', 'rates'])], 201);
    }

    public function update(Request $request, HolidayPackage $holidayPackage)
    {
        $user = $request->user();
        $this->authorizeAccess($user, $holidayPackage);

        $data = $this->validated($request, $user, $holidayPackage);

        DB::transaction(function () use ($data, $holidayPackage) {
            $before = $this->basePrice($holidayPackage);
            $holidayPackage->update($data['package']);
            $after = $this->basePrice($holidayPackage->fresh());
            if ($before !== $after) {
                HolidayPackagePriceChange::log($holidayPackage->id, 'base', $this->changeLabel('Base price', $before, $after), $before, $after);
            }

            if ($data['itinerary_days'] !== null) {
                $this->syncItineraryDays($holidayPackage, $data['itinerary_days']);
            }

            if ($data['price_tiers'] !== null) {
                $this->syncPriceTiers($holidayPackage, $data['price_tiers']);
            }

            if ($data['rates'] !== null) {
                $this->syncRates($holidayPackage, $data['rates']);
            }

            if ($data['media'] !== null) {
                $this->syncMedia($holidayPackage, $data['media']);
            }
        });

        return response()->json(['data' => $holidayPackage->fresh(['itineraryDays', 'priceTiers', 'media', 'rates'])]);
    }

    public function destroy(Request $request, HolidayPackage $holidayPackage)
    {
        $this->authorizeAccess($request->user(), $holidayPackage);

        $holidayPackage->delete();

        return response()->json(null, 204);
    }

    protected function authorizeAccess($user, HolidayPackage $package): void
    {
        if ($user->isPlatformStaff()) {
            return;
        }

        abort_if($package->tenant_id !== $user->tenant_id, 403, 'You cannot manage another tenant\'s package.');
    }

    protected function syncItineraryDays(HolidayPackage $package, ?array $days): void
    {
        if ($days === null) {
            return;
        }

        $package->itineraryDays()->delete();

        foreach ($days as $day) {
            $package->itineraryDays()->create($day);
        }
    }

    protected function syncPriceTiers(HolidayPackage $package, ?array $tiers): void
    {
        if ($tiers === null) {
            return;
        }

        $before = $package->priceTiers()->get()->mapWithKeys(fn ($t) => [$t->occupancy_type => (string) $t->net_price])->sort()->all();
        $package->priceTiers()->delete();

        foreach ($tiers as $tier) {
            if (empty($tier['sell_price']) && ! empty($tier['net_price'])) {
                $tier['sell_price'] = HolidayPackage::priceWithMarkup(
                    $tier['net_price'],
                    $tier['markup_percent'] ?? $package->markup_percent
                );
            }

            $package->priceTiers()->create($tier);
        }

        $after = $package->priceTiers()->get()->mapWithKeys(fn ($t) => [$t->occupancy_type => (string) $t->net_price])->sort()->all();
        if ($before != $after) {
            HolidayPackagePriceChange::log($package->id, 'tiers', 'Occupancy prices (net) changed', $before ?: null, $after ?: null);
        }
    }

    /**
     * Month / season / departure rates: rows with an id are updated, rows
     * without one added, missing ones removed — each change goes to the
     * package's price history.
     */
    protected function syncRates(HolidayPackage $package, ?array $rates): void
    {
        if ($rates === null) {
            return;
        }

        $existing = $package->rates()->get()->keyBy('id');
        $keep = [];
        foreach ($rates as $row) {
            $row = $this->normaliseRate($row);
            $id = $row['id'] ?? null;
            unset($row['id']);
            if ($id && $existing->has($id)) {
                $rate = $existing[$id];
                $before = $this->rateValues($rate);
                $rate->update($row);
                $after = $this->rateValues($rate->fresh());
                if ($before != $after) {
                    HolidayPackagePriceChange::log($package->id, 'rate', 'Rate changed: '.$rate->describe(), $before, $after);
                }
                $keep[] = $id;
            } else {
                $rate = $package->rates()->create($row);
                HolidayPackagePriceChange::log($package->id, 'rate', 'Rate added: '.$rate->describe(), null, $this->rateValues($rate));
                $keep[] = $rate->id;
            }
        }
        foreach ($existing as $id => $rate) {
            if (! in_array($id, $keep, true)) {
                HolidayPackagePriceChange::log($package->id, 'rate', 'Rate removed: '.$rate->describe(), $this->rateValues($rate), null);
                $rate->delete();
            }
        }
    }

    protected function normaliseRate(array $row): array
    {
        $type = $row['rate_type'];
        if ($type === HolidayPackageRate::TYPE_MONTH) {
            $row['start_date'] = $row['end_date'] = null;
        } elseif ($type === HolidayPackageRate::TYPE_DEPARTURE) {
            $row['end_date'] = $row['start_date'];
            $row['month'] = $row['year'] = null;
        } else {
            $row['month'] = $row['year'] = null;
        }
        if ($type !== HolidayPackageRate::TYPE_DEPARTURE) {
            $row['seats'] = null;
        }
        foreach (['adult_single_net', 'child_with_bed_net', 'child_without_bed_net', 'infant_net', 'markup_percent', 'label', 'seats', 'year'] as $k) {
            if (array_key_exists($k, $row) && $row[$k] === '') {
                $row[$k] = null;
            }
        }

        return $row;
    }

    protected function rateValues(HolidayPackageRate $rate): array
    {
        return array_filter([
            'when' => $rate->describe(),
            'adult_sharing_net' => (string) $rate->adult_sharing_net,
            'adult_single_net' => $rate->adult_single_net !== null ? (string) $rate->adult_single_net : null,
            'child_with_bed_net' => $rate->child_with_bed_net !== null ? (string) $rate->child_with_bed_net : null,
            'child_without_bed_net' => $rate->child_without_bed_net !== null ? (string) $rate->child_without_bed_net : null,
            'infant_net' => $rate->infant_net !== null ? (string) $rate->infant_net : null,
            'markup_percent' => $rate->markup_percent !== null ? (string) $rate->markup_percent : null,
            'seats' => $rate->seats,
            'stop_sale' => $rate->stop_sale ? 'yes' : null,
            'active' => $rate->is_active ? null : 'no',
        ], fn ($v) => $v !== null);
    }

    protected function basePrice(HolidayPackage $p): array
    {
        return ['net_price' => (string) $p->net_price, 'markup_percent' => (string) $p->markup_percent, 'sell_price' => (string) $p->sell_price, 'pricing_mode' => (string) $p->pricing_mode];
    }

    protected function changeLabel(string $what, array $before, array $after): string
    {
        $parts = [];
        foreach ($after as $k => $v) {
            if (($before[$k] ?? null) !== $v) {
                $parts[] = str_replace('_', ' ', $k).' '.($before[$k] ?? '–').' → '.$v;
            }
        }

        return $what.': '.implode(', ', $parts);
    }

    /** GET /holiday-packages/{id}/price-history */
    public function priceHistory(Request $request, HolidayPackage $holidayPackage)
    {
        $this->authorizeAccess($request->user(), $holidayPackage);

        return response()->json(['data' => $holidayPackage->priceChanges()->with('user:id,name')->limit(200)->get()]);
    }

    /**
     * POST /holiday-packages/{id}/adjust-prices — "prices change from time
     * to time": raise or lower the base price, occupancy prices and/or every
     * rate (optionally only rates from a date) by a percentage or amount.
     */
    public function adjustPrices(Request $request, HolidayPackage $holidayPackage)
    {
        $this->authorizeAccess($request->user(), $holidayPackage);
        $data = $request->validate([
            'mode' => ['required', 'in:percent,amount'],
            'value' => ['required', 'numeric', 'between:-100000,100000'],
            'apply_to' => ['required', 'in:all,base,rates'],
            'from_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $adj = function ($v) use ($data) {
            if ($v === null) {
                return null;
            }
            $n = $data['mode'] === 'percent' ? (float) $v * (1 + $data['value'] / 100) : (float) $v + (float) $data['value'];

            return number_format(max(1, round($n, 2)), 2, '.', '');
        };

        DB::transaction(function () use ($holidayPackage, $data, $adj) {
            $what = $data['mode'] === 'percent' ? ($data['value'] > 0 ? '+' : '').$data['value'].'%' : ($data['value'] > 0 ? '+' : '').$data['value'];
            if ($data['apply_to'] !== 'rates') {
                $before = $this->basePrice($holidayPackage);
                $net = $adj($holidayPackage->net_price);
                $holidayPackage->update(['net_price' => $net, 'sell_price' => HolidayPackage::priceWithMarkup($net, $holidayPackage->markup_percent)]);
                foreach ($holidayPackage->priceTiers as $tier) {
                    $tierNet = $adj($tier->net_price);
                    $tier->update(['net_price' => $tierNet, 'sell_price' => HolidayPackage::priceWithMarkup($tierNet, $tier->markup_percent ?? $holidayPackage->markup_percent)]);
                }
                HolidayPackagePriceChange::log($holidayPackage->id, 'adjust', "Base and occupancy prices adjusted {$what}", $before, $this->basePrice($holidayPackage->fresh()));
            }
            if ($data['apply_to'] !== 'base') {
                $count = 0;
                foreach ($holidayPackage->rates()->get() as $rate) {
                    $from = $data['from_date'] ?? null;
                    if ($from && $rate->rate_type !== HolidayPackageRate::TYPE_MONTH && ($rate->end_date ?? $rate->start_date)?->toDateString() < $from) {
                        continue;
                    }
                    $upd = [];
                    foreach (HolidayPackageRate::NET_COLUMNS as $col) {
                        $upd[$col] = $adj($rate->{$col});
                    }
                    $rate->update($upd);
                    $count++;
                }
                HolidayPackagePriceChange::log($holidayPackage->id, 'adjust', "{$count} rates adjusted {$what}".(! empty($data['from_date']) ? " from {$data['from_date']}" : ''), null, ['rates' => $count]);
            }
        });

        return response()->json(['data' => $holidayPackage->fresh(['priceTiers', 'rates'])]);
    }

    protected function syncMedia(HolidayPackage $package, ?array $media): void
    {
        if ($media === null) {
            return;
        }

        $package->media()->delete();

        foreach ($media as $index => $item) {
            $package->media()->create([
                'media_type' => $item['media_type'] ?? HolidayPackageMedia::TYPE_IMAGE,
                'url' => $item['url'],
                'caption' => $item['caption'] ?? null,
                'sort_order' => $item['sort_order'] ?? $index,
            ]);
        }
    }

    protected function validated(Request $request, $user, ?HolidayPackage $existing = null): array
    {
        $data = $request->validate([
            'tenant_id' => ['nullable', 'integer', 'exists:tenants,id'],
            'share_on_platform_site' => ['nullable', 'boolean'],
            'share_with_network' => ['nullable', 'boolean'],
            'supplier_code' => ['nullable', 'in:'.implode(',', HolidayPackage::SUPPLIERS)],
            'supplier_package_ref' => ['nullable', 'string', 'max:191'],
            'slug' => ['nullable', 'string', 'max:191', 'unique:holiday_packages,slug'.($existing ? ','.$existing->id : '')],
            'name' => ['required', 'string', 'max:191'],
            'package_type' => ['required', 'in:'.HolidayPackage::TYPE_TOUR.','.HolidayPackage::TYPE_ACTIVITY],
            'booking_scope' => ['required', 'in:'.HolidayPackage::SCOPE_DOMESTIC.','.HolidayPackage::SCOPE_INTERNATIONAL],
            'category' => ['nullable', 'string', 'max:100'],
            'destination_country' => ['nullable', 'string', 'size:2'],
            'destination_city' => ['nullable', 'string', 'max:191'],
            'route_summary' => ['nullable', 'string', 'max:255'],
            'duration_nights' => ['required', 'integer', 'min:0'],
            'duration_days' => ['required', 'integer', 'min:1'],
            'max_pax_label' => ['nullable', 'string', 'max:100'],
            'hotel_category' => ['nullable', 'string', 'max:100'],
            'is_fixed_departure' => ['nullable', 'boolean'],
            'valid_from' => ['nullable', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'book_from' => ['nullable', 'date'],
            'book_until' => ['nullable', 'date', 'after_or_equal:book_from'],
            'booking_cutoff_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'cover_image_url' => ['nullable', 'string', 'max:500'],
            'net_price' => ['required', 'numeric', 'gt:0'],
            'markup_percent' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3'],
            'inclusions' => ['nullable', 'array'],
            'exclusions' => ['nullable', 'array'],
            'terms' => ['nullable', 'array'],
            'status' => ['nullable', 'in:'.implode(',', [
                HolidayPackage::STATUS_DRAFT, HolidayPackage::STATUS_ACTIVE,
                HolidayPackage::STATUS_PAUSED, HolidayPackage::STATUS_EXPIRED,
            ])],
            'itinerary_days' => ['nullable', 'array'],
            'itinerary_days.*.day_number' => ['required_with:itinerary_days', 'integer', 'min:1'],
            'itinerary_days.*.title' => ['required_with:itinerary_days', 'string', 'max:255'],
            'itinerary_days.*.description' => ['nullable', 'string'],
            'price_tiers' => ['nullable', 'array'],
            'price_tiers.*.occupancy_type' => ['required_with:price_tiers', 'in:adult_sharing,adult_single,child_with_bed,child_without_bed,infant'],
            'price_tiers.*.age_label' => ['nullable', 'string', 'max:100'],
            'price_tiers.*.net_price' => ['required_with:price_tiers', 'numeric', 'gt:0'],
            'price_tiers.*.markup_percent' => ['nullable', 'numeric', 'min:0'],
            'price_tiers.*.currency' => ['nullable', 'string', 'size:3'],
            'pricing_mode' => ['nullable', 'in:'.implode(',', HolidayPackage::PRICING_MODES)],
            'rates' => ['nullable', 'array', 'max:400'],
            'rates.*.id' => ['nullable', 'integer'],
            'rates.*.rate_type' => ['required_with:rates', 'in:'.implode(',', HolidayPackageRate::TYPES)],
            'rates.*.label' => ['nullable', 'string', 'max:120'],
            'rates.*.month' => ['nullable', 'required_if:rates.*.rate_type,month', 'integer', 'between:1,12'],
            'rates.*.year' => ['nullable', 'integer', 'between:2020,2100'],
            'rates.*.start_date' => ['nullable', 'required_if:rates.*.rate_type,season,departure', 'date_format:Y-m-d'],
            'rates.*.end_date' => ['nullable', 'required_if:rates.*.rate_type,season', 'date_format:Y-m-d'],
            'rates.*.adult_sharing_net' => ['required_with:rates', 'numeric', 'gt:0'],
            'rates.*.adult_single_net' => ['nullable', 'numeric', 'gt:0'],
            'rates.*.child_with_bed_net' => ['nullable', 'numeric', 'gt:0'],
            'rates.*.child_without_bed_net' => ['nullable', 'numeric', 'gt:0'],
            'rates.*.infant_net' => ['nullable', 'numeric', 'min:0'],
            'rates.*.markup_percent' => ['nullable', 'numeric', 'min:0', 'max:500'],
            'rates.*.seats' => ['nullable', 'integer', 'min:0'],
            'rates.*.stop_sale' => ['nullable', 'boolean'],
            'rates.*.is_active' => ['nullable', 'boolean'],
            'media' => ['nullable', 'array'],
            'media.*.media_type' => ['required_with:media', 'in:'.HolidayPackageMedia::TYPE_IMAGE.','.HolidayPackageMedia::TYPE_VIDEO],
            'media.*.url' => ['required_with:media', 'string', 'max:500'],
            'media.*.caption' => ['nullable', 'string', 'max:255'],
            'media.*.sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        if (! $user->isPlatformStaff()) {
            $data['tenant_id'] = $user->tenant_id;
        } elseif (! array_key_exists('tenant_id', $data)) {
            $data['tenant_id'] = $existing->tenant_id ?? null;
        }

        if (! empty($data['net_price']) && empty($data['sell_price'] ?? null)) {
            $data['sell_price'] = HolidayPackage::priceWithMarkup(
                $data['net_price'],
                $data['markup_percent'] ?? ($existing->markup_percent ?? HolidayPackage::DEFAULT_MARKUP_PERCENT)
            );
        }

        $itineraryDays = $data['itinerary_days'] ?? null;
        $priceTiers = $data['price_tiers'] ?? null;
        $media = $data['media'] ?? null;
        $rates = $data['rates'] ?? null;
        foreach ($rates ?? [] as $i => $r) {
            if (($r['rate_type'] ?? '') === HolidayPackageRate::TYPE_SEASON && ! empty($r['start_date']) && ! empty($r['end_date']) && $r['end_date'] < $r['start_date']) {
                throw \Illuminate\Validation\ValidationException::withMessages(["rates.{$i}.end_date" => 'A season must end on or after its start date.']);
            }
        }
        unset($data['itinerary_days'], $data['price_tiers'], $data['media'], $data['rates']);

        return [
            'package' => $data,
            'itinerary_days' => $itineraryDays,
            'price_tiers' => $priceTiers,
            'media' => $media,
            'rates' => $rates,
        ];
    }
}
