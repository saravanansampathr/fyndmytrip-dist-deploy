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

    public function priceCheck(Tenant $tenant, string $supplierCode, string $externalId): FareRuleResult
    {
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

    public function hold(Tenant $tenant, string $supplierCode, string $externalId, array $passengers): BookingHoldResult
    {
        try {
            return $this->holdWith($tenant, $supplierCode, $externalId, $passengers);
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
                    $fare = $this->priceCheck($tenant, $alt['supplier_code'], $alt['external_id']);
                    if (! $fare->isStillAvailable || ($ceiling !== null && BigDecimal::of($fare->confirmedNetAmount)->isGreaterThan($ceiling))) {
                        continue;
                    }
                    $hold = $this->holdWith($tenant, $alt['supplier_code'], $alt['external_id'], $passengers);
                } catch (SupplierException) {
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

    protected function holdWith(Tenant $tenant, string $supplierCode, string $externalId, array $passengers): BookingHoldResult
    {
        [$adapter, $credentials] = $this->resolveAdapterAndCredentials($tenant, $supplierCode);

        $result = $adapter->holdBooking($externalId, $passengers, $credentials);
        $offer = $this->rememberedMockOffer($supplierCode, $externalId);

        return $offer === null ? $result : new BookingHoldResult(
            supplierBookingRef: $result->supplierBookingRef,
            holdExpiresAt: $result->holdExpiresAt,
            netAmount: $offer['net_amount'],
        );
    }

    /**
     * priceCheck() with supplier fallback: when the supplier the customer's
     * offer came from no longer sells it (error or sold out), the same
     * product from the next supplier is used instead — the cheapest one
     * first, and only while its sell price is at most
     * max_fallback_increase_pct above what the customer saw. The caller
     * books whatever supplier/offer comes back.
     */
    public function priceCheckWithFallback(Tenant $tenant, string $supplierCode, string $externalId): RoutedFare
    {
        $error = null;
        $fare = null;
        try {
            $fare = $this->priceCheck($tenant, $supplierCode, $externalId);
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
                    $altFare = $this->priceCheck($tenant, $alt['supplier_code'], $alt['external_id']);
                } catch (SupplierException) {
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

        return $adapter->confirmBooking($supplierBookingRef, $credentials);
    }

    /** The supplier's own view of a booking (used to check if it was ticketed after all). */
    public function retrieve(Tenant $tenant, string $supplierCode, string $supplierBookingRef): array
    {
        [$adapter, $credentials] = $this->resolveAdapterAndCredentials($tenant, $supplierCode);

        return $adapter->retrieveBooking($supplierBookingRef, $credentials);
    }

    public function cancel(Tenant $tenant, string $supplierCode, string $supplierBookingRef): bool
    {
        [$adapter, $credentials] = $this->resolveAdapterAndCredentials($tenant, $supplierCode);

        return $adapter->cancelBooking($supplierBookingRef, $credentials);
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

        return [$this->resolveAdapter($supplierCode), $config?->credentials_encrypted ?? []];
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
