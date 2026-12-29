<?php

namespace App\Http\Controllers\Api;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingPassenger;
use App\Domains\Booking\Services\BookingStatusService;
use App\Domains\Cashback\Services\CashbackService;
use App\Domains\Commission\Services\CommissionService;
use App\Domains\Inventory\Models\CabInventoryItem;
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
use App\Support\Search\CabTrip;
use Barryvdh\DomPDF\Facade\Pdf;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Phase 3's third "New Verticals & Real Booking Flows" vertical, after Bus
 * and Hotel: search -> hold -> confirm (wallet/gateway) -> voucher, against
 * MockCabSupplierAdapter until a real cab-supplier API is wired in — the
 * exact same pipeline shape as BusBookingController/HotelBookingController.
 *
 * Unlike Bus and Hotel, Cab had no legacy manual-entry "book this inventory
 * item right now" test tool (only admin CRUD on CabInventoryItem), so this
 * is a clean-room controller — no store()/authorizeInventory() split
 * between an old and new flow, just the one real flow from the start. That
 * also means hold() below populates its own voucher metadata correctly from
 * day one, informed by a gap found while building this vertical: Bus's and
 * Hotel's real-flow hold() methods originally left their own PDF templates'
 * fields unpopulated, which has since been fixed on both (see their hold()
 * docblocks) — this controller never had that bug to begin with.
 *
 * Deliberately scoped down for this first cut, the same way Bus and Hotel
 * were: one car per booking (no ride-sharing/multi-stop chaining), a cab
 * trip is always one-way point-to-point (no round-trip concept — a return
 * ride is just a separate search the other way), no international
 * classification (domestic point-to-point only), and the price quoted for
 * an offer is per booking (one car for the trip), not multiplied by
 * passenger count — same convention Bus/Hotel's real flows already
 * established (a hold consumes exactly one inventory unit regardless of how
 * many people are named on it). These can layer on later without changing
 * this shape, the same way Flight grew them incrementally.
 */
