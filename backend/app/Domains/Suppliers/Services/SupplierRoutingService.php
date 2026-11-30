<?php

namespace App\Domains\Suppliers\Services;

use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\SupplierRoute;
use App\Domains\Suppliers\Models\SupplierRoutingPolicy;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Domains\Tenancy\Models\Tenant;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Multi-supplier routing: which suppliers serve which service, in what
 * order, and how their offers are combined (Admin → Supplier routing).
 *
 * Modes (per account and service):
 * - lowest_price (default): ask every supplier switched on for the
 *   service; when two suppliers sell the same product (OfferMatcher), list
 *   it once at the lowest sell price (after margin) and book it with that
 *   supplier.
 * - priority: ask every supplier, but when two sell the same product, book
 *   it with the higher-priority supplier even if another is cheaper.
 * - failover: ask only the first supplier; ask the next one only when it
 *   fails or has nothing.
 *
 * The routing of the nearest account that has set one applies (a
 * white-label partner's own, else FyndMyTrip's). A supplier connected
 * later, with no row yet, is used after the ones listed.
 */
class SupplierRoutingService
{
    public const VERSION_KEY = 'fyndmytrip:supplier_routing:version';

    protected const ALT_TTL_HOURS = 6;

    /** @var array<string, array> per-request policy cache */
    protected array $resolved = [];

    protected ?array $names = null;

    /**
     * @param  array<int, Tenant>  $chain  the account, the accounts above it, the master
     * @return array{owner_tenant_id: ?int, mode: string, merge_duplicates: bool, fallback_enabled: bool, max_fallback_increase_pct: string, routes: Collection, is_default: bool}
     */
    public function policyFor(array $chain, string $module): array
    {
        // Memo per routing version: the service can outlive one request
        // (controllers are reused), so a saved change must show at once.
        $cacheKey = $this->version().'|'.implode(',', array_map(fn ($t) => $t->id, $chain)).'|'.$module;
        if (isset($this->resolved[$cacheKey])) {
            return $this->resolved[$cacheKey];
        }

        foreach ($chain as $owner) {
            $policy = SupplierRoutingPolicy::query()->where('tenant_id', $owner->id)->where('module', $module)->first();
            $routes = SupplierRoute::query()->where('tenant_id', $owner->id)->where('module', $module)->get()->keyBy('supplier_code');
            if ($policy || $routes->isNotEmpty()) {
                return $this->resolved[$cacheKey] = [
                    'owner_tenant_id' => $owner->id,
                    'mode' => $policy?->mode ?? SupplierRoutingPolicy::MODE_LOWEST_PRICE,
                    'merge_duplicates' => $policy?->merge_duplicates ?? true,
                    'fallback_enabled' => $policy?->fallback_enabled ?? true,
                    'max_fallback_increase_pct' => (string) ($policy?->max_fallback_increase_pct ?? self::defaultIncreasePct()),
                    'routes' => $routes,
                    'is_default' => false,
                ];
            }
        }

        $master = collect($chain)->last();

        return $this->resolved[$cacheKey] = [
            'owner_tenant_id' => $master?->id,
            'mode' => SupplierRoutingPolicy::MODE_LOWEST_PRICE,
            'merge_duplicates' => true,
            'fallback_enabled' => true,
            'max_fallback_increase_pct' => self::defaultIncreasePct(),
            'routes' => collect(),
            'is_default' => true,
        ];
    }

    public static function defaultIncreasePct(): string
    {
        return '5.00';
    }

    /**
     * Drop suppliers switched off for this service and put the rest in
     * routing order (route priority, then the connection's own priority).
     *
     * @param  Collection<int, TenantSupplierConfig>  $configs
     * @return Collection<int, TenantSupplierConfig>
     */
    public function orderConfigs(array $policy, Collection $configs): Collection
    {
        $routes = $policy['routes'];

        return $configs
            ->filter(fn (TenantSupplierConfig $c) => ($routes->get($c->supplier->code)?->is_enabled) ?? true)
            ->sortBy(fn (TenantSupplierConfig $c) => [
                $routes->get($c->supplier->code)?->priority ?? (100 + (int) $c->priority_order),
                (int) $c->priority_order,
                $c->supplier->code,
            ])
            ->values();
    }

