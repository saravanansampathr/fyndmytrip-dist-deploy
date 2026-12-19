<?php

namespace App\Http\Controllers\Api;

use App\Domains\Visa\Models\VisaProduct;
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
        // Price split shown to the traveller: visa fee + our service fee = total.
        if ($product->government_fee !== null) {
            $gov = (float) $product->government_fee;
            $product->setAttribute('visa_fee', number_format($gov, 2, '.', ''));
            $product->setAttribute('our_service_fee', number_format(max(0, (float) $priced['gross_amount'] - $gov), 2, '.', ''));
        }

        // Group offers for this visa ("10+ applicants: 5% off").
        $groups = app(\App\Domains\Pricing\Services\GroupPricingService::class);
        $product->setAttribute('group_offers', $groups->present($groups->offers($tenant, \App\Domains\Booking\Models\Booking::MODULE_VISA, [
            'user' => $user, 'role' => $role, 'product_id' => $product->id, 'is_international' => true,
        ]), $product->currency ?: 'INR'));
    }
}