class CabBookingController extends Controller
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

    public function voucherPdf(Request $request, Booking $booking)
    {
        abort_if($booking->isAwaitingPayment(), 409, 'Your ticket is issued once payment is complete.');

        abort_unless($booking->module === Booking::MODULE_CAB, 404);

        $booking->load([
            'passengers',
            'tenant:id,name,legal_name,logo_url,support_email,support_phone,business_address',
        ]);

        $tenant = $booking->tenant;

        // Markup / service charge is folded into the fare line, never shown
        // on its own (see App\Support\CustomerFare).
        $fare = \App\Support\TicketFare::for($request, $booking, 'Trip Fare');

        $pdf = Pdf::loadView('pdf.cab-voucher', [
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

        $filename = ($booking->booking_code ?? $booking->booking_reference).'-cab-voucher'.$fare['suffix'].'.pdf';

        return $request->boolean('download') ? $pdf->download($filename) : $pdf->stream($filename);
    }

    /**
     * A cab trip on this platform is always one-way, point-to-point — no
     * round-trip concept, same reasoning Bus already established for
     * itself. Merges MOCKCAB-adapter offers with the tenant's own
     * manually-entered CabInventoryItem rows (ownInventoryOffers()), shaped
     * identically so the frontend can't tell the difference.
     *
     * Guest-accessible — "browse without login, login required only to
     * book", same convention as Flights/Hotels/Buses (see
     * FlightBookingController::search()'s docblock): $user is null for an
     * anonymous visitor, and the acting tenant falls back to whichever
     * storefront ResolveTenant matched from the request Host header.
     */
    public function search(Request $request)
    {
        $data = $request->validate([
            'origin' => ['required', 'string', 'max:100'],
            'destination' => ['required', 'string', 'max:100'],
            'travel_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'passengers' => ['nullable', 'integer', 'min:1', 'max:8'],
            ...CabTrip::rules(),
        ]);

        // One way, round trip, multi-stop or airport transfer, with times (Dec 25).
        $trip = CabTrip::from($data, $data['travel_date']);
        $factor = CabTrip::factor($trip, $data['travel_date']);
        $passengerCount = $data['passengers'] ?? 1;
        $user = $request->user();
        $tenant = $user?->tenant ?? app(TenantContext::class)->get();
        $role = $this->markupRoleFor($user);
        $canViewMargin = $user?->hasPermission('pricing.view_margin') ?? false;

        abort_if(! $tenant, 422, 'Unable to resolve which storefront to search against.');

        $searchRequest = new SearchRequest(
            module: Booking::MODULE_CAB,
            origin: $data['origin'],
            destination: $data['destination'],
            departureDate: $data['travel_date'],
            returnDate: $trip['return_date'],
            passengerCount: $passengerCount,
            extra: ['trip' => $trip],
        );

        $offers = $this->orchestrator->search($tenant, $searchRequest);
        array_push($offers, ...$this->ownInventoryOffers($tenant, $data['origin'], $data['destination'], $data['travel_date']));

        $offers = array_map(function (array $item) use ($tenant, $role, $data, $passengerCount, $trip, $factor) {
            // A supplier quotes one leg; the trip may drive it twice or stop on the way.
            if ($factor !== 1.0) {
                $item['net_amount_one_way'] = $item['net_amount'];
                $item['net_amount'] = (string) BigDecimal::of((string) $item['net_amount'])->multipliedBy((string) $factor)->toScale(2, RoundingMode::HALF_UP);
                if (isset($item['included_km'])) {
                    $item['included_km'] = (int) round($item['included_km'] * CabTrip::kmFactor($trip));
                }
            }
            $item['trip_type'] = $trip['trip_type'];
            $item['trip_label'] = CabTrip::label($trip);
            $pricing = $this->markupService->applyMarkup($tenant, Booking::MODULE_CAB, $role, $item['net_amount'], [
                'passenger_count' => $passengerCount,
                'origin' => $data['origin'],
                'destination' => $data['destination'],
                // Cab trips on this platform are domestic point-to-point only.
                'is_international' => false,
                'supplier_code' => $item['supplier_code'] ?? null,
                // Operator / provider specific margin rules (product_codes).
                'carrier' => $item['carrier_or_provider'] ?? ($item['segments'][0]['carrier_or_provider'] ?? null),
            ]);

            return array_merge($item, $pricing);
        }, $offers);

        // Supplier routing: the same product from several suppliers is
        // listed once, at the best price (Admin → Supplier routing).
        $offers = $this->orchestrator->mergeOffers($tenant, Booking::MODULE_CAB, $offers, $canViewMargin);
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
                'origin' => $data['origin'],
                'destination' => $data['destination'],
                'travel_date' => $data['travel_date'],
                'passengers' => $passengerCount,
                'trip' => $trip,
                'can_view_margin' => $canViewMargin,
                'offers' => $offers,
            ],
        ]);
    }

    /**
     * A tenant's own manually-entered cab inventory for this exact origin/
     * destination/date, shaped and merged into the offer list exactly like
     * a real supplier's results — mirrors
     * BusBookingController::ownInventoryOffers() /
     * HotelBookingController::ownInventoryOffers().
     */
    protected function ownInventoryOffers($tenant, string $origin, string $destination, string $travelDate): array
    {
        $tenantId = $tenant?->id;

        $items = CabInventoryItem::query()
            ->where('status', CabInventoryItem::STATUS_ACTIVE)
            ->where('origin', $origin)
            ->where('destination', $destination)
            ->whereDate('travel_date', $travelDate)
            // Own rows always; the master's and network-shared rows only
            // when 'own_inventory' is shared with this account.
            ->tap(fn ($q) => app(\App\Domains\Tenancy\Services\InventoryAccessService::class)->scopeOwnInventory($q, $tenantId))
            ->get();

        return $items->filter->isSellable()->map(fn (CabInventoryItem $item) => $item->toCabOfferArray())->values()->all();
    }

    /**
     * Holds a Booking for the one cab the customer picked — one
     * priceCheck()/holdBooking() supplier round-trip (or the own-inventory
     * equivalent), then persists the Booking + its single BookingSegment +
     * travellers, exactly like BusBookingController::hold() but for a cab
     * ride instead of a bus leg.
     *
     * Populates the voucher metadata (origin/destination/provider_name/
     * car_type/pickup_time/included_km/extra_km_fare) that
     * cab-voucher.blade.php reads directly from the $segment array here, at
     * creation time — built correctly from the start rather than needing
     * the later patch Bus and Hotel's hold() methods required.
     */
    public function hold(Request $request)
    {
        $data = $request->validate([
            'supplier_code' => ['required', 'string'],
            'external_id' => ['required', 'string'],
            'segment' => ['nullable', 'array'],
            'travel_date' => ['required', 'date_format:Y-m-d'],
            'contact_email' => ['nullable', 'email', 'max:191'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            'passengers' => ['required', 'array', 'min:1', 'max:8'],
            'passengers.*.name' => ['required', 'string', 'max:191'],
            'passengers.*.age' => ['required', 'integer', 'min:1', 'max:120'],
            ...CabTrip::rules(),
        ]);
        $trip = CabTrip::from($data, $data['travel_date']);
        $factor = CabTrip::factor($trip, $data['travel_date']);

        $user = $request->user();
        $tenant = $user->tenant;
        $role = $this->markupRoleFor($user);
        $passengerCount = count($data['passengers']);
        $segment = $data['segment'] ?? [];

        if ($data['supplier_code'] === CabInventoryItem::SUPPLIER_CODE) {
            $fareRule = $this->ownInventoryPriceCheck($data['external_id']);
        } else {
            try {
                // Falls back to the next supplier for the same product when
                // this one no longer sells it (Admin → Supplier routing).
                $searched = $this->orchestrator->assertBookable($tenant, Booking::MODULE_CAB, $data['supplier_code'], $data['external_id']);
                // Priced for the date searched.
                if (($searched['departure_date'] ?? $data['travel_date']) !== $data['travel_date']) {
                    return response()->json(['message' => 'The date does not match the option you picked. Please search again.'], 422);
                }
                $routed = $this->orchestrator->priceCheckWithFallback($tenant, $data['supplier_code'], $data['external_id'], Booking::MODULE_CAB);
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
            return response()->json(['message' => 'This cab is no longer available. Please search again.'], 409);
        }

        // The same trip multiplier search used, so checkout charges what the card showed.
        $tripNet = (string) BigDecimal::of($fareRule->confirmedNetAmount)->multipliedBy((string) $factor)->toScale(2, RoundingMode::HALF_UP);

        $pricing = $this->markupService->applyMarkup($tenant, Booking::MODULE_CAB, $role, $tripNet, [
            'passenger_count' => $passengerCount,
            'origin' => $segment['origin'] ?? null,
            'destination' => $segment['destination'] ?? null,
            'is_international' => false,
            'supplier_code' => $data['supplier_code'],
            'carrier' => $segment['carrier_or_provider'] ?? null,
        ]);

        $booking = Booking::create([
            'tenant_id' => $tenant->id,
            'created_by_user_id' => $user->id,
            'channel' => Booking::channelForTenant($tenant),
            'module' => Booking::MODULE_CAB,
            'supplier_code' => $data['supplier_code'],
            'is_international' => false,
            'gross_amount' => $pricing['gross_amount'],
            'supplier_net_amount' => $tripNet,
            'markup_amount' => $pricing['markup_amount'],
            'travel_date_start' => $data['travel_date'],
            'travel_date_end' => $trip['return_date'],
            'passenger_count' => $passengerCount,
            'contact_email' => $data['contact_email'] ?? $user->email,
            'contact_phone' => $data['contact_phone'] ?? $user->phone,
            'metadata' => [
                'group_pricing' => $pricing['group_pricing'] ?? null,
                'origin' => $segment['origin'] ?? null,
                'destination' => $segment['destination'] ?? null,
                'provider_name' => $segment['carrier_or_provider'] ?? null,
                'car_type' => $segment['car_type'] ?? $segment['fare_basis'] ?? null,
                'pickup_time' => $trip['pickup_time'] ? Carbon::parse('2000-01-01 '.$trip['pickup_time'])->format('h:i A') : (isset($segment['departure_at']) ? Carbon::parse($segment['departure_at'])->format('h:i A') : null),
                'trip_type' => $trip['trip_type'],
                'trip_label' => CabTrip::label($trip),
                'return_date' => $trip['return_date'],
                'return_time' => $trip['return_time'],
                'stops' => $trip['stops'] ?: null,
                'airport_direction' => $trip['airport_direction'],
                'included_km' => isset($segment['included_km']) ? (int) round($segment['included_km'] * CabTrip::kmFactor($trip)) : null,
                'extra_km_fare' => $segment['extra_km_fare'] ?? null,
            ],
        ]);

        foreach ($data['passengers'] as $passenger) {
            $booking->passengers()->create([
                'name' => $passenger['name'],
                'age' => $passenger['age'],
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

        if ($data['supplier_code'] === CabInventoryItem::SUPPLIER_CODE) {
            try {
                $hold = $this->ownInventoryHold($data['external_id']);
            } catch (\RuntimeException $e) {
                $this->statusService->transition($booking, Booking::STATUS_FAILED, $user, $e->getMessage());

                return response()->json(['message' => $e->getMessage()], 409);
            }
        } else {
            try {
                $hold = $this->orchestrator->hold($tenant, $data['supplier_code'], $data['external_id'], $data['passengers'], Booking::MODULE_CAB, (string) $fareRule->confirmedNetAmount);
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
     * Confirms payment for a HELD cab booking — wallet, gateway, or a
     * wallet+gateway split — identical logic to
     * BusBookingController::confirm() (no international restriction: a cab
     * booking is never international), minus coupon/ancillary handling this
     * first cut doesn't have.
     */
    public function confirm(Request $request, Booking $booking)
    {
        $user = $request->user();
        abort_unless($booking->module === Booking::MODULE_CAB, 404);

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
     * BusBookingController::payGateway() exactly, minus coupons.
     */
    public function payGateway(Request $request, Booking $booking)
    {
        $user = $request->user();
        abort_unless($booking->module === Booking::MODULE_CAB, 404);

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
     * awards. Mirrors BusBookingController::finalizeTicketing(), minus the
     * multi-leg loop (a cab booking has exactly one supplier ref).
     */
    protected function finalizeTicketing(Booking $booking, User $user)
    {
        if ($booking->supplier_code === CabInventoryItem::SUPPLIER_CODE) {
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
        $this->statusService->transition($booking, Booking::STATUS_TICKETED, $user, 'Supplier confirmation received.');

        $this->cashbackService->applyCashback($booking, $user);
        $this->commissionService->applyCommission($booking);

        return new BookingResource($booking->fresh(['passengers', 'segments']));
    }

    protected function ownCabInventoryItemFromExternalId(string $externalId): CabInventoryItem
    {
        $id = (int) str_replace('inv-', '', $externalId);

        // Only stock this account may sell (see InventoryAccessService).
        return CabInventoryItem::query()
            ->tap(fn ($q) => app(\App\Domains\Tenancy\Services\InventoryAccessService::class)->scopeOwnInventory($q, app(\App\Domains\Tenancy\Services\TenantContext::class)->id()))
            ->findOrFail($id);
    }

    protected function ownInventoryPriceCheck(string $externalId): FareRuleResult
    {
        $item = $this->ownCabInventoryItemFromExternalId($externalId);

        return new FareRuleResult(
            isStillAvailable: $item->isSellable(),
            confirmedNetAmount: (string) $item->net_price,
            isRefundable: (bool) $item->is_refundable,
        );
    }

    protected function ownInventoryHold(string $externalId): BookingHoldResult
    {
        $item = $this->ownCabInventoryItemFromExternalId($externalId);

        if (! $item->isSellable()) {
            throw new \RuntimeException('This own-inventory cab is no longer available.');
        }

        if ($item->capacity !== null) {
            $updated = CabInventoryItem::query()
                ->where('id', $item->id)
                ->where('capacity', '>', 0)
                ->decrement('capacity');

            if (! $updated) {
                throw new \RuntimeException('This own-inventory cab just sold out.');
            }
        }

        return new BookingHoldResult(
            supplierBookingRef: CabInventoryItem::SUPPLIER_CODE.'-'.$item->id.'-'.uniqid(),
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
     * BusBookingController::show().
     */
    public function show(Request $request, Booking $booking)
    {
        abort_unless($booking->module === Booking::MODULE_CAB, 404);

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