    /** Route priority of a supplier for the comparison (lower = preferred). */
    public function priorityOf(array $policy, string $supplierCode): int
    {
        return $policy['routes']->get($supplierCode)?->priority ?? 100;
    }

    /**
     * Airline rules for a flight supplier: an offer is kept only when its
     * airline is in the supplier's "only these airlines" list (if any) and
     * not in its "never these airlines" list.
     */
    public function allowsOffer(array $policy, string $supplierCode, array $offer): bool
    {
        $route = $policy['routes']->get($supplierCode);
        if (! $route) {
            return true;
        }
        $include = array_values(array_filter((array) $route->include_carriers));
        $exclude = array_values(array_filter((array) $route->exclude_carriers));
        if ($include !== [] && ! OfferMatcher::carrierMatches($offer, $include)) {
            return false;
        }

        return ! ($exclude !== [] && OfferMatcher::carrierMatches($offer, $exclude));
    }

    /**
     * List each product once. Groups offers that are the same product
     * (OfferMatcher) across suppliers, keeps the winning supplier's offer
     * (lowest sell price, or highest priority in priority mode), and
     * remembers the others so a booking can fall back to them.
     *
     * Offers that do not come from a supplier adapter (own inventory) are
     * passed through untouched. Offers from the winning supplier that are
     * not its cheapest in the group stay as they are (they are its own
     * other fares).
     *
     * Every winning offer gets `compared_suppliers` (how many suppliers had
     * it). Only when $showSuppliers is true (staff with pricing.view_margin)
     * does it also get `price_comparison` (each supplier's price) and
     * `price_saving` (how much cheaper than the next supplier).
     *
     * @param  array<int, array<string, mixed>>  $offers  priced offers (gross_amount set)
     * @return array<int, array<string, mixed>>
     */
    public function merge(array $chain, string $module, array $offers, bool $showSuppliers = false): array
    {
        $policy = $this->policyFor($chain, $module);
        if (! $policy['merge_duplicates'] || count($offers) < 2) {
            return $offers;
        }

        $adapters = config('suppliers.adapters', []);
        $names = $this->supplierNames();
        $groups = [];
        $out = [];

        foreach ($offers as $i => $offer) {
            $code = $offer['supplier_code'] ?? null;
            if (! $code || ! isset($adapters[$code])) {
                $out[$i] = $offer;

                continue;
            }
            $groups[OfferMatcher::key($module, $offer)][] = $i;
        }

        $stats = [];
        foreach ($groups as $indexes) {
            $codes = array_unique(array_map(fn ($i) => $offers[$i]['supplier_code'], $indexes));
            if (count($codes) < 2) {
                foreach ($indexes as $i) {
                    $out[$i] = $offers[$i];
                }

                continue;
            }

            // Each supplier's cheapest offer for this product.
            $best = [];
            foreach ($indexes as $i) {
                $code = $offers[$i]['supplier_code'];
                if (! isset($best[$code]) || $this->price($offers[$i]) < $this->price($offers[$best[$code]])) {
                    $best[$code] = $i;
                }
            }

            $byPrice = array_keys($best);
            usort($byPrice, fn ($a, $b) => [$this->price($offers[$best[$a]]), $this->priorityOf($policy, $a), $a]
                <=> [$this->price($offers[$best[$b]]), $this->priorityOf($policy, $b), $b]);
            $ranked = $byPrice;
            if ($policy['mode'] === SupplierRoutingPolicy::MODE_PRIORITY) {
                usort($ranked, fn ($a, $b) => [$this->priorityOf($policy, $a), $this->price($offers[$best[$a]]), $a]
                    <=> [$this->priorityOf($policy, $b), $this->price($offers[$best[$b]]), $b]);
            }

            $winnerCode = $ranked[0];
            $winnerIndex = $best[$winnerCode];
            $winner = $offers[$winnerIndex];
            $cheapestCode = $byPrice[0];
            $nextCode = $byPrice[0] === $winnerCode ? ($byPrice[1] ?? null) : $byPrice[0];
            $saving = $nextCode !== null
                ? (string) BigDecimal::of((string) $offers[$best[$nextCode]]['gross_amount'])->minus((string) $winner['gross_amount'])->toScale(2, RoundingMode::HALF_UP)
                : '0.00';

            $comparison = array_map(fn ($code) => [
                'supplier_code' => $code,
                'supplier_name' => $names[$code] ?? $code,
                'gross_amount' => (string) $offers[$best[$code]]['gross_amount'],
                'net_amount' => isset($offers[$best[$code]]['net_amount']) ? (string) $offers[$best[$code]]['net_amount'] : null,
                'priority' => $this->priorityOf($policy, $code),
                'is_selected' => $code === $winnerCode,
            ], $byPrice);

            $winner['compared_suppliers'] = count($best);
            $winner['is_best_price'] = $cheapestCode === $winnerCode || $this->price($offers[$best[$cheapestCode]]) === $this->price($winner);
            if ($showSuppliers) {
                $winner['price_comparison'] = $comparison;
                $winner['price_saving'] = $saving;
            }
            $out[$winnerIndex] = $winner;

            // The winning supplier's other fares for the same product stay.
            foreach ($indexes as $i) {
                if ($i !== $winnerIndex && $offers[$i]['supplier_code'] === $winnerCode) {
                    $out[$i] = $offers[$i];
                }
            }

            $this->rememberAlternatives($policy, $module, $winner, array_map(fn ($code) => [
                'supplier_code' => $code,
                'external_id' => (string) $offers[$best[$code]]['external_id'],
                'gross_amount' => (string) $offers[$best[$code]]['gross_amount'],
                'net_amount' => isset($offers[$best[$code]]['net_amount']) ? (string) $offers[$best[$code]]['net_amount'] : null,
            ], array_values(array_filter($byPrice, fn ($c) => $c !== $winnerCode))), $comparison);

            $carrier = $module === 'flight' ? OfferMatcher::carrierCode($winner) : '';
            foreach ($best as $code => $i) {
                $row = &$stats[$code.'|'.$carrier];
                $row ??= ['supplier_code' => $code, 'carrier' => $carrier, 'compared' => 0, 'wins' => 0, 'savings_total' => '0'];
                $row['compared']++;
                if ($code === $cheapestCode) {
                    $row['wins']++;
                    $cheapestSaving = isset($byPrice[1])
                        ? BigDecimal::of((string) $offers[$best[$byPrice[1]]]['gross_amount'])->minus((string) $offers[$i]['gross_amount'])
                        : BigDecimal::zero();
                    $row['savings_total'] = (string) BigDecimal::of($row['savings_total'])->plus($cheapestSaving);
                }
                unset($row);
            }
        }

        if ($stats !== [] && $policy['owner_tenant_id']) {
            $signature = md5($module.'|'.implode(',', array_map(fn ($o) => ($o['supplier_code'] ?? '').':'.($o['external_id'] ?? '').':'.($o['segments'][0]['departure_at'] ?? '').':'.($o['gross_amount'] ?? ''), $offers)));
            if (Cache::add('supplier-routing-stats:'.$signature, 1, now()->addMinutes(10))) {
                foreach ($stats as $row) {
                    $this->bumpStats($policy['owner_tenant_id'], $module, $row['supplier_code'], $row['carrier'], [
                        'compared' => $row['compared'],
                        'wins' => $row['wins'],
                    ], $row['savings_total']);
                }
            }
        }

        ksort($out);

        return array_values($out);
    }

