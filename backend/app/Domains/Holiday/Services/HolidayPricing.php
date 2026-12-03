<?php

namespace App\Domains\Holiday\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Holiday\Models\HolidayPackagePriceTier;
use App\Domains\Holiday\Models\HolidayPackageRate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Price of a holiday package for a travel date. A package is priced in one
 * of four ways (pricing_mode), all from the same rate table:
 *
 *  - fixed:      one price all year (base price + occupancy tiers),
 *  - monthly:    month-wise rates,
 *  - seasonal:   date-range rates (seasons, or a new tariff from a date),
 *  - departures: fixed departure dates only, each with its own price and seats.
 *
 * Any mode may also carry rates of the other types; the most specific rate
 * covering the date wins: departure > narrowest season > month (one year
 * beats every year) > base price. "departures" packages can only be booked
 * on a listed departure date; stop_sale closes a date in every mode.
 */
class HolidayPricing
{
    public const OCCUPANCIES = [
        HolidayPackagePriceTier::OCC_ADULT_SHARING,
        HolidayPackagePriceTier::OCC_ADULT_SINGLE,
        HolidayPackagePriceTier::OCC_CHILD_WITH_BED,
        HolidayPackagePriceTier::OCC_CHILD_WITHOUT_BED,
        HolidayPackagePriceTier::OCC_INFANT,
    ];

    public const ACTIVE_STATUSES = [Booking::STATUS_HELD, Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED];

    /** @return Collection<int, HolidayPackageRate> */
    public function rates(HolidayPackage $package): Collection
    {
        return ($package->relationLoaded('rates') ? $package->rates : $package->rates()->get())
            ->where('is_active', true)->values();
    }

    public function rateFor(HolidayPackage $package, CarbonInterface|string|null $date): ?HolidayPackageRate
    {
        if (! $date) {
            return null;
        }
        $date = $date instanceof CarbonInterface ? $date : Carbon::parse($date);
        $covering = $this->rates($package)->filter(fn (HolidayPackageRate $r) => $r->covers($date));

        return $covering->where('rate_type', HolidayPackageRate::TYPE_DEPARTURE)->sortByDesc('id')->first()
            ?? $covering->where('rate_type', HolidayPackageRate::TYPE_SEASON)
                ->sortBy(fn ($r) => [$r->start_date->diffInDays($r->end_date), -$r->id])->first()
            ?? $covering->where('rate_type', HolidayPackageRate::TYPE_MONTH)
                ->sortBy(fn ($r) => [$r->year ? 0 : 1, -$r->id])->first();
    }

    /**
     * Per-person price of one occupancy on a date (base price when no rate
     * covers it, or no date given).
     *
     * @return array{occupancy_type: string, age_label: ?string, sell_price: string, net_price: string, derived: bool, rate_id: ?int, rate_label: ?string}
     */
    public function priceFor(HolidayPackage $package, string $occupancy, CarbonInterface|string|null $date = null): array
    {
        $rate = $this->rateFor($package, $date);
        if (! $rate) {
            return $package->priceForOccupancy($occupancy) + ['rate_id' => null, 'rate_label' => null];
        }

        $column = HolidayPackageRate::NET_COLUMNS[$occupancy] ?? 'adult_sharing_net';
        $derived = $rate->{$column} === null;
        $net = $derived
            ? BigDecimal::of((string) $rate->adult_sharing_net)
                ->multipliedBy(HolidayPackage::OCCUPANCY_FALLBACK_FACTORS[$occupancy] ?? '1')->toScale(2, RoundingMode::HALF_UP)
            : BigDecimal::of((string) $rate->{$column});
        $markup = $rate->markup_percent ?? $package->markup_percent ?? HolidayPackage::DEFAULT_MARKUP_PERCENT;
        $tiers = $package->relationLoaded('priceTiers') ? $package->priceTiers : $package->priceTiers()->get();

        return [
            'occupancy_type' => $occupancy,
            'age_label' => $tiers->firstWhere('occupancy_type', $occupancy)?->age_label ?? (HolidayPackage::OCCUPANCY_FALLBACK_AGE_LABELS[$occupancy] ?? null),
            'sell_price' => HolidayPackage::priceWithMarkup((string) $net, (string) $markup),
            'net_price' => (string) $net->toScale(2, RoundingMode::HALF_UP),
            'derived' => $derived,
            'rate_id' => $rate->id,
            'rate_label' => $rate->describe(),
        ];
    }

