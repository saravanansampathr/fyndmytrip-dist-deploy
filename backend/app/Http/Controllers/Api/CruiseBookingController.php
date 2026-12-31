<?php

namespace App\Http\Controllers\Api;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingPassenger;
use App\Domains\Booking\Services\BookingStatusService;
use App\Domains\Cashback\Services\CashbackService;
use App\Domains\Commission\Services\CommissionService;
use App\Domains\Inventory\Models\CruiseInventoryItem;
use App\Domains\Payments\Models\PaymentMethodRoute;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Payments\Services\PaymentGatewayService;
use App\Domains\Suppliers\DTOs\BookingConfirmResult;
use App\Domains\Suppliers\DTOs\BookingHoldResult;
use App\Domains\Suppliers\DTOs\FareRuleResult;
use App\Domains\Suppliers\DTOs\SearchRequest;
use App\Domains\Suppliers\Exceptions\SupplierException;
use App\Domains\Suppliers\Services\MarkupService;
use App\Domains\Suppliers\Services\SupplierOrchestrator;
use App\Domains\Tenancy\Services\TenantContext;
use App\Domains\Wallet\Exceptions\InsufficientBalanceException;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Http\Controllers\Controller;
use App\Http\Resources\BookingResource;
use App\Models\User;
use App\Support\Search\TravellerMix;
use Barryvdh\DomPDF\Facade\Pdf;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phase 3's fifth and final "New Verticals & Real Booking Flows" vertical,
 * after Bus, Hotel, Cab and Insurance: search -> hold -> confirm (wallet/
 * gateway) -> ticket, against MockCruiseSupplierAdapter until a real
 * cruise-line API is wired in — the exact same pipeline shape as the other
 * four.
 *
 * Like Cab and Insurance, Cruise had no legacy manual-entry "book this
 * inventory item right now" test tool (only admin CRUD on
 * CruiseInventoryItem), so this is a clean-room controller — no store()/
 * authorizeInventory() split between an old and new flow, and hold()
 * populates its own ticket metadata correctly from the start (see its
 * docblock), the same lesson CabBookingController::hold() and
 * InsuranceBookingController::hold() already applied.
 *
 * Deliberately scoped down for this first cut, the same way the other four
 * verticals were: one cabin per booking (no mixing cabin types/decks in a
 * single sailing), a cruise sailing on this platform is always a single
 * point-to-point voyage (no multi-port itinerary breakdown, and no round-
 * trip concept — a return leg is just a separate search the other way,
 * same reasoning Bus already established), no international classification
 * (domestic-issued sailings only, same simplification every other module
 * here uses), and the price quoted for an offer is per booking (one cabin
 * for the whole sailing), not multiplied by traveller count — same
 * convention Bus/Hotel/Cab/Insurance's real flows already established (a
 * hold consumes exactly one inventory unit regardless of how many people
 * are named on it). These can layer on later without changing this shape,
 * the same way Flight grew them incrementally.
 */
class CruiseBookingController extends Controller
{
    public function __construct(
        protected MarkupService $markupService,
        protected SupplierOrchestrator $orchestrator,
        protected WalletService $walletService,
        protected BookingStatusService $statusService,
        protected PaymentGatewayService $paymentGatewayService,
        protected CashbackService $cashbackService,
        protected CommissionService $commissionService,
    ) {}

    public function ticketPdf(Request $request, Booking $booking)
    {
        abort_if($booking->isAwaitingPayment(), 409, 'Your ticket is issued once payment is complete.');

        abort_unless($booking->module === Booking::MODULE_CRUISE, 404);

        $booking->load([
            'passengers',
            'tenant:id,name,legal_name,logo_url,support_email,support_phone,business_address',
        ]);

        $tenant = $booking->tenant;

        // Markup / service charge is folded into the fare line, never shown
        // on its own (see App\Support\CustomerFare).
        $fare = \App\Support\TicketFare::for($request, $booking, 'Cruise Fare');

        $pdf = Pdf::loadView('pdf.cruise-ticket', [
            'booking' => $booking,
            'brandName' => \App\Support\TenantMailBranding::brandName($tenant),
            'logo' => \App\Support\PdfBranding::resolveLogo($tenant),
            'tenant' => $tenant,
            'socialLinks' => \App\Support\PdfBranding::socialLinks($tenant),
            'qrDataUri' => \App\Support\PdfBranding::qrDataUri($tenant),
            'playStoreUrl' => \App\Support\PdfBranding::appLinks($tenant)['play_store_url'],
            'appStoreUrl' => \App\Support\PdfBranding::appLinks($tenant)['app_store_url'],
            'generatedAt' => now()->format('d M Y, h:i A'),
            'includeFare' => $fare['includeFare'],
            'priceRows' => $fare['priceRows'],
            'total' => $fare['total'],
        ])->setPaper('a4');

        $filename = ($booking->booking_code ?? $booking->booking_reference).'-cruise-ticket'.$fare['suffix'].'.pdf';

        return $request->boolean('download') ? $pdf->download($filename) : $pdf->stream($filename);
    }

