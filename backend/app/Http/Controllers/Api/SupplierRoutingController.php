<?php

namespace App\Http\Controllers\Api;

use App\Domains\Booking\Models\Booking;
use App\Domains\Suppliers\DTOs\SearchRequest;
use App\Domains\Suppliers\Exceptions\SupplierException;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\SupplierRoute;
use App\Domains\Suppliers\Models\SupplierRoutingPolicy;
use App\Domains\Suppliers\Services\MarkupService;
use App\Domains\Suppliers\Services\OfferMatcher;
use App\Domains\Suppliers\Services\SupplierOrchestrator;
use App\Domains\Suppliers\Services\SupplierRoutingService;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Admin → Supplier routing: which supplier serves which service (Akbar for
 * flights, OYO for hotels...), in what priority, which airlines each
 * flight supplier may sell, how offers from several suppliers are
 * combined, how often each supplier is the cheapest, and a live price
 * comparison for one search. See SupplierRoutingService.
 */
class SupplierRoutingController extends Controller
{
    public const MODULES = [
        Booking::MODULE_FLIGHT => 'Flights',
        Booking::MODULE_HOTEL => 'Hotels',
        Booking::MODULE_BUS => 'Buses',
        Booking::MODULE_CAB => 'Cabs',
        Booking::MODULE_INSURANCE => 'Travel insurance',
        Booking::MODULE_CRUISE => 'Cruises',
        Booking::MODULE_ACTIVITY => 'Activities',
    ];

    public function __construct(
        protected SupplierOrchestrator $orchestrator,
        protected SupplierRoutingService $routing,
        protected MarkupService $markupService,
    ) {}

    public function index(Request $request)
    {
        $user = $this->authorizeUser($request);
        $days = max(1, min(365, (int) $request->query('days', 30)));
        $tenant = $user->tenant;

        $modules = array_map(fn ($module) => $this->moduleData($tenant, $module, $days), array_keys(self::MODULES));

        return response()->json(['data' => [
            'days' => $days,
            'modes' => [
                ['value' => SupplierRoutingPolicy::MODE_LOWEST_PRICE, 'label' => 'Lowest price', 'help' => 'Ask every supplier switched on. When two sell the same flight, hotel or bus, list it once at the lowest price and book it with that supplier.'],
                ['value' => SupplierRoutingPolicy::MODE_PRIORITY, 'label' => 'Priority', 'help' => 'Ask every supplier switched on. When two sell the same product, book it with the supplier higher in your list, even if another is cheaper.'],
                ['value' => SupplierRoutingPolicy::MODE_FAILOVER, 'label' => 'First supplier only (backup on failure)', 'help' => 'Ask only the first supplier. The next one is asked only when it fails or has nothing.'],
            ],
            'modules' => $modules,
            'recommendations' => $this->recommendations($tenant, $days),
            'bookings' => $this->bookingsBySupplier($user, $days),
        ]]);
    }