    /** Travellers already booked on a departure date (held, paid or ticketed). */
    public function seatsTaken(HolidayPackage $package, CarbonInterface|string $date): int
    {
        $day = ($date instanceof CarbonInterface ? $date : Carbon::parse($date))->toDateString();

        return (int) Booking::withoutGlobalScopes()
            ->where('module', Booking::MODULE_HOLIDAY)
            ->where('metadata->package_id', $package->id)
            ->whereDate('travel_date_start', $day)
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->sum('passenger_count');
    }

    /** Why a date cannot be booked for this many travellers, or null when it can. */
    public function unavailableReason(HolidayPackage $package, string $date, int $travellers): ?string
    {
        if ($reason = $this->windowReason($package, $date)) {
            return $reason;
        }
        $rate = $this->rateFor($package, $date);
        if ($rate && $rate->stop_sale) {
            return 'This package is not available on the chosen date. Please pick another date.';
        }
        if ($package->pricing_mode === HolidayPackage::PRICING_DEPARTURES) {
            if (! $rate || $rate->rate_type !== HolidayPackageRate::TYPE_DEPARTURE) {
                return 'This package runs on fixed departure dates only. Please pick one of the listed departures.';
            }
        }
        if ($rate && $rate->rate_type === HolidayPackageRate::TYPE_DEPARTURE && $rate->seats !== null) {
            $left = $rate->seats - $this->seatsTaken($package, $date);
            if ($travellers > $left) {
                return $left > 0 ? "Only {$left} seats are left on this departure." : 'This departure is sold out. Please pick another date.';
            }
        }

        return null;
    }

    /**
     * Booking window and travel period, as DMCs sell fixed departures:
     * book_from / book_until is when the package can be booked, valid_from /
     * valid_to when it can be travelled, and booking_cutoff_days closes a
     * travel date that many days before it. Null when the date can be booked today.
     */
    public function windowReason(HolidayPackage $package, string $date): ?string
    {
        $today = now()->startOfDay();
        $travel = Carbon::parse($date)->startOfDay();
        $fmt = fn (CarbonInterface $d) => $d->format('j M Y');
        if ($travel->lt($today)) {
            return 'This travel date has passed. Please pick a later date.';
        }
        if ($package->book_from && $today->lt($package->book_from->copy()->startOfDay())) {
            return 'Bookings for this package open on '.$fmt($package->book_from).'.';
        }
        if ($package->book_until && $today->gt($package->book_until->copy()->startOfDay())) {
            return 'Bookings for this package closed on '.$fmt($package->book_until).'.';
        }
        if ($package->valid_from && $travel->lt($package->valid_from->copy()->startOfDay())) {
            return 'This package can be travelled from '.$fmt($package->valid_from).'. Please pick a later date.';
        }
        if ($package->valid_to && $travel->gt($package->valid_to->copy()->startOfDay())) {
            return 'This package can be travelled until '.$fmt($package->valid_to).'. Please pick an earlier date.';
        }
        $cutoff = (int) ($package->booking_cutoff_days ?? 0);
        if ($cutoff > 0 && $today->copy()->addDays($cutoff)->gt($travel)) {
            return "Please book at least {$cutoff} days before travel. This date closed on ".$fmt($travel->copy()->subDays($cutoff)).'.';
        }

        return null;
    }

