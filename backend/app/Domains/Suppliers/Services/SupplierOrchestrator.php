<?php

namespace App\Domains\Suppliers\Services;

use App\Domains\Suppliers\Contracts\SupplierAdapterInterface;
use App\Domains\Suppliers\DTOs\BookingConfirmResult;
use App\Domains\Suppliers\DTOs\BookingHoldResult;
use App\Domains\Suppliers\DTOs\FareRuleResult;
use App\Domains\Suppliers\DTOs\RoutedFare;
use App\Domains\Suppliers\DTOs\SearchRequest;
use App\Domains\Suppliers\DTOs\SupplierBalance;
use App\Domains\Suppliers\Exceptions\SupplierException;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\SupplierRoutingPolicy;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Domains\Tenancy\Models\Tenant;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Fans a single customer search out to every supplier enabled for the
 * tenant (in parallel in a real deployment via queued jobs; sequentially
 * here since this is the launch-stage in-house router described as Stage 1
 * of the Payments module specification's Payment Orchestration Layer
 * section — the same "simple priority-list routing + circuit-breaker
 * health checks" pattern applied to suppliers rather than gateways),
 * merges and ranks results, and resolves which supplier configuration
 * (tenant-owned, or the Master platform default) services a given booking.
 *
 * See Master Brief §6 and System Architecture Document (Supplier
 * Orchestrator, circuit breaker, Redis-cached search results).
 */
class SupplierOrchestrator
{
    /**
     * Per request: the supplier fare confirmed by priceCheck(), so a hold
     * that has to move to another supplier never costs more than that.
     *
     * @var array<string, string>
     */
    protected array $confirmedNets = [];

    /** @var array<string, array> routing notes by "SUPPLIER|external id" */
    protected array $routingNotes = [];

    public function __construct(
        protected CircuitBreaker $circuitBreaker,
        protected ?SupplierRoutingService $routing = null,
    ) {
        $this->routing ??= app(SupplierRoutingService::class);
    }

    /** Whether this supplier's adapter can search and book this service today. */
    public static function isIntegrated(Supplier $supplier, string $module): bool
    {
        $integrated = config('suppliers.integrated_modules.'.$supplier->code);
        if ($integrated === null) {
            return in_array($module, (array) $supplier->supported_modules, true);
        }

        return in_array($module, (array) $integrated, true);
    }

    public function routing(): SupplierRoutingService
    {
        return $this->routing;
    }

    /**
     * @return array<int, array<string, mixed>> search results as arrays,
     *         price-ascending, each tagged with the supplier_code that
     *         produced it so the caller can pass it straight back into
     *         hold()/confirm() once the customer picks one.
     */
    public function search(Tenant $tenant, SearchRequest $request): array
    {
        $cacheKey = $this->searchCacheKey($tenant, $request);

        return Cache::remember($cacheKey, now()->addSeconds((int) config('suppliers.search_cache_ttl_seconds')), function () use ($tenant, $request) {
            $chain = $this->tenantChain($tenant);
            $policy = $this->routing->policyFor($chain, $request->module);
            // Supplier routing: only the suppliers switched on for this
            // service, in routing order (Admin → Supplier routing).
            $configs = $this->routing->orderConfigs($policy, $this->resolveActiveConfigs($tenant, $request->module));
            $merged = [];

            foreach ($configs as $config) {
                $supplierCode = $config->supplier->code;

                // A service whose API integration is not built yet for this
                // supplier (waiting for its docs) is never asked.
                if (! self::isIntegrated($config->supplier, $request->module)) {
                    continue;
                }

                if ($this->circuitBreaker->isOpen($supplierCode)) {
                    Log::info("Supplier orchestrator: skipping {$supplierCode}, circuit open.");

                    continue;
                }

                $started = microtime(true);
                $kept = 0;
                try {
                    $adapter = $this->resolveAdapter($supplierCode);
                    $items = $adapter->searchAvailability($request, $config->credentials_encrypted ?? []);
                    $this->circuitBreaker->recordSuccess($supplierCode);

                    foreach ($items as $item) {
                        $row = $item->toArray();
                        // Airline rules of this supplier (only / never these airlines).
                        if (! $this->routing->allowsOffer($policy, $supplierCode, $row)) {
                            continue;
                        }
                        $this->rememberMockOffer($supplierCode, $row);
                        $this->rememberOffer($request, $supplierCode, $row);
                        $merged[] = $row;
                        $kept++;
                    }
                    $this->routing->recordSearch($policy['owner_tenant_id'], $request->module, $supplierCode, (int) ((microtime(true) - $started) * 1000), $kept, false);
                } catch (SupplierException $e) {
                    $this->circuitBreaker->recordFailure($supplierCode);
                    $this->routing->recordSearch($policy['owner_tenant_id'], $request->module, $supplierCode, (int) ((microtime(true) - $started) * 1000), 0, true);
                    Log::warning("Supplier orchestrator: {$supplierCode} search failed: {$e->getMessage()}");
                }

                // Failover: the next supplier is asked only when this one
                // failed or had nothing.
                if ($policy['mode'] === SupplierRoutingPolicy::MODE_FAILOVER && $kept > 0) {
                    break;
                }
            }

            usort($merged, fn ($a, $b) => $a['net_amount'] <=> $b['net_amount']);

            return $merged;
        });
    }

    public function priceCheck(Tenant $tenant, string $supplierCode, string $externalId, ?string $module = null): FareRuleResult
    {
        if ($module !== null) {
            $this->assertBookable($tenant, $module, $supplierCode, $externalId);
        }
        [$adapter, $credentials] = $this->resolveAdapterAndCredentials($tenant, $supplierCode);

        $result = $adapter->priceCheck($externalId, $credentials);
        $offer = $this->rememberedMockOffer($supplierCode, $externalId);

        if ($offer === null) {
            $this->confirmedNets[strtoupper($supplierCode).'|'.$externalId] = $result->confirmedNetAmount;

            return $result;
        }
        $this->confirmedNets[strtoupper($supplierCode).'|'.$externalId] = (string) $offer['net_amount'];

        return new FareRuleResult(
            isStillAvailable: $result->isStillAvailable,
            confirmedNetAmount: $offer['net_amount'],
            isRefundable: $offer['is_refundable'] ?? $result->isRefundable,
            rules: $result->rules,
            taxBreakup: $adapter instanceof \App\Domains\Suppliers\Adapters\MockFlightSupplierAdapter
                ? \App\Domains\Suppliers\Adapters\MockFlightSupplierAdapter::mockTaxes((float) $offer['net_amount'])
                : $result->taxBreakup,
        );
    }

    /**
     * @param  string|null  $module  the service being booked: the offer must
     *                               come from a search for it (see assertBookable())
     * @param  string|null  $maxNet  what this booking was priced at (supplier
     *                               cost for every traveller). A supplier that
     *                               answers the hold with a higher amount would
     *                               take more from our prepaid balance than the
     *                               customer pays, so that hold is released and
     *                               refused.
     */
    public function hold(Tenant $tenant, string $supplierCode, string $externalId, array $passengers, ?string $module = null, ?string $maxNet = null): BookingHoldResult
    {
        try {
            return $this->holdWith($tenant, $supplierCode, $externalId, $passengers, $module, $maxNet);
        } catch (SupplierException $e) {
            // Fallback: the same product from the next supplier, but only
            // for no more than the fare this booking was priced at (the
            // customer's price is already fixed at this point).
            $entry = $this->routing->alternativesFor($supplierCode, $externalId);
            if (! $entry || ! $entry['fallback_enabled']) {
                throw $e;
            }
            $ceiling = $this->confirmedNets[strtoupper($supplierCode).'|'.$externalId] ?? $entry['net_amount'];

            foreach ($entry['alternatives'] as $alt) {
                if ($this->circuitBreaker->isOpen($alt['supplier_code'])) {
                    continue;
                }
                try {
                    $fare = $this->priceCheck($tenant, $alt['supplier_code'], $alt['external_id'], $module);
                    if (! $fare->isStillAvailable || ($ceiling !== null && BigDecimal::of($fare->confirmedNetAmount)->isGreaterThan($ceiling))) {
                        continue;
                    }
                    $hold = $this->holdWith($tenant, $alt['supplier_code'], $alt['external_id'], $passengers, $module, $maxNet);
                } catch (SupplierException|\Symfony\Component\HttpKernel\Exception\HttpException) {
                    continue;
                }

                $this->noteFallback($tenant, $entry, $supplierCode, $alt['supplier_code'], $alt['external_id'], 'Hold failed at '.$supplierCode.': '.$e->getMessage());

                return new BookingHoldResult(
                    supplierBookingRef: $hold->supplierBookingRef,
                    holdExpiresAt: $hold->holdExpiresAt,
                    netAmount: $hold->netAmount,
                    supplierCode: $alt['supplier_code'],
                    externalId: $alt['external_id'],
                );
            }

            throw $e;
        }
    }

    protected function holdWith(Tenant $tenant, string $supplierCode, string $externalId, array $passengers, ?string $module = null, ?string $maxNet = null): BookingHoldResult
    {
        if ($module !== null) {
            $this->assertBookable($tenant, $module, $supplierCode, $externalId);
        }
        [$adapter, $credentials] = $this->resolveAdapterAndCredentials($tenant, $supplierCode);

        // Timed for the booking activity trail (supplier response time).
        $result = \App\Domains\BookingAccounts\Services\SupplierCallRecorder::time('hold', $supplierCode, $tenant->id, null, $externalId,
            fn () => $adapter->holdBooking($externalId, $passengers, $credentials), fn ($r) => $r->supplierBookingRef);
        $offer = $this->rememberedMockOffer($supplierCode, $externalId);
        if ($offer !== null) {
            $result = new BookingHoldResult(
                supplierBookingRef: $result->supplierBookingRef,
                holdExpiresAt: $result->holdExpiresAt,
                netAmount: $offer['net_amount'],
            );
        }

        $this->guardHoldPrice($tenant, $adapter, $credentials, $supplierCode, $result, $maxNet);

        return $result;
    }

    /**
     * The supplier held the booking for more than we priced it at (its fare
     * went up between the price check and the hold). Ticketing it would
     * take the higher amount from our prepaid supplier balance while the
     * customer pays the old price, so the hold is released and refused.
     */
    protected function guardHoldPrice(Tenant $tenant, SupplierAdapterInterface $adapter, array $credentials, string $supplierCode, BookingHoldResult $hold, ?string $maxNet): void
    {
        if ($maxNet === null || $hold->netAmount === null || $hold->netAmount === '' || ! is_numeric($hold->netAmount)) {
            return;
        }
        $tolerance = (string) config('suppliers.hold_price_tolerance', '1.00');
        if (! BigDecimal::of($hold->netAmount)->isGreaterThan(BigDecimal::of($maxNet)->plus($tolerance))) {
            return;
        }
        try {
            $adapter->cancelBooking($hold->supplierBookingRef, $credentials);
        } catch (\Throwable $e) {
            Log::warning("Supplier {$supplierCode}: could not release over-priced hold {$hold->supplierBookingRef}: {$e->getMessage()}");
        }
        \App\Support\Security\SecurityEvents::record('hold_price_rise', [
            'supplier' => $supplierCode, 'ref' => $hold->supplierBookingRef, 'priced' => $maxNet, 'held' => $hold->netAmount,
        ], request()?->user()?->id, $tenant->id);

        throw new SupplierException($supplierCode, "Hold amount {$hold->netAmount} is above the priced {$maxNet}; hold released.", SupplierException::PRICE_CHANGED);
    }

    /**
     * Before any money-related supplier call for a booking: the offer must
     * be one a search for this same service returned (so its price, airline,
     * route, hotel and dates come from the supplier, not from the browser),
     * from a supplier connection that is switched on for this account and
     * service, allowed by Supplier routing, and whose integration is built.
     * Anything else is refused with 409 and logged as a security event.
     *
     * @return array<string, mixed> the remembered search offer
     */
    public function assertBookable(Tenant $tenant, string $module, string $supplierCode, string $externalId): array
    {
        $refuse = function (string $why) use ($tenant, $module, $supplierCode, $externalId) {
            \App\Support\Security\SecurityEvents::record('offer_refused', [
                'why' => $why, 'module' => $module, 'supplier' => $supplierCode, 'offer' => mb_substr($externalId, 0, 80),
            ], request()?->user()?->id, $tenant->id);
            abort(409, 'This fare is no longer available. Please search again.');
        };

        $offer = $this->searchedOffer($supplierCode, $externalId);
        if (! $offer || ($offer['module'] ?? null) !== $module) {
            $refuse($offer ? 'wrong_service' : 'not_searched');
        }

        $supplier = Supplier::query()->where('code', $supplierCode)->first();
        if (! $supplier || ! config("suppliers.adapters.{$supplierCode}")) {
            $refuse('unknown_supplier');
        }
        if (! self::isIntegrated($supplier, $module) || ! in_array($module, (array) $supplier->supported_modules, true)) {
            $refuse('not_for_service');
        }

        $config = $this->resolveConfigForSupplier($tenant, $supplierCode);
        if (! $config) {
            $refuse('not_connected');
        }

        $policy = $this->routing->policyFor($this->tenantChain($tenant), $module);
        if ($this->routing->orderConfigs($policy, collect([$config->setRelation('supplier', $supplier)]))->isEmpty()
            || ! $this->routing->allowsOffer($policy, $supplierCode, $offer['row'] ?? [])) {
            $refuse('routing_off');
        }

        return $offer;
    }

    /**
     * Every offer a search returned, kept server-side for a few hours so a
     * hold can be checked against it: the service it was for, the route /
     * city and dates searched, how many travellers, and the supplier's own
     * row (price, airline, flight number, hotel, bus type, segments...).
     */
    protected function rememberOffer(SearchRequest $request, string $supplierCode, array $row): void
    {
        if (empty($row['external_id'])) {
            return;
        }
        Cache::put($this->offerKey($supplierCode, (string) $row['external_id']), [
            'module' => $request->module,
            'origin' => $request->origin,
            'destination' => $request->destination,
            'departure_date' => $request->departureDate,
            'return_date' => $request->returnDate,
            'passenger_count' => $request->passengerCount,
            'row' => $row,
        ], now()->addMinutes((int) config('suppliers.offer_memory_minutes', 360)));
    }

    /** @return array<string, mixed>|null what search returned for this offer */
    public function searchedOffer(string $supplierCode, string $externalId): ?array
    {
        $offer = Cache::get($this->offerKey($supplierCode, $externalId));

        return is_array($offer) ? $offer : null;
    }

    /**
     * The booking details of an offer as the supplier returned them, laid
     * over whatever the browser sent: route, airline, flight number,
     * hotel, room, bus type, times... The browser's copy is only used for
     * fields the supplier did not give.
     *
     * @return array<string, mixed>
     */
    public function trustedSegment(string $supplierCode, string $externalId, array $clientSegment = []): array
    {
        $offer = $this->searchedOffer($supplierCode, $externalId);
        if (! $offer) {
            return $clientSegment;
        }
        $row = $offer['row'] ?? [];
        $first = $row['segments'][0] ?? [];
        // Supplier segments in our own shape (mock and own adapters) are
        // used as they are; raw supplier shapes are not.
        $first = is_array($first) && (array_key_exists('origin', $first) || array_key_exists('carrier_or_provider', $first)) ? $first : [];

        $fromRow = array_intersect_key($row, array_flip(self::TRUSTED_ROW_FIELDS));
        $trusted = array_filter($first + $fromRow + [
            'origin' => $offer['origin'] ?? null,
            'destination' => $offer['destination'] ?? null,
        ], fn ($v) => $v !== null && $v !== '' && $v !== []);

        return array_merge($clientSegment, $trusted);
    }

    /**
     * Normalised flight segments of a searched offer (for printing and
     * margin rules), or null when the supplier's own shape is not ours.
     *
     * @return array<int, array<string, mixed>>|null
     */
    public function trustedSegments(string $supplierCode, string $externalId): ?array
    {
        $offer = $this->searchedOffer($supplierCode, $externalId);
        $segments = $offer['row']['segments'] ?? null;
        if (! is_array($segments) || $segments === []) {
            return null;
        }
        foreach ($segments as $seg) {
            if (! is_array($seg) || ! array_key_exists('origin', $seg)) {
                return null;
            }
        }

        return array_values($segments);
    }

    /** Offer row fields that describe what is being sold. */
    public const TRUSTED_ROW_FIELDS = [
        'carrier_or_provider', 'fare_basis', 'flight_number', 'aircraft_type', 'cabin_class', 'stops', 'layover_city',
        'duration_minutes', 'baggage_allowance_kg', 'meal_included', 'bus_type', 'boarding_point', 'dropping_point',
        'star_rating', 'meal_plan', 'nights', 'car_type', 'included_km', 'extra_km_fare', 'coverage_amount',
        'policy_term_days', 'ship_name', 'is_ac', 'seat_type', 'bus_brand', 'seats_available', 'is_refundable',
    ];

    protected function offerKey(string $supplierCode, string $externalId): string
    {
        return 'supplier-offer:'.strtoupper($supplierCode).':'.sha1($externalId);
    }

    /**
     * priceCheck() with supplier fallback: when the supplier the customer's
     * offer came from no longer sells it (error or sold out), the same
     * product from the next supplier is used instead — the cheapest one
     * first, and only while its sell price is at most
     * max_fallback_increase_pct above what the customer saw. The caller
     * books whatever supplier/offer comes back.
     */
    public function priceCheckWithFallback(Tenant $tenant, string $supplierCode, string $externalId, ?string $module = null): RoutedFare
    {
        if ($module !== null) {
            // The customer's own offer must be genuine before any fallback.
            $this->assertBookable($tenant, $module, $supplierCode, $externalId);
        }
        $error = null;
        $fare = null;
        try {
            $fare = $this->priceCheck($tenant, $supplierCode, $externalId, $module);
            if ($fare->isStillAvailable) {
                return new RoutedFare($supplierCode, $externalId, $fare);
            }
        } catch (SupplierException $e) {
            $error = $e;
        }

        $entry = $this->routing->alternativesFor($supplierCode, $externalId);
        if ($entry && $entry['fallback_enabled']) {
            $limit = BigDecimal::of($entry['gross_amount'])
                ->multipliedBy(BigDecimal::of('100')->plus($entry['max_fallback_increase_pct'] ?? '0'))
                ->dividedBy('100', 2, RoundingMode::HALF_UP);

            foreach ($entry['alternatives'] as $alt) {
                if (BigDecimal::of($alt['gross_amount'])->isGreaterThan($limit) || $this->circuitBreaker->isOpen($alt['supplier_code'])) {
                    continue;
                }
                try {
                    $altFare = $this->priceCheck($tenant, $alt['supplier_code'], $alt['external_id'], $module);
                } catch (SupplierException|\Symfony\Component\HttpKernel\Exception\HttpException) {
                    continue;
                }
                if (! $altFare->isStillAvailable) {
                    continue;
                }
                $reason = $error ? 'Price check failed at '.$supplierCode.': '.$error->getMessage() : $supplierCode.' no longer had this fare.';
                $this->noteFallback($tenant, $entry, $supplierCode, $alt['supplier_code'], $alt['external_id'], $reason);

                return new RoutedFare($alt['supplier_code'], $alt['external_id'], $altFare, $supplierCode, $reason);
            }
        }

        if ($error) {
            throw $error;
        }

        return new RoutedFare($supplierCode, $externalId, $fare);
    }

    protected function noteFallback(Tenant $tenant, array $entry, string $from, string $to, string $externalId, string $reason): void
    {
        Log::warning("Supplier routing: fell back from {$from} to {$to}. {$reason}");
        $this->routingNotes[strtoupper($to).'|'.$externalId] = [
            'fell_back_from' => $from,
            'reason' => mb_substr($reason, 0, 300),
            'comparison' => $entry['comparison'] ?? [],
        ];
        $policy = $this->routing->policyFor($this->tenantChain($tenant), $entry['module']);
        $this->routing->recordFallback($policy['owner_tenant_id'], $entry['module'], $from);
    }

    /**
     * What to keep on the booking about how its supplier was chosen: the
     * supplier, the other suppliers' prices for the same product at search
     * time, and whether it fell back from another supplier.
     */
    public function routingNote(string $supplierCode, string $externalId): ?array
    {
        $note = $this->routingNotes[strtoupper($supplierCode).'|'.$externalId] ?? null;
        $entry = $this->routing->alternativesFor($supplierCode, $externalId);
        if (! $note && ! $entry) {
            return null;
        }

        return array_filter([
            'supplier_code' => $supplierCode,
            'fell_back_from' => $note['fell_back_from'] ?? null,
            'reason' => $note['reason'] ?? null,
            'comparison' => $note['comparison'] ?? ($entry['comparison'] ?? []),
            'at' => now()->toIso8601String(),
        ], fn ($v) => $v !== null && $v !== []);
    }

    /**
     * After a hold: when it was made with another supplier (fallback), move
     * the booking to that supplier, and keep the routing note on it.
     */
    public function stampRouting(\App\Domains\Booking\Models\Booking $booking, BookingHoldResult $hold, string $supplierCode, string $externalId): void
    {
        $code = $hold->supplierCode ?? $supplierCode;
        $ext = $hold->externalId ?? $externalId;
        $note = $this->routingNote($code, $ext);
        $changes = [];
        if ($code !== $booking->supplier_code) {
            $changes['supplier_code'] = $code;
        }
        if ($note) {
            $changes['metadata'] = array_merge($booking->metadata ?? [], ['supplier_routing' => $note]);
        }
        if ($changes) {
            $booking->forceFill($changes)->save();
        }
    }

    /**
     * List each product once across suppliers (see SupplierRoutingService::merge()).
     *
     * @param  array<int, array<string, mixed>>  $offers  priced offers
     * @return array<int, array<string, mixed>>
     */
    public function mergeOffers(Tenant $tenant, string $module, array $offers, bool $showSuppliers = false): array
    {
        try {
            return $this->routing->merge($this->tenantChain($tenant), $module, $offers, $showSuppliers);
        } catch (\Throwable $e) {
            // Never lose search results over the comparison.
            report($e);

            return $offers;
        }
    }

    /**
     * The demo MOCK* adapters are stateless: their priceCheck()/holdBooking()
     * derive a price from a hash of the offer id that has nothing to do with
     * the price the same offer showed in search, so the amount charged at
     * checkout never matched the results page (e.g. ₹4,533 shown, ₹5,664
     * charged). A real supplier re-quotes the fare it actually returned, so
     * for the mock suppliers only, remember each offer's net price and
     * refundability at search time and re-confirm exactly that.
     */
    protected function rememberMockOffer(string $supplierCode, array $row): void
    {
        if (! str_starts_with(strtoupper($supplierCode), 'MOCK') || empty($row['external_id'])) {
            return;
        }

        Cache::put($this->mockOfferKey($supplierCode, $row['external_id']), [
            'net_amount' => (string) $row['net_amount'],
            'is_refundable' => $row['is_refundable'] ?? null,
        ], now()->addHours(6));
    }

    /** @return array{net_amount: string, is_refundable: ?bool}|null */
    protected function rememberedMockOffer(string $supplierCode, string $externalId): ?array
    {
        if (! str_starts_with(strtoupper($supplierCode), 'MOCK')) {
            return null;
        }

        return Cache::get($this->mockOfferKey($supplierCode, $externalId));
    }

    protected function mockOfferKey(string $supplierCode, string $externalId): string
    {
        return 'mock-offer:'.strtoupper($supplierCode).':'.$externalId;
    }

    public function confirm(Tenant $tenant, string $supplierCode, string $supplierBookingRef): BookingConfirmResult
    {
        [$adapter, $credentials] = $this->resolveAdapterAndCredentials($tenant, $supplierCode);

        return \App\Domains\BookingAccounts\Services\SupplierCallRecorder::time('confirm', $supplierCode, $tenant->id, $supplierBookingRef, null,
            fn () => $adapter->confirmBooking($supplierBookingRef, $credentials));
    }

    /** The supplier's own view of a booking (used to check if it was ticketed after all). */
    public function retrieve(Tenant $tenant, string $supplierCode, string $supplierBookingRef): array
    {
        [$adapter, $credentials] = $this->resolveAdapterAndCredentials($tenant, $supplierCode);

        return \App\Domains\BookingAccounts\Services\SupplierCallRecorder::time('retrieve', $supplierCode, $tenant->id, $supplierBookingRef, null,
            fn () => $adapter->retrieveBooking($supplierBookingRef, $credentials));
    }

    public function cancel(Tenant $tenant, string $supplierCode, string $supplierBookingRef): bool
    {
        [$adapter, $credentials] = $this->resolveAdapterAndCredentials($tenant, $supplierCode);

        return \App\Domains\BookingAccounts\Services\SupplierCallRecorder::time('cancel', $supplierCode, $tenant->id, $supplierBookingRef, null,
            fn () => $adapter->cancelBooking($supplierBookingRef, $credentials));
    }

    /**
     * An amendment call (charges, submit or details) for a supplier whose API
     * takes amendments; null when it does not (the desk then emails the
     * supplier or staff do it by hand).
     */
    public function amendment(Tenant $tenant, string $supplierCode, string $op, string $supplierBookingRef, array $args = []): ?array
    {
        [$adapter, $credentials] = $this->resolveAdapterAndCredentials($tenant, $supplierCode);
        if (! $adapter instanceof \App\Domains\Suppliers\Contracts\SupportsAmendments) {
            return null;
        }
        if ($op !== 'details' && ! $adapter->supportsAmendment($supplierBookingRef, (string) ($args['type'] ?? ''))) {
            return null;
        }

        return \App\Domains\BookingAccounts\Services\SupplierCallRecorder::time('amendment_'.$op, $supplierCode, $tenant->id, $supplierBookingRef, null, fn () => match ($op) {
            'charges' => $adapter->amendmentCharges($supplierBookingRef, $credentials, (string) $args['type'], (array) ($args['scope'] ?? [])),
            'submit' => $adapter->submitAmendment($supplierBookingRef, $credentials, (string) $args['type'], (array) ($args['scope'] ?? []), (string) ($args['remarks'] ?? '')),
            'details' => $adapter->amendmentDetails($supplierBookingRef, $credentials, (string) $args['amendment_id']),
            default => throw new \InvalidArgumentException("Unknown amendment call {$op}."),
        });
    }

    /** Whether this supplier's API can take this amendment type for this booking. */
    public function supportsAmendment(Tenant $tenant, string $supplierCode, string $supplierBookingRef, string $type): bool
    {
        try {
            [$adapter] = $this->resolveAdapterAndCredentials($tenant, $supplierCode);
        } catch (\Throwable) {
            return false;
        }

        return $adapter instanceof \App\Domains\Suppliers\Contracts\SupportsAmendments && $adapter->supportsAmendment($supplierBookingRef, $type);
    }

    public function balance(Tenant $tenant, string $supplierCode): SupplierBalance
    {
        [$adapter, $credentials] = $this->resolveAdapterAndCredentials($tenant, $supplierCode);

        return $adapter->getSupplierAccountBalance($credentials);
    }

    /**
     * @return array{0: SupplierAdapterInterface, 1: array}
     */
    protected function resolveAdapterAndCredentials(Tenant $tenant, string $supplierCode): array
    {
        $config = $this->resolveConfigForSupplier($tenant, $supplierCode);
        if (! $config) {
            // Never call a supplier that is not connected and switched on
            // for this account (a switched-off or demo supplier included).
            throw new SupplierException($supplierCode, "Supplier {$supplierCode} is not connected or is switched off for this account.");
        }

        return [$this->resolveAdapter($supplierCode), $config->credentials_encrypted ?? []];
    }

    /**
     * The supplier connections a search for this account fans out to: the
     * account's own contracts first, then those of each account above it
     * (its white-label partner, then the master), nearest first per
     * supplier. Connections that come from above are used only when that
     * inventory is shared with the account (Accounts & inventory).
     *
     * @return \Illuminate\Support\Collection<int, TenantSupplierConfig>
     */
    protected function resolveActiveConfigs(Tenant $tenant, string $module): \Illuminate\Support\Collection
    {
        $access = app(\App\Domains\Tenancy\Services\InventoryAccessService::class);
        $picked = collect();

        foreach ($this->tenantChain($tenant) as $depth => $owner) {
            $configs = TenantSupplierConfig::withoutTenantScope()
                ->where('tenant_id', $owner->id)
                ->where('is_active', true)
                ->whereHas('supplier', fn ($q) => $q->whereJsonContains('supported_modules', $module))
                ->with('supplier')
                ->orderBy('priority_order')
                ->get();

            foreach ($configs as $config) {
                $code = $config->supplier->code;
                if ($picked->has($code)) {
                    continue;
                }
                if ($depth > 0 && ! $access->allows($tenant, $code)) {
                    continue;
                }
                $picked->put($code, $config);
            }
        }

        return $picked->values();
    }

    /** The supplier connections this account can use for a service (own and shared). */
    public function availableConfigs(Tenant $tenant, string $module): \Illuminate\Support\Collection
    {
        return $this->resolveActiveConfigs($tenant, $module);
    }

    protected function resolveConfigForSupplier(Tenant $tenant, string $supplierCode): ?TenantSupplierConfig
    {
        $supplier = Supplier::query()->where('code', $supplierCode)->first();

        if (! $supplier) {
            return null;
        }

        foreach ($this->tenantChain($tenant) as $depth => $owner) {
            $config = TenantSupplierConfig::withoutTenantScope()
                ->where('tenant_id', $owner->id)
                ->where('supplier_id', $supplier->id)
                ->where('is_active', true)
                ->first();

            if (! $config) {
                continue;
            }
            if ($depth > 0 && ! app(\App\Domains\Tenancy\Services\InventoryAccessService::class)->allows($tenant, $supplierCode)) {
                abort(403, 'This inventory is not available for your account.');
            }

            return $config;
        }

        return null;
    }

    /**
     * The account, the accounts above it, and the master last (also when
     * an account is not linked to it, as before).
     *
     * @return array<int, Tenant>
     */
    public function tenantChain(Tenant $tenant): array
    {
        $chain = [];
        $ids = [];
        for ($t = $tenant; $t && count($chain) < 12; $t = $t->parent_tenant_id ? Tenant::query()->find($t->parent_tenant_id) : null) {
            if (isset($ids[$t->id])) {
                break;
            }
            $chain[] = $t;
            $ids[$t->id] = true;
        }

        $master = Tenant::query()->where('type', Tenant::TYPE_MASTER)->first();
        if ($master && ! isset($ids[$master->id])) {
            $chain[] = $master;
        }

        return $chain;
    }

    protected function resolveAdapter(string $supplierCode): SupplierAdapterInterface
    {
        $adapterClass = config("suppliers.adapters.{$supplierCode}");

        if (! $adapterClass) {
            throw new SupplierException($supplierCode, "No adapter registered for supplier code '{$supplierCode}'.");
        }

        return app($adapterClass);
    }

    protected function searchCacheKey(Tenant $tenant, SearchRequest $request): string
    {
        return implode(':', [
            'supplier_search',
            $tenant->id,
            'v'.app(\App\Domains\Tenancy\Services\InventoryAccessService::class)->version(),
            'r'.$this->routing->version(),
            md5(json_encode($request->extra)),
            $request->module,
            $request->origin,
            $request->destination,
            $request->departureDate,
            $request->returnDate ?? '-',
            $request->passengerCount,
        ]);
    }
}
