<?php

namespace App\Http\Controllers\Api;

use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Holiday\Models\HolidayPackagePriceTier;
use App\Domains\Holiday\Models\HolidayPackageRate;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Seasonal pricing for holiday packages (Admin → Holiday pricing): a
 * package is either one fixed price, or priced by season — a price per
 * month plus date ranges (festivals, peak weeks) that override the month.
 */
class HolidayRatesController extends Controller
{
    public function show(Request $request, HolidayPackage $holidayPackage)
    {
        $this->authorizeAccess($request->user(), $holidayPackage);

        return response()->json(['data' => $this->present($holidayPackage)]);
    }

    public function update(Request $request, HolidayPackage $holidayPackage)
    {
        $this->authorizeAccess($request->user(), $holidayPackage);
        $occ = implode(',', array_keys(HolidayPackage::OCCUPANCY_FALLBACK_FACTORS));
        $data = $request->validate([
            'pricing_mode' => ['required', 'in:fixed,seasonal'],
            'rates' => ['present', 'array', 'max:60'],
            'rates.*.label' => ['required', 'string', 'max:120'],
            'rates.*.rate_type' => ['required', 'in:month,dates'],
            'rates.*.months' => ['required_if:rates.*.rate_type,month', 'nullable', 'array'],
            'rates.*.months.*' => ['integer', 'between:1,12'],
            'rates.*.date_from' => ['required_if:rates.*.rate_type,dates', 'nullable', 'date_format:Y-m-d'],
            'rates.*.date_to' => ['required_if:rates.*.rate_type,dates', 'nullable', 'date_format:Y-m-d'],
            'rates.*.adjustment' => ['required', 'in:price,percent,amount'],
            'rates.*.adjustment_value' => ['nullable', 'numeric', 'between:-1000000,1000000'],
            'rates.*.prices' => ['nullable', 'array'],
            'rates.*.prices.*' => ['nullable', 'numeric', 'min:0'],
            'rates.*.is_active' => ['boolean'],
        ]);

        foreach ($data['rates'] as $i => $r) {
            if ($r['rate_type'] === 'dates' && $r['date_to'] < $r['date_from']) {
                throw ValidationException::withMessages(["rates.$i.date_to" => 'The end date must be on or after the start date.']);
            }
            if ($r['adjustment'] === 'price') {
                $prices = array_filter((array) ($r['prices'] ?? []), fn ($v) => $v !== null && $v !== '');
                if (! isset($prices[HolidayPackagePriceTier::OCC_ADULT_SHARING])) {
                    throw ValidationException::withMessages(["rates.$i.prices" => 'Enter at least the adult (sharing) price for "'.$r['label'].'".']);
                }
                if (array_diff(array_keys($prices), explode(',', $occ))) {
                    throw ValidationException::withMessages(["rates.$i.prices" => 'Unknown traveller type in prices.']);
                }
            }
            if ($r['adjustment'] === 'percent' && (float) ($r['adjustment_value'] ?? 0) <= -100) {
                throw ValidationException::withMessages(["rates.$i.adjustment_value" => 'A discount must be less than 100%.']);
            }
        }

        DB::transaction(function () use ($holidayPackage, $data) {
            $holidayPackage->forceFill(['pricing_mode' => $data['pricing_mode']])->save();
            $holidayPackage->rates()->delete();
            foreach (array_values($data['rates']) as $i => $r) {
                $holidayPackage->rates()->create([
                    'label' => $r['label'],
                    'rate_type' => $r['rate_type'],
                    'months' => $r['rate_type'] === 'month' ? array_values(array_unique(array_map('intval', $r['months'] ?? []))) : null,
                    'date_from' => $r['rate_type'] === 'dates' ? $r['date_from'] : null,
                    'date_to' => $r['rate_type'] === 'dates' ? $r['date_to'] : null,
                    'adjustment' => $r['adjustment'],
                    'adjustment_value' => $r['adjustment'] === 'price' ? 0 : ($r['adjustment_value'] ?? 0),
                    'prices' => $r['adjustment'] === 'price' ? array_filter((array) ($r['prices'] ?? []), fn ($v) => $v !== null && $v !== '') : null,
                    'is_active' => $r['is_active'] ?? true,
                    'sort_order' => $i,
                ]);
            }
        });

        return response()->json(['data' => $this->present($holidayPackage->fresh())]);
    }

    protected function present(HolidayPackage $p): array
    {
        $p->load(['priceTiers', 'rates']);

        return [
            'package' => ['id' => $p->id, 'name' => $p->name, 'slug' => $p->slug, 'currency' => $p->currency,
                'net_price' => $p->net_price, 'sell_price' => $p->sell_price, 'markup_percent' => $p->markup_percent,
                'destination' => trim(($p->destination_city ?? '').', '.($p->destination_country ?? ''), ', ')],
            'pricing_mode' => $p->pricing_mode ?? HolidayPackage::PRICING_FIXED,
            'tiers' => collect(array_keys(HolidayPackage::OCCUPANCY_FALLBACK_FACTORS))->map(fn ($o) => ['occupancy_type' => $o] + $p->priceForOccupancy($o))->values(),
            'rates' => $p->rates->map(fn (HolidayPackageRate $r) => [
                'id' => $r->id, 'label' => $r->label, 'rate_type' => $r->rate_type, 'months' => $r->months,
                'date_from' => $r->date_from?->toDateString(), 'date_to' => $r->date_to?->toDateString(),
                'adjustment' => $r->adjustment, 'adjustment_value' => $r->adjustment_value, 'prices' => $r->prices, 'is_active' => $r->is_active,
            ])->values(),
            'calendar' => $p->priceCalendar(12),
        ];
    }

    protected function authorizeAccess($user, HolidayPackage $package): void
    {
        abort_unless($user->isPlatformStaff() || $user->role === \App\Models\User::ROLE_PARTNER_ADMIN, 403, 'Only admins can change package prices.');
        if (! $user->isPlatformStaff()) {
            abort_if($package->tenant_id !== $user->tenant_id, 403, 'You cannot manage another account\'s package.');
        }
    }
}