    /** Last day a travel date can be booked (cut-off and booking window). */
    public function bookBy(HolidayPackage $package, CarbonInterface $travel): ?string
    {
        $dates = array_filter([
            $package->booking_cutoff_days ? $travel->copy()->subDays((int) $package->booking_cutoff_days) : null,
            $package->book_until?->copy(),
        ]);
        if (! $dates) {
            return null;
        }

        return collect($dates)->sortBy(fn ($d) => $d->timestamp)->first()->toDateString();
    }

    /**
     * Upcoming departures (date, adult price, seats left) for the package page.
     *
     * @param  callable(string): string  $sell  turns a catalog price into the viewer's price
     */
    public function departures(HolidayPackage $package, callable $sell, int $limit = 60): array
    {
        $today = now()->startOfDay();

        return $this->rates($package)
            ->where('rate_type', HolidayPackageRate::TYPE_DEPARTURE)
            ->filter(fn ($r) => $r->start_date && $r->start_date->gte($today))
            ->sortBy('start_date')->take($limit)
            ->map(function (HolidayPackageRate $r) use ($package, $sell) {
                $left = $r->seats !== null ? max(0, $r->seats - $this->seatsTaken($package, $r->start_date)) : null;
                $closed = $this->windowReason($package, $r->start_date->toDateString());

                return [
                    'date' => $r->start_date->toDateString(),
                    'return_date' => $r->start_date->copy()->addDays(max(0, (int) $package->duration_days - 1))->toDateString(),
                    'label' => $r->label,
                    'price' => $sell($this->priceFor($package, HolidayPackagePriceTier::OCC_ADULT_SHARING, $r->start_date)['sell_price']),
                    'seats_left' => $left,
                    'book_by' => $this->bookBy($package, $r->start_date),
                    'available' => ! $r->stop_sale && ($left === null || $left > 0) && $closed === null,
                    'status' => $r->stop_sale || ($left !== null && $left <= 0) ? 'sold_out' : ($closed ? 'closed' : ($left !== null && $left <= 5 ? 'filling_fast' : 'available')),
                ];
            })->values()->all();
    }

    /**
     * Lowest adult (sharing) price for each of the next months, for the
     * "price by month" strip. A month counts every day once (sampled per day).
     *
     * @param  callable(string): string  $sell
     */
    public function calendar(HolidayPackage $package, callable $sell, int $months = 12): array
    {
        $out = [];
        $start = now()->startOfDay();
        $departuresOnly = $package->pricing_mode === HolidayPackage::PRICING_DEPARTURES;
        for ($m = 0; $m < $months; $m++) {
            $first = $start->copy()->startOfMonth()->addMonthsNoOverflow($m);
            $day = $m === 0 ? $start->copy() : $first->copy();
            $end = $first->copy()->endOfMonth();
            $low = null;
            $labels = [];
            for (; $day->lte($end); $day->addDay()) {
                $rate = $this->rateFor($package, $day);
                if (($rate && $rate->stop_sale) || ($departuresOnly && (! $rate || $rate->rate_type !== HolidayPackageRate::TYPE_DEPARTURE))) {
                    continue;
                }
                $price = (float) $this->priceFor($package, HolidayPackagePriceTier::OCC_ADULT_SHARING, $day)['sell_price'];
                $low = $low === null ? $price : min($low, $price);
                if ($rate?->label) {
                    $labels[$rate->label] = true;
                }
            }
            $out[] = [
                'month' => $first->format('Y-m'),
                'label' => $first->format('M Y'),
                'from_price' => $low === null ? null : $sell(number_format($low, 2, '.', '')),
                'notes' => array_keys($labels),
            ];
        }

        return $out;
    }

    /** Lowest adult price on any bookable day of the next 12 months ("starts from"). */
    public function fromPrice(HolidayPackage $package): string
    {
        $prices = collect($this->calendar($package, fn ($p) => $p))->pluck('from_price')->filter();

        return $prices->isEmpty() ? (string) $package->sell_price : number_format((float) $prices->min(), 2, '.', '');
    }
}