    /**
     * What a booking of this offer can fall back to, nearest first.
     *
     * @return array{module: string, gross_amount: string, net_amount: ?string, alternatives: array, comparison: array, fallback_enabled: bool, max_fallback_increase_pct: string}|null
     */
    public function alternativesFor(string $supplierCode, string $externalId): ?array
    {
        return Cache::get($this->altKey($supplierCode, $externalId));
    }

    protected function rememberAlternatives(array $policy, string $module, array $winner, array $alternatives, array $comparison): void
    {
        if (empty($winner['external_id'])) {
            return;
        }
        Cache::put($this->altKey($winner['supplier_code'], (string) $winner['external_id']), [
            'module' => $module,
            'gross_amount' => (string) $winner['gross_amount'],
            'net_amount' => isset($winner['net_amount']) ? (string) $winner['net_amount'] : null,
            'alternatives' => $alternatives,
            'comparison' => array_map(fn ($c) => array_intersect_key($c, array_flip(['supplier_code', 'supplier_name', 'gross_amount', 'is_selected'])), $comparison),
            'fallback_enabled' => $policy['fallback_enabled'],
            'max_fallback_increase_pct' => $policy['max_fallback_increase_pct'],
        ], now()->addHours(self::ALT_TTL_HOURS));
    }

    protected function altKey(string $supplierCode, string $externalId): string
    {
        return 'supplier-route-alt:'.strtoupper($supplierCode).':'.md5($externalId);
    }