    /**
     * A cruise sailing on this platform is always a single point-to-point
     * voyage — no multi-port itinerary or round-trip concept, same
     * reasoning Bus already established for itself. Merges MOCKCRUISE-
     * adapter offers with the tenant's own manually-entered
     * CruiseInventoryItem rows (ownInventoryOffers()), shaped identically
     * so the frontend can't tell the difference.
     */
    public function search(Request $request)
    {
        // Search card (Dec 22): destination city + sail month (+ nights and
        // cruise line). The port pair + one date search below stays for the
        // app versions already installed.
        if ($request->filled('destination')) {
            return $this->searchByMonth($request);
        }

        $data = $request->validate([
            'departure_port' => ['required', 'string', 'max:100'],
            'arrival_port' => ['required', 'string', 'max:100'],
            'sail_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'travellers' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);

        $travellerCount = $data['travellers'] ?? 1;
        // Guest-accessible — same convention as Flights/Hotels/Buses (see
        // FlightBookingController::search()'s docblock).
        $user = $request->user();
        $tenant = $user?->tenant ?? app(TenantContext::class)->get();
        $role = $this->markupRoleFor($user);
        $canViewMargin = $user?->hasPermission('pricing.view_margin') ?? false;

        abort_if(! $tenant, 422, 'Unable to resolve which storefront to search against.');

        $searchRequest = new SearchRequest(
            module: Booking::MODULE_CRUISE,
            origin: $data['departure_port'],
            destination: $data['arrival_port'],
            departureDate: $data['sail_date'],
            passengerCount: $travellerCount,
        );

        $offers = $this->orchestrator->search($tenant, $searchRequest);
        array_push($offers, ...$this->ownInventoryOffers($tenant, $data['departure_port'], $data['arrival_port'], $data['sail_date']));

        $offers = array_map(function (array $item) use ($tenant, $role, $data, $travellerCount) {
            $pricing = $this->markupService->applyMarkup($tenant, Booking::MODULE_CRUISE, $role, $item['net_amount'], [
                'passenger_count' => $travellerCount,
                'origin' => $data['departure_port'],
                'destination' => $data['arrival_port'],
                // Cruise sailings on this platform are domestic-issued only.
                'is_international' => false,
                'supplier_code' => $item['supplier_code'] ?? null,
                // Operator / provider specific margin rules (product_codes).
                'carrier' => $item['carrier_or_provider'] ?? ($item['segments'][0]['carrier_or_provider'] ?? null),
            ]);

            return array_merge($item, $pricing);
        }, $offers);

        // Supplier routing: the same product from several suppliers is
        // listed once, at the best price (Admin → Supplier routing).
        $offers = $this->orchestrator->mergeOffers($tenant, Booking::MODULE_CRUISE, $offers, $canViewMargin);
        usort($offers, fn ($a, $b) => $a['gross_amount'] <=> $b['gross_amount']);

        // Same margin-withholding rule as FlightBookingController::search().
        if (! $canViewMargin) {
            $offers = array_map(function (array $offer) {
                unset($offer['net_amount'], $offer['markup_amount']);

                return $offer;
            }, $offers);
        }

        return response()->json([
            'data' => [
                'departure_port' => $data['departure_port'],
                'arrival_port' => $data['arrival_port'],
                'sail_date' => $data['sail_date'],
                'travellers' => $travellerCount,
                'can_view_margin' => $canViewMargin,
                'offers' => $offers,
            ],
        ]);
    }

    /**
     * What the search card offers before anyone searches: destinations
     * (our port list, plus ports our suppliers and our own inventory sail
     * from), the next months, the nights ranges and the cruise lines our
     * suppliers and own inventory sell. Guest-accessible like search().
     */
    public function options(Request $request)
    {
        $tenant = $request->user()?->tenant ?? app(TenantContext::class)->get();
        abort_if(! $tenant, 422, 'Unable to resolve which storefront to search against.');

        $ports = collect(config('cruise.ports', []));
        $lines = collect();

        foreach ($this->orchestrator->availableConfigs($tenant, Booking::MODULE_CRUISE) as $config) {
            $adapterClass = config('suppliers.adapters.'.$config->supplier?->code);
            if (! $adapterClass || ! \App\Domains\Suppliers\Services\SupplierOrchestrator::isIntegrated($config->supplier, Booking::MODULE_CRUISE)) {
                continue;
            }
            $adapter = app($adapterClass);
            if ($adapter instanceof \App\Domains\Suppliers\Contracts\ListsCruiseCatalogue) {
                $credentials = $config->credentials_encrypted ?? [];
                $lines = $lines->merge($adapter->cruiseLines($credentials));
                $ports = $ports->merge($adapter->cruisePorts($credentials));
            }
        }

        $own = $this->ownInventoryQuery($tenant)
            ->whereDate('departure_date', '>=', now()->toDateString())
            ->get(['cruise_line', 'title', 'departure_port', 'arrival_port']);
        $lines = $lines->merge($own->map(fn ($i) => $i->cruise_line ?: $i->title));
        foreach ($own as $item) {
            foreach ([$item->departure_port, $item->arrival_port] as $port) {
                if ($port) {
                    $ports->push([$port, '', 'More ports']);
                }
            }
        }

        $destinations = $ports
            ->filter(fn ($p) => is_array($p) && trim((string) ($p[0] ?? '')) !== '')
            ->unique(fn ($p) => mb_strtolower(trim($p[0])))
            ->map(fn ($p) => ['city' => trim($p[0]), 'country' => (string) ($p[1] ?? ''), 'region' => (string) ($p[2] ?? '')])
            ->sortBy(fn ($p) => mb_strtolower($p['city']))
            ->values();

        $months = [];
        $month = now()->startOfMonth();
        for ($i = 0; $i < (int) config('cruise.months_ahead', 18); $i++, $month->addMonth()) {
            $months[] = ['value' => $month->format('Y-m'), 'label' => $month->format('M Y')];
        }

        return response()->json(['data' => [
            'destinations' => $destinations,
            'months' => $months,
            'nights' => collect(config('cruise.night_ranges'))->map(fn ($r, $key) => [
                'value' => (string) $key,
                'label' => $r[1] === null ? "{$r[0]}+ nights" : "{$r[0]}-{$r[1]} nights",
            ])->values(),
            'cruise_lines' => $lines->filter()->map(fn ($l) => trim((string) $l))->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values(),
        ]]);
    }

    /**
     * Every sailing in the month that calls at the destination city, from
     * our suppliers and our own inventory, narrowed to the nights range and
     * cruise line picked. Each offer carries its own sail_date, because
     * sailings in one month leave on different days.
     */
    protected function searchByMonth(Request $request)
    {
        $data = $request->validate([
            'destination' => ['required', 'string', 'max:100'],
            'sail_month' => ['required', 'date_format:Y-m'],
            'nights' => ['nullable', 'string', 'in:'.implode(',', array_keys(config('cruise.night_ranges')))],
            'cruise_line' => ['nullable', 'string', 'max:100'],
            'travellers' => ['nullable', 'integer', 'min:1', 'max:12'],
            // Adults, children and infants (Dec 25): travellers is their sum.
            ...TravellerMix::rules(12),
        ]);
        $mix = TravellerMix::from($data);
        if ($mix && TravellerMix::total($mix, 1) > 12) {
            return response()->json(['message' => 'A cabin search takes up to 12 travellers. For a larger group, send a group request.', 'errors' => ['adults' => ['Up to 12 travellers in one search.']]], 422);
        }
        if ($mix) {
            $data['travellers'] = TravellerMix::total($mix, 1);
        }

        $monthStart = Carbon::createFromFormat('!Y-m', $data['sail_month']);
        if ($monthStart->lt(now()->startOfMonth()) || $monthStart->gt(now()->startOfMonth()->addMonths((int) config('cruise.months_ahead', 18) - 1))) {
            return response()->json([
                'message' => 'Please pick a sail month from this month onwards.',
                'errors' => ['sail_month' => ['Please pick a sail month from this month onwards.']],
            ], 422);
        }
        $monthEnd = $monthStart->copy()->endOfMonth();
        $firstDay = $monthStart->copy()->max(now()->addDay()->startOfDay());
        $destination = trim($data['destination']);
        $travellerCount = $data['travellers'] ?? 1;

        $user = $request->user();
        $tenant = $user?->tenant ?? app(TenantContext::class)->get();
        $role = $this->markupRoleFor($user);
        $canViewMargin = $user?->hasPermission('pricing.view_margin') ?? false;
        abort_if(! $tenant, 422, 'Unable to resolve which storefront to search against.');

        $offers = [];
        if ($firstDay->lte($monthEnd)) {
            $offers = $this->orchestrator->search($tenant, new SearchRequest(
                module: Booking::MODULE_CRUISE,
                origin: $destination,
                destination: $destination,
                departureDate: $firstDay->toDateString(),
                passengerCount: $travellerCount,
                extra: array_filter([
                    'sail_month' => $data['sail_month'],
                    'nights' => $data['nights'] ?? null,
                    'cruise_line' => $data['cruise_line'] ?? null,
                ]),
            ));

            $own = $this->ownInventoryQuery($tenant)
                ->where(fn ($q) => $q->where('departure_port', $destination)->orWhere('arrival_port', $destination))
                ->whereDate('departure_date', '>=', $firstDay->toDateString())
                ->whereDate('departure_date', '<=', $monthEnd->toDateString())
                ->get();
            array_push($offers, ...$own->filter->isSellable()->map(fn (CruiseInventoryItem $item) => $item->toCruiseOfferArray())->values()->all());
        }

        // The card's filters, applied to every source alike.
        $range = isset($data['nights']) ? config('cruise.night_ranges.'.$data['nights']) : null;
        $line = isset($data['cruise_line']) ? mb_strtolower(trim($data['cruise_line'])) : null;
        $offers = array_values(array_filter($offers, function (array $offer) use ($range, $line) {
            $nights = (int) ($offer['nights'] ?? ($offer['segments'][0]['nights'] ?? 0));
            if ($range && ($nights < $range[0] || ($range[1] !== null && $nights > $range[1]))) {
                return false;
            }

            return ! $line || mb_strtolower(trim((string) ($offer['carrier_or_provider'] ?? ''))) === $line;
        }));

        $offers = array_map(function (array $item) use ($tenant, $role, $travellerCount) {
            $segment = $item['segments'][0] ?? [];
            $pricing = $this->markupService->applyMarkup($tenant, Booking::MODULE_CRUISE, $role, $item['net_amount'], [
                'passenger_count' => $travellerCount,
                'origin' => $segment['origin'] ?? null,
                'destination' => $segment['destination'] ?? null,
                'is_international' => false,
                'supplier_code' => $item['supplier_code'] ?? null,
                'carrier' => $item['carrier_or_provider'] ?? ($segment['carrier_or_provider'] ?? null),
            ]);

            return array_merge($item, $pricing, [
                'sail_date' => substr((string) ($segment['departure_at'] ?? ''), 0, 10),
            ]);
        }, $offers);

        $offers = $this->orchestrator->mergeOffers($tenant, Booking::MODULE_CRUISE, $offers, $canViewMargin);
        usort($offers, fn ($a, $b) => $a['gross_amount'] <=> $b['gross_amount']);

        if (! $canViewMargin) {
            $offers = array_map(function (array $offer) {
                unset($offer['net_amount'], $offer['markup_amount']);

                return $offer;
            }, $offers);
        }

        return response()->json([
            'data' => [
                'destination' => $destination,
                'sail_month' => $data['sail_month'],
                'nights' => $data['nights'] ?? null,
                'cruise_line' => $data['cruise_line'] ?? null,
                'travellers' => $travellerCount,
                'traveller_mix' => $mix,
                'can_view_margin' => $canViewMargin,
                'offers' => $offers,
            ],
        ]);
    }

    /** Active own cruise inventory this storefront may sell (own rows, plus shared ones). */
    protected function ownInventoryQuery($tenant)
    {
        return CruiseInventoryItem::query()
            ->where('status', CruiseInventoryItem::STATUS_ACTIVE)
            ->tap(fn ($q) => app(\App\Domains\Tenancy\Services\InventoryAccessService::class)->scopeOwnInventory($q, $tenant?->id));
    }

    /**
     * A tenant's own manually-entered cruise inventory for this exact
     * departure/arrival port and sail date, shaped and merged into the
     * offer list exactly like a real supplier's results — mirrors
     * BusBookingController::ownInventoryOffers() /
     * CabBookingController::ownInventoryOffers(). No availability calendar
     * in this first cut: an own-inventory row's departure_date must match
     * the search exactly, the same convention Bus/Cab already use.
     */
    protected function ownInventoryOffers($tenant, string $departurePort, string $arrivalPort, string $sailDate): array
    {
        $tenantId = $tenant?->id;

        $items = CruiseInventoryItem::query()
            ->where('status', CruiseInventoryItem::STATUS_ACTIVE)
            ->where('departure_port', $departurePort)
            ->where('arrival_port', $arrivalPort)
            ->whereDate('departure_date', $sailDate)
            // Own rows always; the master's and network-shared rows only
            // when 'own_inventory' is shared with this account.
            ->tap(fn ($q) => app(\App\Domains\Tenancy\Services\InventoryAccessService::class)->scopeOwnInventory($q, $tenantId))
            ->get();

        return $items->filter->isSellable()->map(fn (CruiseInventoryItem $item) => $item->toCruiseOfferArray())->values()->all();
    }

    /**
     * Holds a Booking for the one sailing/cabin the customer picked — one
     * priceCheck()/holdBooking() supplier round-trip (or the own-inventory
     * equivalent), then persists the Booking + its single BookingSegment +
     * travellers, exactly like CabBookingController::hold() but for a
     * cruise cabin instead of a ride.
     *
     * Populates the ticket metadata (departure_port/arrival_port/
     * cruise_line/ship_name/cabin_type/nights) that cruise-ticket.blade.php
     * reads directly from the $segment array here, at creation time — built
     * correctly from the start, the same lesson CabBookingController::
     * hold() and InsuranceBookingController::hold() already applied.
     */
    public function hold(Request $request)
    {
        $data = $request->validate([
            'supplier_code' => ['required', 'string'],
            'external_id' => ['required', 'string'],
            'segment' => ['nullable', 'array'],
            'sail_date' => ['required', 'date_format:Y-m-d'],
            'contact_email' => ['nullable', 'email', 'max:191'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            'passengers' => ['required', 'array', 'min:1', 'max:12'],
            'passengers.*.name' => ['required', 'string', 'max:191'],
        ]);

        $user = $request->user();
        $tenant = $user->tenant;
        $role = $this->markupRoleFor($user);
        $travellerCount = count($data['passengers']);
        $segment = $data['segment'] ?? [];

        if ($data['supplier_code'] === CruiseInventoryItem::SUPPLIER_CODE) {
            $fareRule = $this->ownInventoryPriceCheck($data['external_id']);
        } else {
            try {
                // Falls back to the next supplier for the same product when
                // this one no longer sells it (Admin → Supplier routing).
                $searched = $this->orchestrator->assertBookable($tenant, Booking::MODULE_CRUISE, $data['supplier_code'], $data['external_id']);
                // Priced for the date searched.
                // A month search holds sailings on different days, so the
                // sailing's own date counts when the supplier gave one.
                $searchedDate = substr((string) ($searched['row']['segments'][0]['departure_at'] ?? ''), 0, 10) ?: ($searched['departure_date'] ?? $data['sail_date']);
                if ($searchedDate !== $data['sail_date']) {
                    return response()->json(['message' => 'The date does not match the option you picked. Please search again.'], 422);
                }
                $routed = $this->orchestrator->priceCheckWithFallback($tenant, $data['supplier_code'], $data['external_id'], Booking::MODULE_CRUISE);
                $fareRule = $routed->fare;
                $data['supplier_code'] = $routed->supplierCode;
                $data['external_id'] = $routed->externalId;
            } catch (SupplierException $e) {
                return $this->supplierFailed($e);
            }
            // What is sold (operator, bus type, car, ship, cover...) as the
            // supplier returned it in search, never the browser's copy.
            $segment = $this->orchestrator->trustedSegment($data['supplier_code'], $data['external_id'], $segment);
        }

        if (! $fareRule->isStillAvailable) {
            return response()->json(['message' => 'This sailing is no longer available. Please search again.'], 409);
        }

        $pricing = $this->markupService->applyMarkup($tenant, Booking::MODULE_CRUISE, $role, $fareRule->confirmedNetAmount, [
            'passenger_count' => $travellerCount,
            'origin' => $segment['origin'] ?? null,
            'destination' => $segment['destination'] ?? null,
            'is_international' => false,
            'supplier_code' => $data['supplier_code'],
            'carrier' => $segment['carrier_or_provider'] ?? null,
        ]);

        $nights = $segment['nights'] ?? null;
        $travelDateEnd = $nights !== null
            ? Carbon::parse($data['sail_date'])->addDays((int) $nights)->toDateString()
            : null;

        $booking = Booking::create([
            'tenant_id' => $tenant->id,
            'created_by_user_id' => $user->id,
            'channel' => Booking::channelForTenant($tenant),
            'module' => Booking::MODULE_CRUISE,
            'supplier_code' => $data['supplier_code'],
            'is_international' => false,
            'gross_amount' => $pricing['gross_amount'],
            'supplier_net_amount' => (string) BigDecimal::of($fareRule->confirmedNetAmount)->toScale(2, RoundingMode::HALF_UP),
            'markup_amount' => $pricing['markup_amount'],
            'travel_date_start' => $data['sail_date'],
            'travel_date_end' => $travelDateEnd,
            'passenger_count' => $travellerCount,
            'contact_email' => $data['contact_email'] ?? $user->email,
            'contact_phone' => $data['contact_phone'] ?? $user->phone,
            'metadata' => [
                'group_pricing' => $pricing['group_pricing'] ?? null,
                'departure_port' => $segment['origin'] ?? null,
                'arrival_port' => $segment['destination'] ?? null,
                'cruise_line' => $segment['carrier_or_provider'] ?? null,
                'ship_name' => $segment['ship_name'] ?? null,
                'cabin_type' => $segment['fare_basis'] ?? null,
                'nights' => $nights,
            ],
        ]);

        foreach ($data['passengers'] as $passenger) {
            $booking->passengers()->create([
                'name' => $passenger['name'],
                'passenger_type' => BookingPassenger::TYPE_ADULT,
            ]);
        }

        if ($segment !== []) {
            $rawPayload = $segment;
            $rawPayload['is_refundable'] = $fareRule->isRefundable;

            $booking->segments()->create([
                'sequence' => 1,
                'origin' => $segment['origin'] ?? null,
                'destination' => $segment['destination'] ?? null,
                'departure_at' => $segment['departure_at'] ?? null,
                'arrival_at' => $segment['arrival_at'] ?? null,
                'carrier_or_provider' => $segment['carrier_or_provider'] ?? null,
                'fare_basis' => $segment['fare_basis'] ?? null,
                'raw_supplier_payload' => $rawPayload,
            ]);
        }

        if ($data['supplier_code'] === CruiseInventoryItem::SUPPLIER_CODE) {
            try {
                $hold = $this->ownInventoryHold($data['external_id']);
            } catch (\RuntimeException $e) {
                $this->statusService->transition($booking, Booking::STATUS_FAILED, $user, $e->getMessage());

                return response()->json(['message' => $e->getMessage()], 409);
            }
        } else {
            try {
                $hold = $this->orchestrator->hold($tenant, $data['supplier_code'], $data['external_id'], $data['passengers'], Booking::MODULE_CRUISE, (string) $fareRule->confirmedNetAmount);
                $this->orchestrator->stampRouting($booking, $hold, $data['supplier_code'], $data['external_id']);
            } catch (SupplierException $e) {
                $this->statusService->transition($booking, Booking::STATUS_FAILED, $user, $e->publicMessage());

                return $this->supplierFailed($e, $booking);
            }
        }

        $booking->update(['supplier_booking_ref' => $hold->supplierBookingRef]);
        $this->statusService->transition($booking, Booking::STATUS_HELD, $user, 'Supplier hold confirmed.');

        return response()->json([
            'data' => new BookingResource($booking->fresh(['passengers', 'segments'])),
            'hold_expires_at' => $hold->holdExpiresAt->format(DATE_ATOM),
        ], 201);
    }

    /**
     * Confirms payment for a HELD cruise booking — wallet, gateway, or a
     * wallet+gateway split — identical logic to
     * CabBookingController::confirm() (no international restriction: a
     * cruise booking is never international here), minus coupon/ancillary
     * handling this first cut doesn't have.
     */
    public function confirm(Request $request, Booking $booking)
    {
        $user = $request->user();
        abort_unless($booking->module === Booking::MODULE_CRUISE, 404);

        if ($booking->status !== Booking::STATUS_HELD) {
            return response()->json(['message' => "Booking must be 'held' to confirm; it is currently '{$booking->status}'."], 409);
        }

        $data = $request->validate([
            'wallet_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        $payable = BigDecimal::of(app(\App\Domains\Payments\Services\CardFeeService::class)->clear($booking)->recalculateTotal());
        $requestedWalletAmount = BigDecimal::of((string) ($data['wallet_amount'] ?? '0'));

        if ($requestedWalletAmount->isGreaterThan($payable)) {
            return response()->json(['message' => 'Wallet amount cannot exceed the payable amount.'], 422);
        }

        $wallet = Wallet::query()->firstOrCreate([
            'tenant_id' => $booking->tenant_id,
            'owner_type' => Wallet::OWNER_USER,
            'owner_id' => $user->id,
        ]);

        if ($requestedWalletAmount->isGreaterThan(0) && $requestedWalletAmount->isGreaterThan(BigDecimal::of($wallet->availableToSpend()))) { // balance + active credit limit (audit ACC-6)
            return response()->json([
                'message' => 'Wallet amount exceeds your available balance.',
                'wallet_balance' => (string) $wallet->balance,
            ], 402);
        }

        $walletAmount = (string) $requestedWalletAmount->toScale(2, RoundingMode::HALF_UP);
        $remainder = $payable->minus($requestedWalletAmount)->toScale(2, RoundingMode::HALF_UP);

        if (! $remainder->isPositive()) {
            try {
                DB::transaction(function () use ($booking, $wallet, $payable, $walletAmount, $user) {
                    $this->walletService->debit(
                        $wallet,
                        $walletAmount,
                        WalletLedgerEntry::REF_BOOKING_PAYMENT,
                        $booking->id,
                        "Payment for booking {$booking->booking_reference}",
                        $user->id,
                    );

                    $booking->total_amount = (string) $payable;
                    $booking->save();
                });
            } catch (InsufficientBalanceException $e) {
                return response()->json(['message' => $e->getMessage()], 402);
            }

            $this->statusService->transition($booking, Booking::STATUS_CONFIRMED, $user, 'Wallet payment captured.');

            return $this->finalizeTicketing($booking, $user);
        }

        $transaction = $this->paymentGatewayService->initiate(
            $booking,
            (string) $remainder,
            $walletAmount,
            $requestedWalletAmount->isGreaterThan(0) ? $wallet : null,
        );

        return response()->json([
            'requires_payment' => true,
            'data' => new BookingResource($booking->fresh(['passengers', 'segments'])),
            'payment' => [
                'transaction_id' => $transaction->id,
                'gateway' => $transaction->gateway,
                'amount' => $transaction->amount,
                'wallet_amount_applied' => $walletAmount,
                'currency' => $transaction->currency,
                'available_methods' => $this->paymentGatewayService->availableMethods($booking->tenant),
            ],
        ]);
    }

    /**
     * The gateway leg of confirm() — mirrors
     * CabBookingController::payGateway() exactly, minus coupons.
     */
    public function payGateway(Request $request, Booking $booking)
    {
        $user = $request->user();
        abort_unless($booking->module === Booking::MODULE_CRUISE, 404);

        if ($booking->status !== Booking::STATUS_HELD) {
            return response()->json(['message' => "Booking must be 'held' to pay; it is currently '{$booking->status}'."], 409);
        }

        $transaction = PaymentTransaction::query()
            ->where('booking_id', $booking->id)
            ->where('status', PaymentTransaction::STATUS_INITIATED)
            ->latest()
            ->first();

        if (! $transaction) {
            return response()->json(['message' => 'No pending payment was found for this booking. Call confirm first.'], 409);
        }

        $data = $request->validate([
            'method' => ['required', 'string', 'in:'.implode(',', PaymentMethodRoute::METHODS)],
        ]);
        $method = $data['method'];
        $payable = $booking->recalculateTotal();

        try {
            DB::transaction(function () use ($booking, $transaction, $payable, $user, $method) {
                $walletAmount = BigDecimal::of((string) $transaction->wallet_amount);
                if ($walletAmount->isGreaterThan(0)) {
                    $wallet = $transaction->wallet_id ? Wallet::withoutTenantScope()->find($transaction->wallet_id) : null;

                    abort_if(! $wallet, 500, 'Wallet leg on this payment could not be resolved.');

                    $this->walletService->debit(
                        $wallet,
                        (string) $walletAmount,
                        WalletLedgerEntry::REF_BOOKING_PAYMENT,
                        $booking->id,
                        "Payment for booking {$booking->booking_reference}",
                        $user->id,
                    );
                }

                $this->paymentGatewayService->settle($transaction, $booking->tenant, $method);

                $booking->total_amount = app(\App\Domains\Payments\Services\CardFeeService::class)->totalWithFee($booking, (string) $payable);
                $booking->save();
            });
        } catch (InsufficientBalanceException $e) {
            return response()->json(['message' => $e->getMessage()], 402);
        }

        $this->statusService->transition($booking, Booking::STATUS_CONFIRMED, $user, "Payment gateway ({$transaction->gateway}) + wallet captured.");

        return $this->finalizeTicketing($booking, $user);
    }

    /**
     * Shared tail for both payment paths once the booking is CONFIRMED —
     * ticket with the supplier, then credit any cashback the rule engine
     * awards. Mirrors CabBookingController::finalizeTicketing(), minus the
     * multi-leg loop (a cruise booking has exactly one supplier ref).
     */
    protected function finalizeTicketing(Booking $booking, User $user)
    {
        if ($booking->supplier_code === CruiseInventoryItem::SUPPLIER_CODE) {
            $confirmResult = $this->ownInventoryConfirm($booking->supplier_booking_ref);
        } else {
            try {
                $confirmResult = $this->orchestrator->confirm($booking->tenant, $booking->supplier_code, $booking->supplier_booking_ref);
            } catch (SupplierException $e) {
                $this->statusService->transition($booking, Booking::STATUS_FAILED, $user, $e->publicMessage());

                return $this->supplierFailed($e, $booking);
            }
        }

        $booking->update(['metadata' => array_merge($booking->metadata ?? [], ['ticket_numbers' => $confirmResult->ticketNumbers])]);
        $this->statusService->transition($booking, Booking::STATUS_TICKETED, $user, 'Supplier ticketing confirmed.');

        $this->cashbackService->applyCashback($booking, $user);
        $this->commissionService->applyCommission($booking);

        return new BookingResource($booking->fresh(['passengers', 'segments']));
    }

    protected function ownCruiseInventoryItemFromExternalId(string $externalId): CruiseInventoryItem
    {
        $id = (int) str_replace('inv-', '', $externalId);

        // Only stock this account may sell (see InventoryAccessService).
        return CruiseInventoryItem::query()
            ->tap(fn ($q) => app(\App\Domains\Tenancy\Services\InventoryAccessService::class)->scopeOwnInventory($q, app(\App\Domains\Tenancy\Services\TenantContext::class)->id()))
            ->findOrFail($id);
    }

    protected function ownInventoryPriceCheck(string $externalId): FareRuleResult
    {
        $item = $this->ownCruiseInventoryItemFromExternalId($externalId);

        return new FareRuleResult(
            isStillAvailable: $item->isSellable(),
            confirmedNetAmount: (string) $item->net_price,
            isRefundable: (bool) $item->is_refundable,
        );
    }

    protected function ownInventoryHold(string $externalId): BookingHoldResult
    {
        $item = $this->ownCruiseInventoryItemFromExternalId($externalId);

        if (! $item->isSellable()) {
            throw new \RuntimeException('This own-inventory sailing is no longer available.');
        }

        if ($item->capacity !== null) {
            $updated = CruiseInventoryItem::query()
                ->where('id', $item->id)
                ->where('capacity', '>', 0)
                ->decrement('capacity');

            if (! $updated) {
                throw new \RuntimeException('This own-inventory sailing just sold out.');
            }
        }

        return new BookingHoldResult(
            supplierBookingRef: CruiseInventoryItem::SUPPLIER_CODE.'-'.$item->id.'-'.uniqid(),
            holdExpiresAt: new \DateTimeImmutable('+30 minutes'),
            netAmount: (string) $item->net_price,
        );
    }

    protected function ownInventoryConfirm(string $supplierBookingRef): BookingConfirmResult
    {
        $parts = explode('-', $supplierBookingRef);
        $itemId = $parts[1] ?? null;

        return new BookingConfirmResult(
            supplierBookingRef: $supplierBookingRef,
            isTicketed: true,
            ticketNumbers: ['OWNINV-'.($itemId ?? '0').'-'.strtoupper(substr(uniqid(), -6))],
        );
    }

    /**
     * The booking detail read for the new customer-facing flow — mirrors
     * CabBookingController::show().
     */
    public function show(Request $request, Booking $booking)
    {
        abort_unless($booking->module === Booking::MODULE_CRUISE, 404);

        return new BookingResource($booking->load(['passengers', 'segments', 'statusHistory']));
    }

    /** Mirrors FlightBookingController::markupRoleFor() — null is a guest, priced as 'b2c'. */
    protected function markupRoleFor(?User $user): string
    {
        return match ($user?->role) {
            User::ROLE_AGENT, User::ROLE_PARTNER_ADMIN => 'agent',
            User::ROLE_SUB_AGENT => 'sub_agent',
            default => 'b2c',
        };
    }
}