    public function update(Request $request, string $module)
    {
        $user = $this->authorizeUser($request);
        abort_unless(isset(self::MODULES[$module]), 404, 'Unknown service.');

        $data = $request->validate([
            'mode' => ['required', 'in:'.implode(',', SupplierRoutingPolicy::MODES)],
            'merge_duplicates' => ['required', 'boolean'],
            'fallback_enabled' => ['required', 'boolean'],
            'max_fallback_increase_pct' => ['required', 'numeric', 'min:0', 'max:50'],
            'suppliers' => ['present', 'array', 'max:50'],
            'suppliers.*.code' => ['required', 'string', 'max:50', 'exists:suppliers,code'],
            'suppliers.*.is_enabled' => ['required', 'boolean'],
            'suppliers.*.priority' => ['required', 'integer', 'min:1', 'max:99'],
            'suppliers.*.include_carriers' => ['nullable', 'array', 'max:100'],
            'suppliers.*.include_carriers.*' => ['nullable', 'string', 'max:60'],
            'suppliers.*.exclude_carriers' => ['nullable', 'array', 'max:100'],
            'suppliers.*.exclude_carriers.*' => ['nullable', 'string', 'max:60'],
        ]);

        $carriers = fn ($list) => ($list = array_values(array_unique(array_filter(array_map(
            fn ($c) => trim((string) $c), (array) $list), fn ($c) => $c !== '')))) === [] ? null : $list;

        DB::transaction(function () use ($user, $module, $data, $carriers) {
            SupplierRoutingPolicy::query()->updateOrCreate(
                ['tenant_id' => $user->tenant_id, 'module' => $module],
                [
                    'mode' => $data['mode'],
                    'merge_duplicates' => $data['merge_duplicates'],
                    'fallback_enabled' => $data['fallback_enabled'],
                    'max_fallback_increase_pct' => $data['max_fallback_increase_pct'],
                ],
            );
            foreach ($data['suppliers'] as $row) {
                SupplierRoute::query()->updateOrCreate(
                    ['tenant_id' => $user->tenant_id, 'module' => $module, 'supplier_code' => $row['code']],
                    [
                        'is_enabled' => $row['is_enabled'],
                        'priority' => $row['priority'],
                        'include_carriers' => $module === Booking::MODULE_FLIGHT ? $carriers($row['include_carriers'] ?? []) : null,
                        'exclude_carriers' => $module === Booking::MODULE_FLIGHT ? $carriers($row['exclude_carriers'] ?? []) : null,
                    ],
                );
            }
        });
        $this->routing->bumpVersion();

        return response()->json(['data' => $this->moduleData($user->tenant, $module, 30), 'message' => self::MODULES[$module].' routing saved.']);
    }

    /** Drop this account's own routing for a service: the one above applies again. */
    public function destroy(Request $request, string $module)
    {
        $user = $this->authorizeUser($request);
        abort_unless(isset(self::MODULES[$module]), 404, 'Unknown service.');

        SupplierRoutingPolicy::query()->where('tenant_id', $user->tenant_id)->where('module', $module)->get()->each->delete();
        SupplierRoute::query()->where('tenant_id', $user->tenant_id)->where('module', $module)->get()->each->delete();
        $this->routing->bumpVersion();

        return response()->json(['data' => $this->moduleData($user->tenant, $module, 30)]);
    }