    /** One supplier's search: offers returned, time taken, or an error. */
    public function recordSearch(?int $ownerTenantId, string $module, string $supplierCode, int $ms, int $offers, bool $failed): void
    {
        if (! $ownerTenantId) {
            return;
        }
        $this->bumpStats($ownerTenantId, $module, $supplierCode, '', [
            'searches' => 1,
            'offers' => $offers,
            'errors' => $failed ? 1 : 0,
            'response_ms_total' => max(0, $ms),
        ]);
    }

    /** Fallbacks are logged on the booking; this counts them for the stats too. */
    public function recordFallback(?int $ownerTenantId, string $module, string $fromSupplier): void
    {
        if ($ownerTenantId) {
            $this->bumpStats($ownerTenantId, $module, $fromSupplier, '', ['errors' => 1]);
        }
    }

    protected function bumpStats(int $tenantId, string $module, string $supplierCode, string $carrier, array $increments, ?string $savings = null): void
    {
        try {
            $where = [
                'tenant_id' => $tenantId,
                'stat_date' => now()->toDateString(),
                'module' => $module,
                'supplier_code' => $supplierCode,
                'carrier' => mb_substr($carrier, 0, 60),
            ];
            DB::table('supplier_price_stats')->insertOrIgnore($where + ['created_at' => now(), 'updated_at' => now()]);
            $update = ['updated_at' => now()];
            foreach ($increments as $column => $by) {
                if ((int) $by !== 0) {
                    $update[$column] = DB::raw($column.' + '.(int) $by);
                }
            }
            if ($savings !== null && BigDecimal::of($savings)->isPositive()) {
                $update['savings_total'] = DB::raw('savings_total + '.BigDecimal::of($savings)->toScale(2, RoundingMode::HALF_UP));
            }
            DB::table('supplier_price_stats')->where($where)->update($update);
        } catch (Throwable $e) {
            Log::warning('Supplier routing stats not saved: '.$e->getMessage());
        }
    }

    /** @return array<string, string> code => name */
    public function supplierNames(): array
    {
        return $this->names ??= Supplier::query()->pluck('name', 'code')->all();
    }

    public function version(): int
    {
        return (int) Cache::get(self::VERSION_KEY, 0);
    }

    public function bumpVersion(): void
    {
        Cache::forever(self::VERSION_KEY, $this->version() + 1);
        $this->resolved = [];
        $this->names = null;
    }

    protected function price(array $offer): float
    {
        return (float) ($offer['gross_amount'] ?? $offer['net_amount'] ?? 0);
    }
}
