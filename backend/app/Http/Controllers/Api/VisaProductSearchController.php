<?php

namespace App\Http\Controllers\Api;

use App\Domains\Visa\Models\VisaProduct;
use App\Domains\Visa\Services\VisaServiceFee;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * Customer-facing (in-portal) visa browsing — grouped by destination
 * country, matching the "select a country, see visa types/price/
 * processing time" pattern on reference visa sites.
 *
 * Guest-accessible — same "browse without login" convention as
 * HolidayPackageSearchController (see its scopeVisibleTo() docblock) and
 * Flights/Hotels/Buses/Cabs/Insurance/Cruises/Activities search: $user is
 * null for an anonymous visitor, who sees the platform-wide (no-tenant)
 * catalog only, same as a logged-in direct/no-tenant customer would.
 */
class VisaProductSearchController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        $products = VisaProduct::query()
            ->where('status', VisaProduct::STATUS_ACTIVE)
            ->where(fn ($q) => $user
                ? $q->whereNull('tenant_id')->orWhere('tenant_id', $user->tenant_id)
                : $q->whereNull('tenant_id'))
            ->when($request->filled('destination_country'), fn ($q) => $q->where('destination_country', strtoupper($request->string('destination_country'))))
            ->when($request->filled('q'), fn ($q) => $q->where('destination_country_name', 'like', '%'.$request->string('q').'%'))
            ->orderBy('destination_country_name')
            ->paginate($request->integer('per_page', 25));

        $products->getCollection()->each(fn (VisaProduct $p) => $this->priceForViewer($request, $p));

        if (! \App\Http\Resources\BookingResource::canSeeMargin($request)) {
            $products->getCollection()->each->makeHidden(['net_price', 'markup_percent', 'supplier_product_ref', 'service_fee']);
        }

        return response()->json($products);
    }

    /**
     * Public: our visa service charge rule, so a country with no visa listed yet can
     * still show "service charge + GST, plus the embassy fee" (config/visa.php).
     */
    public function serviceFees()
    {
        return response()->json(['data' => [
            'premium' => number_format((float) config('visa.service_fee.premium'), 2, '.', ''),
            'standard' => number_format((float) config('visa.service_fee.standard'), 2, '.', ''),
            'gst_percent' => number_format(VisaServiceFee::gstPercent(), 2, '.', ''),
            'premium_countries' => array_values((array) config('visa.premium_countries')),
            // The embassy's own visa fee per country, where it is known (CRM → Visa fees by country).
            'country_fees' => \App\Domains\Visa\Models\VisaCountryFee::query()
                ->whereIn('status', [\App\Domains\Visa\Models\VisaCountryFee::STATUS_FEE, \App\Domains\Visa\Models\VisaCountryFee::STATUS_FREE])
                ->get(['country_code', 'status', 'fee_inr', 'visa_label'])
                ->filter(fn ($f) => $f->knownFeeInr() !== null)
                ->mapWithKeys(fn ($f) => [$f->country_code => ['fee' => number_format($f->knownFeeInr(), 2, '.', ''), 'free' => $f->status === 'free', 'visa' => $f->visa_label]])
                ->all() ?: new \stdClass,
        ]]);
    }

    public function show(Request $request, VisaProduct $visaProduct)
    {
        $user = $request->user();

        abort_unless(
            $visaProduct->status === VisaProduct::STATUS_ACTIVE
                && ($visaProduct->tenant_id === null || $visaProduct->tenant_id === $user?->tenant_id),
            404
        );

        $this->priceForViewer($request, $visaProduct);

        if (! \App\Http\Resources\BookingResource::canSeeMargin($request)) {
            $visaProduct->makeHidden(['net_price', 'markup_percent', 'supplier_product_ref', 'service_fee']);
        }

        return response()->json(['data' => $visaProduct]);
    }

    /**
     * The price per applicant this viewer will actually pay: the catalogue
     * price plus the margin rules that apply to them, worked out exactly as
     * VisaApplicationController::store() does when they apply. Without this
     * the list showed the bare catalogue price and checkout came out higher.
     */
    protected function priceForViewer(Request $request, VisaProduct $product): void
    {
        $user = $request->user();
        $tenant = $user?->tenant ?? $request->attributes->get('resolved_tenant') ?? app(\App\Domains\Tenancy\Services\TenantContext::class)->get();
        if (! $tenant) {
            return;
        }

        $role = match ($user?->role) {
            \App\Models\User::ROLE_AGENT, \App\Models\User::ROLE_PARTNER_ADMIN => 'agent',
            \App\Models\User::ROLE_SUB_AGENT => 'sub_agent',
            default => 'b2c',
        };
        $priced = app(\App\Domains\Suppliers\Services\MarkupService::class)->applyMarkup($tenant, \App\Domains\Booking\Models\Booking::MODULE_VISA, $role, number_format((float) $product->sell_price, 2, '.', ''), [
            'passenger_count' => 1,
            'destination' => $product->destination_country,
            'is_international' => true,
            'supplier_code' => $product->supplier_code,
            'user' => $user,
        ]);
        $product->setAttribute('sell_price', $priced['gross_amount']);
        // Price split shown to the traveller: visa fee + our service fee + GST on it = total.
        if ($product->government_fee !== null) {
            foreach (VisaServiceFee::split((float) $priced['gross_amount'], (float) $product->government_fee) as $key => $value) {
                $product->setAttribute($key, $value);
            }
        }

        // Group offers for this visa ("10+ applicants: 5% off").
        $groups = app(\App\Domains\Pricing\Services\GroupPricingService::class);
        $product->setAttribute('group_offers', $groups->present($groups->offers($tenant, \App\Domains\Booking\Models\Booking::MODULE_VISA, [
            'user' => $user, 'role' => $role, 'product_id' => $product->id, 'is_international' => true,
        ]), $product->currency ?: 'INR'));
    }
}