    /**
     * Live price comparison for one search: every supplier switched on is
     * asked, and each product is shown with every supplier's sell price
     * (customer price, after margin) so the admin sees who is cheapest.
     */
    public function compare(Request $request)
    {
        $user = $this->authorizeUser($request);
        $data = $request->validate([
            'module' => ['required', 'in:'.implode(',', array_keys(self::MODULES))],
            'origin' => ['required', 'string', 'max:100'],
            'destination' => ['nullable', 'string', 'max:100'],
            'date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'return_date' => ['nullable', 'date_format:Y-m-d', 'after:date'],
        ]);
        $module = $data['module'];
        $tenant = $user->tenant;

        $searchRequest = match ($module) {
            Booking::MODULE_FLIGHT => new SearchRequest(module: $module, origin: strtoupper($data['origin']), destination: strtoupper((string) ($data['destination'] ?? '')), departureDate: $data['date'], extra: ['cabin_class' => 'economy', 'fare_type' => 'regular']),
            Booking::MODULE_HOTEL => new SearchRequest(module: $module, origin: $data['origin'], destination: null, departureDate: $data['date'], returnDate: $data['return_date'] ?? date('Y-m-d', strtotime($data['date'].' +1 day'))),
            default => new SearchRequest(module: $module, origin: $data['origin'], destination: $data['destination'] ?? null, departureDate: $data['date'], returnDate: $data['return_date'] ?? null),
        };

        try {
            $rows = $this->orchestrator->search($tenant, $searchRequest);
        } catch (SupplierException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $policy = $this->routing->policyFor($this->orchestrator->tenantChain($tenant), $module);
        $names = $this->routing->supplierNames();
        $groups = [];
        foreach ($rows as $row) {
            $pricing = $this->markupService->applyMarkup($tenant, $module, 'b2c', (string) $row['net_amount'], [
                'passenger_count' => 1,
                'origin' => $searchRequest->origin,
                'destination' => $searchRequest->destination,
                'supplier_code' => $row['supplier_code'],
                'carrier' => $row['carrier_or_provider'] ?? null,
                'flight_number' => $row['flight_number'] ?? null,
            ]);
            $key = OfferMatcher::key($module, $row);
            $groups[$key] ??= ['label' => $this->label($module, $row), 'carrier' => $module === Booking::MODULE_FLIGHT ? OfferMatcher::carrierCode($row) : null, 'suppliers' => []];
            $code = $row['supplier_code'];
            $current = $groups[$key]['suppliers'][$code] ?? null;
            if (! $current || (float) $pricing['gross_amount'] < (float) $current['gross_amount']) {
                $groups[$key]['suppliers'][$code] = [
                    'supplier_code' => $code,
                    'supplier_name' => $names[$code] ?? $code,
                    'net_amount' => (string) $row['net_amount'],
                    'gross_amount' => (string) $pricing['gross_amount'],
                ];
            }
        }

        $summary = [];
        $out = [];
        foreach ($groups as $group) {
            $suppliers = array_values($group['suppliers']);
            usort($suppliers, fn ($a, $b) => [(float) $a['gross_amount'], $this->routing->priorityOf($policy, $a['supplier_code'])] <=> [(float) $b['gross_amount'], $this->routing->priorityOf($policy, $b['supplier_code'])]);
            $cheapest = $suppliers[0];
            $selected = $policy['mode'] === SupplierRoutingPolicy::MODE_PRIORITY
                ? collect($suppliers)->sortBy(fn ($s) => [$this->routing->priorityOf($policy, $s['supplier_code']), (float) $s['gross_amount']])->first()
                : $cheapest;
            foreach ($suppliers as $i => $s) {
                $sum = &$summary[$s['supplier_code']];
                $sum ??= ['supplier_code' => $s['supplier_code'], 'supplier_name' => $s['supplier_name'], 'products' => 0, 'cheapest' => 0, 'only_here' => 0, 'shared' => 0];
                $sum['products']++;
                if (count($suppliers) === 1) {
                    $sum['only_here']++;
                } else {
                    $sum['shared']++;
                    if ($i === 0) {
                        $sum['cheapest']++;
                    }
                }
                unset($sum);
            }
            $out[] = [
                'label' => $group['label'],
                'carrier' => $group['carrier'],
                'suppliers' => $suppliers,
                'cheapest_supplier' => $cheapest['supplier_code'],
                'selected_supplier' => $selected['supplier_code'],
                'saving' => isset($suppliers[1]) ? (string) BigDecimal::of($suppliers[1]['gross_amount'])->minus($cheapest['gross_amount'])->toScale(2, RoundingMode::HALF_UP) : null,
            ];
        }
        usort($out, fn ($a, $b) => [count($b['suppliers']) > 1, -(float) $b['suppliers'][0]['gross_amount']] <=> [count($a['suppliers']) > 1, -(float) $a['suppliers'][0]['gross_amount']]);

        return response()->json(['data' => [
            'module' => $module,
            'mode' => $policy['mode'],
            'products' => count($out),
            'shared_products' => count(array_filter($out, fn ($g) => count($g['suppliers']) > 1)),
            'summary' => array_values($summary),
            'groups' => array_slice($out, 0, 80),
        ]]);
    }

    protected function moduleData(Tenant $tenant, string $module, int $days): array
    {
        $chain = $this->orchestrator->tenantChain($tenant);
        $policy = $this->routing->policyFor($chain, $module);
        $configs = $this->orchestrator->availableConfigs($tenant, $module)->keyBy(fn ($c) => $c->supplier->code);
        $stats = $this->statsBySupplier($policy['owner_tenant_id'] ?? $tenant->id, $module, $days);

        $suppliers = Supplier::query()->orderBy('name')->get()
            ->filter(fn (Supplier $s) => in_array($module, (array) $s->supported_modules, true) || $configs->has($s->code))
            ->map(function (Supplier $s) use ($policy, $configs, $stats, $module) {
                $route = $policy['routes']->get($s->code);
                $config = $configs->get($s->code);
                $integrated = SupplierOrchestrator::isIntegrated($s, $module);
                $st = $stats[$s->code] ?? null;

                return [
                    'code' => $s->code,
                    'name' => $s->name,
                    'connected' => (bool) $config,
                    'integrated' => $integrated,
                    'status' => match (true) {
                        ! $integrated => 'waiting_for_api',
                        ! $config => 'not_connected',
                        default => 'live',
                    },
                    'is_enabled' => $route?->is_enabled ?? true,
                    'priority' => $route?->priority ?? min(99, (int) ($config?->priority_order ?? 9)),
                    'include_carriers' => $route?->include_carriers ?? [],
                    'exclude_carriers' => $route?->exclude_carriers ?? [],
                    'stats' => [
                        'searches' => (int) ($st->searches ?? 0),
                        'offers' => (int) ($st->offers ?? 0),
                        'errors' => (int) ($st->errors ?? 0),
                        'avg_ms' => ($st->searches ?? 0) > 0 ? (int) round($st->response_ms_total / $st->searches) : null,
                        'compared' => (int) ($st->compared ?? 0),
                        'wins' => (int) ($st->wins ?? 0),
                        'win_rate' => ($st->compared ?? 0) > 0 ? round(100 * $st->wins / $st->compared, 1) : null,
                        'savings_total' => number_format((float) ($st->savings_total ?? 0), 2, '.', ''),
                    ],
                ];
            })
            ->sortBy(fn ($s) => [$s['is_enabled'] && $s['status'] === 'live' ? 0 : 1, $s['priority'], $s['name']])
            ->values();

        return [
            'module' => $module,
            'label' => self::MODULES[$module],
            'inherited' => ! $policy['is_default'] && $policy['owner_tenant_id'] !== $tenant->id,
            'is_default' => $policy['is_default'],
            'mode' => $policy['mode'],
            'merge_duplicates' => $policy['merge_duplicates'],
            'fallback_enabled' => $policy['fallback_enabled'],
            'max_fallback_increase_pct' => (string) $policy['max_fallback_increase_pct'],
            'suppliers' => $suppliers,
        ];
    }

    /** @return array<string, object> supplier code => summed stats */
    protected function statsBySupplier(int $tenantId, string $module, int $days): array
    {
        return DB::table('supplier_price_stats')
            ->where('tenant_id', $tenantId)
            ->where('module', $module)
            ->where('stat_date', '>=', now()->subDays($days - 1)->toDateString())
            ->groupBy('supplier_code')
            ->selectRaw('supplier_code, SUM(searches) as searches, SUM(offers) as offers, SUM(errors) as errors, SUM(response_ms_total) as response_ms_total, SUM(compared) as compared, SUM(wins) as wins, SUM(savings_total) as savings_total')
            ->get()
            ->keyBy('supplier_code')
            ->all();
    }

    /**
     * Which supplier to prefer, from how often each was the cheapest for
     * the same product: per airline for flights, per service otherwise.
     * Needs at least 5 comparisons to say anything.
     */
    protected function recommendations(Tenant $tenant, int $days): array
    {
        $owner = $this->routing->policyFor($this->orchestrator->tenantChain($tenant), Booking::MODULE_FLIGHT)['owner_tenant_id'] ?? $tenant->id;
        $names = $this->routing->supplierNames();
        $rows = DB::table('supplier_price_stats')
            ->whereIn('tenant_id', array_unique([$tenant->id, $owner]))
            ->where('stat_date', '>=', now()->subDays($days - 1)->toDateString())
            ->where('compared', '>', 0)
            ->groupBy('module', 'carrier', 'supplier_code')
            ->selectRaw('module, carrier, supplier_code, SUM(compared) as compared, SUM(wins) as wins, SUM(savings_total) as savings_total')
            ->get()
            ->groupBy(fn ($r) => $r->module.'|'.$r->carrier);

        $out = [];
        foreach ($rows as $group) {
            $total = (int) $group->max('compared');
            if ($total < 5) {
                continue;
            }
            $best = $group->sortByDesc(fn ($r) => [(int) $r->wins, (float) $r->savings_total])->first();
            if ((int) $best->wins === 0) {
                continue;
            }
            $rate = round(100 * $best->wins / max(1, $best->compared));
            $label = self::MODULES[$best->module] ?? $best->module;
            $what = $best->carrier !== '' ? "airline {$best->carrier}" : strtolower($label);
            $name = $names[$best->supplier_code] ?? $best->supplier_code;
            $out[] = [
                'module' => $best->module,
                'module_label' => $label,
                'carrier' => $best->carrier !== '' ? $best->carrier : null,
                'supplier_code' => $best->supplier_code,
                'supplier_name' => $name,
                'compared' => (int) $best->compared,
                'wins' => (int) $best->wins,
                'win_rate' => $rate,
                'avg_saving' => number_format((float) $best->savings_total / max(1, (int) $best->wins), 2, '.', ''),
                'others' => $group->filter(fn ($r) => $r->supplier_code !== $best->supplier_code)->map(fn ($r) => [
                    'supplier_code' => $r->supplier_code,
                    'supplier_name' => $names[$r->supplier_code] ?? $r->supplier_code,
                    'wins' => (int) $r->wins,
                    'compared' => (int) $r->compared,
                ])->values(),
                'text' => "{$name} was cheapest for {$what} in {$best->wins} of {$best->compared} comparisons ({$rate}%).",
            ];
        }
        usort($out, fn ($a, $b) => $b['compared'] <=> $a['compared']);

        return array_slice($out, 0, 30);
    }

    /** Bookings per supplier in the period, and how many fell back to another supplier. */
    protected function bookingsBySupplier(User $user, int $days): array
    {
        $query = $user->isPlatformStaff() ? Booking::withoutTenantScope() : Booking::query();

        $rows = $query->where('created_at', '>=', now()->subDays($days))
            ->whereNotNull('supplier_code')
            ->whereNotIn('status', [Booking::STATUS_CART])
            ->get(['id', 'module', 'supplier_code', 'gross_amount', 'status', 'metadata']);
        $names = $this->routing->supplierNames();

        return $rows->groupBy(fn ($b) => $b->module.'|'.$b->supplier_code)->map(fn ($group) => [
            'module' => $group->first()->module,
            'supplier_code' => $group->first()->supplier_code,
            'supplier_name' => $names[$group->first()->supplier_code] ?? $group->first()->supplier_code,
            'bookings' => $group->count(),
            'fallbacks' => $group->filter(fn ($b) => ! empty($b->metadata['supplier_routing']['fell_back_from']))->count(),
            'compared' => $group->filter(fn ($b) => count($b->metadata['supplier_routing']['comparison'] ?? []) > 1)->count(),
            'sales' => number_format((float) $group->sum(fn ($b) => (float) $b->gross_amount), 2, '.', ''),
        ])->sortByDesc('bookings')->values()->all();
    }

    protected function label(string $module, array $row): string
    {
        $time = isset($row['segments'][0]['departure_at']) ? substr((string) $row['segments'][0]['departure_at'], 11, 5) : '';

        return trim(match ($module) {
            Booking::MODULE_FLIGHT => ($row['carrier_or_provider'] ?? '').' '.($row['flight_number'] ?? '').' · '.$time.(($row['stops'] ?? 0) ? ' · '.$row['stops'].' stop' : ' · non-stop').' · '.(($row['is_refundable'] ?? null) ? 'refundable' : 'non-refundable'),
            Booking::MODULE_HOTEL => ($row['carrier_or_provider'] ?? '').' · '.($row['fare_basis'] ?? '').(! empty($row['meal_plan']) ? ' · '.$row['meal_plan'] : ''),
            Booking::MODULE_BUS => ($row['carrier_or_provider'] ?? '').' · '.($row['bus_type'] ?? '').' · '.$time,
            default => ($row['carrier_or_provider'] ?? '').' · '.($row['fare_basis'] ?? '').($time ? ' · '.$time : ''),
        }, ' ·');
    }

    protected function authorizeUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user && $user->hasPermission('supplier.configure'), 403, 'Missing required permission: supplier.configure');

        return $user;
    }
}
