<?php

namespace App\Http\Controllers\Api;

use App\Domains\Automation\Services\InsightMath;
use App\Domains\Reporting\Services\FraudService;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Booking\Models\Airport;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingSegment;
use App\Domains\Marketing\Models\SearchEvent;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Concerns\FiltersByDateRangePreset;
use App\Http\Controllers\Concerns\ResolvesTenantScope;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Admin › Analytics: one call returns everything the analytics hub draws
 * for the chosen period and filters — KPIs against the previous period,
 * the trend (with a 14-day forecast), mix by service, status, channel,
 * supplier, user and account, the booking funnel and pipeline, the
 * channel → service → outcome flow, a weekday × hour heatmap, booking lead
 * time, destinations by country for the map, top routes, and plain-English
 * insights (anomalies, risks, what changed). Works for every service, or
 * one (module=flight|hotel|bus|...). Scoped like Reports: staff see the
 * whole platform, partners their own accounts.
 */
class AnalyticsController extends Controller
{
    use FiltersByDateRangePreset, ResolvesTenantScope;

    public const UNPAID = [Booking::STATUS_CART, Booking::STATUS_HELD, Booking::STATUS_FAILED];

    public const PIPELINE = ['cart', 'held', 'confirmed', 'ticketed', 'refund_processing', 'refunded', 'cancelled', 'failed'];

    public function overview(Request $request)
    {
        $user = $request->user();
        abort_unless($user->hasPermission('booking.view'), 403, 'Missing required permission: booking.view');

        [$from, $to, $preset] = $this->resolveDateRangePreset($request, 'last_30');
        $tenantIds = $this->scopeTenantIds($request, $user);
        $days = (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1;
        $prevTo = $from->copy()->subSecond();
        $prevFrom = $prevTo->copy()->subDays($days - 1)->startOfDay();
        $grain = $days <= 62 ? 'day' : ($days <= 200 ? 'week' : 'month');

        $base = fn () => $this->filtered($request, $tenantIds);

        // ---- one pass over the bookings in the period -----------------------
        $cols = ['id', 'tenant_id', 'module', 'channel', 'status', 'supplier_code', 'created_by_user_id', 'total_amount', 'markup_amount',
            'commission_amount', 'discount_amount', 'loyalty_discount', 'supplier_net_amount', 'passenger_count', 'is_international', 'travel_date_start', 'created_at', 'contact_email'];
        $k = $this->kpiZero();
        $series = $this->buckets($from, $to, $grain);
        $by = ['module' => [], 'status' => [], 'channel' => [], 'supplier' => [], 'user' => [], 'tenant' => []];
        $flow = [];
        $heat = array_fill(0, 7, array_fill(0, 24, 0));
        $lead = ['Same day' => 0, '1-3 days' => 0, '4-7 days' => 0, '8-14 days' => 0, '15-30 days' => 0, '31-60 days' => 0, '60+ days' => 0];
        $customers = [];
        $flightIds = [];
        $intl = ['dom' => [0, 0.0], 'intl' => [0, 0.0]];

        foreach ($base()->whereBetween('created_at', [$from, $to])->select($cols)->orderBy('id')->cursor() as $b) {
            $paid = ! in_array($b->status, self::UNPAID, true);
            $amt = $paid ? (float) $b->total_amount : 0.0;
            $profit = $paid ? (float) $b->markup_amount - (float) $b->commission_amount - (float) $b->discount_amount - (float) $b->loyalty_discount : 0.0;
            $this->addKpi($k, $b, $paid, $amt, $profit);
            if ($paid && $b->contact_email) {
                $customers[strtolower($b->contact_email)] = true;
            }

            $key = $this->bucketKey($b->created_at, $grain);
            if (isset($series[$key])) {
                $series[$key]['bookings']++;
                if ($paid) {
                    $series[$key]['paid']++;
                    $series[$key]['sales'] += $amt;
                    $series[$key]['profit'] += $profit;
                    $series[$key]['by_module'][$b->module] = ($series[$key]['by_module'][$b->module] ?? 0) + $amt;
                }
            }
            foreach (['module' => $b->module, 'status' => $b->status, 'channel' => $b->channel ?: 'direct', 'supplier' => $b->supplier_code ?: 'own',
                'user' => $b->created_by_user_id ?: 0, 'tenant' => $b->tenant_id ?: 0] as $dim => $val) {
                $r = &$by[$dim][$val];
                $r ??= ['key' => $val, 'count' => 0, 'paid' => 0, 'failed' => 0, 'cancelled' => 0, 'sales' => 0.0, 'profit' => 0.0, 'pax' => 0];
                $r['count']++;
                $r['paid'] += $paid ? 1 : 0;
                $r['failed'] += $b->status === Booking::STATUS_FAILED ? 1 : 0;
                $r['cancelled'] += in_array($b->status, [Booking::STATUS_CANCELLED, Booking::STATUS_REFUNDED, Booking::STATUS_REFUND_PROCESSING], true) ? 1 : 0;
                $r['sales'] += $amt;
                $r['profit'] += $profit;
                $r['pax'] += $paid ? (int) $b->passenger_count : 0;
                unset($r);
            }
            $outcome = $paid ? (in_array($b->status, [Booking::STATUS_CANCELLED, Booking::STATUS_REFUNDED, Booking::STATUS_REFUND_PROCESSING], true) ? 'Cancelled' : 'Paid')
                : ($b->status === Booking::STATUS_FAILED ? 'Failed' : 'Not paid');
            $fk = ($b->channel ?: 'direct').'|'.$b->module.'|'.$outcome;
            $flow[$fk] = ($flow[$fk] ?? 0) + 1;

            $t = $b->created_at->copy()->setTimezone(config('app.timezone'));
            $heat[$t->dayOfWeekIso - 1][$t->hour]++;
            if ($b->travel_date_start) {
                $d = (int) floor($b->created_at->copy()->startOfDay()->diffInDays($b->travel_date_start->copy()->startOfDay(), false));
                $lead[$d <= 0 ? 'Same day' : ($d <= 3 ? '1-3 days' : ($d <= 7 ? '4-7 days' : ($d <= 14 ? '8-14 days' : ($d <= 30 ? '15-30 days' : ($d <= 60 ? '31-60 days' : '60+ days')))))]++;
            }
            if ($b->module === Booking::MODULE_FLIGHT && $paid) {
                $flightIds[] = $b->id;
            }
            $intl[$b->is_international ? 'intl' : 'dom'][0] += $paid ? 1 : 0;
            $intl[$b->is_international ? 'intl' : 'dom'][1] += $amt;
        }
        $k['unique_customers'] = count($customers);

        // ---- previous period, for the deltas ---------------------------------
        $p = $this->kpiZero();
        foreach ($base()->whereBetween('created_at', [$prevFrom, $prevTo])->select($cols)->cursor() as $b) {
            $paid = ! in_array($b->status, self::UNPAID, true);
            $this->addKpi($p, $b, $paid, $paid ? (float) $b->total_amount : 0.0, $paid ? (float) $b->markup_amount - (float) $b->commission_amount - (float) $b->discount_amount - (float) $b->loyalty_discount : 0.0);
        }
        $prevByModule = $base()->whereBetween('created_at', [$prevFrom, $prevTo])->whereNotIn('status', self::UNPAID)
            ->selectRaw('module, COALESCE(SUM(total_amount),0) as sales')->groupBy('module')->pluck('sales', 'module');

        // ---- searches (tracked for customers who allow marketing) ------------
        $searches = SearchEvent::query()->whereBetween('searched_at', [$from, $to])
            ->when($tenantIds !== null, fn ($q) => $q->whereIn('tenant_id', $tenantIds))
            ->when($request->filled('module'), fn ($q) => $q->where('module', $request->string('module')))
            ->count();

        // ---- routes and destinations (flights) -------------------------------
        [$routes, $countries] = $this->routesAndCountries(array_slice($flightIds, -20000));
        if ($intl['dom'][0] > 0 && ! isset($countries['IN'])) {
            $countries['IN'] = ['code' => 'IN', 'name' => 'India', 'count' => 0, 'sales' => 0.0];
        }

        $kpis = $this->kpiOut($k, $p, $searches);
        $series = array_values(array_map(fn ($s) => $s + ['sales' => round($s['sales'], 2)], $series));
        $daily = array_column($series, 'sales');

        $names = $this->names($by);
        $rank = fn ($rows, $label = null, $n = 50) => collect($rows)->sortByDesc('sales')->take($n)->map(function ($r) use ($label, $names) {
            $r['sales'] = round($r['sales'], 2);
            $r['profit'] = round($r['profit'], 2);
            $r['label'] = $label ? ($label($r['key'], $names) ?? (string) $r['key']) : (string) $r['key'];
            $r['success_rate'] = $r['count'] ? round(($r['count'] - $r['failed']) / $r['count'] * 100, 1) : null;
            $r['avg_value'] = $r['paid'] ? round($r['sales'] / $r['paid'], 2) : 0;

            return $r;
        })->values();

        $byModule = $rank($by['module'], null, 20)->map(function ($r) use ($prevByModule) {
            $r['prev_sales'] = round((float) ($prevByModule[$r['key']] ?? 0), 2);
            $r['change_pct'] = InsightMath::pctChange($r['sales'], $r['prev_sales']);

            return $r;
        });

        $statusRows = collect(self::PIPELINE)->map(fn ($s) => ['status' => $s, 'count' => $by['status'][$s]['count'] ?? 0,
            'amount' => round((float) $base()->whereBetween('created_at', [$from, $to])->where('status', $s)->sum('total_amount'), 2)]);

        $data = [
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'preset' => $preset, 'days' => $days, 'grain' => $grain,
                'prev_from' => $prevFrom->toDateString(), 'prev_to' => $prevTo->toDateString()],
            'scope' => ['is_platform_wide' => $tenantIds === null, 'module' => $request->string('module')->toString() ?: null],
            'kpis' => $kpis,
            'series' => $series,
            'forecast' => $grain === 'day' ? ['horizon' => 14, 'sales' => InsightMath::forecast($daily, 14),
                'start' => $to->copy()->addDay()->toDateString()] : null,
            'by_module' => $byModule,
            'by_status' => $statusRows,
            'by_channel' => $rank($by['channel'], fn ($k) => ['direct' => 'Direct (B2C)', 'agent' => 'Agents (B2B)', 'sub_agent' => 'Sub-agents', 'white_label' => 'White-label', 'api_partner' => 'API partners'][$k] ?? null, 10),
            'by_supplier' => $rank($by['supplier'], null, 30),
            'by_user' => $rank($by['user'], fn ($k, $n) => $k ? ($n['users'][$k] ?? 'User #'.$k) : 'Guest checkout', 25),
            'by_tenant' => $rank($by['tenant'], fn ($k, $n) => $n['tenants'][$k] ?? 'Account #'.$k, 25),
            'domestic_international' => [
                ['key' => 'domestic', 'label' => 'Domestic', 'count' => $intl['dom'][0], 'sales' => round($intl['dom'][1], 2)],
                ['key' => 'international', 'label' => 'International', 'count' => $intl['intl'][0], 'sales' => round($intl['intl'][1], 2)],
            ],
            'funnel' => [
                ['step' => 'Searches', 'count' => $searches, 'note' => 'Tracked for signed-in customers who allow marketing'],
                ['step' => 'Bookings started', 'count' => $k['started']],
                ['step' => 'Held / reached payment', 'count' => $k['started'] - ($by['status']['cart']['count'] ?? 0)],
                ['step' => 'Paid', 'count' => $k['paid']],
                ['step' => 'Ticketed / confirmed', 'count' => ($by['status']['ticketed']['count'] ?? 0) + ($by['status']['confirmed']['count'] ?? 0)],
            ],
            'flow' => collect($flow)->map(function ($v, $key) {
                [$c, $m, $o] = explode('|', $key);

                return ['channel' => $c, 'module' => $m, 'outcome' => $o, 'count' => $v];
            })->values(),
            'heatmap' => $heat,
            'lead_time' => collect($lead)->map(fn ($v, $l) => ['bucket' => $l, 'count' => $v])->values(),
            'countries' => collect($countries)->sortByDesc('count')->values(),
            'routes' => $routes,
            'filters' => $this->filterOptions($user, $tenantIds),
        ];
        $data['insights'] = $this->insights($data, $k, $p, $tenantIds, $request);

        return response()->json(['data' => $data]);
    }

    // ---- helpers ---------------------------------------------------------------

    protected function filtered(Request $request, ?array $tenantIds)
    {
        $q = Booking::withoutTenantScope();
        if ($tenantIds !== null) {
            $q->whereIn('tenant_id', $tenantIds);
        }
        foreach (['module' => 'module', 'status' => 'status', 'channel' => 'channel', 'supplier' => 'supplier_code'] as $param => $col) {
            if ($request->filled($param)) {
                $vals = array_filter(explode(',', $request->string($param)->toString()));
                $q->whereIn($col, $vals);
            }
        }
        if ($request->filled('user_id')) {
            $q->where('created_by_user_id', $request->integer('user_id'));
        }
        if ($request->filled('market')) {
            $q->where('is_international', $request->string('market')->toString() === 'international');
        }

        return $q;
    }

    protected function kpiZero(): array
    {
        return ['started' => 0, 'paid' => 0, 'sales' => 0.0, 'profit' => 0.0, 'markup' => 0.0, 'commission' => 0.0, 'pax' => 0,
            'cancelled' => 0, 'failed' => 0, 'held' => 0, 'refunds' => 0.0, 'unique_customers' => 0];
    }

    protected function addKpi(array &$k, $b, bool $paid, float $amt, float $profit): void
    {
        $k['started']++;
        if ($paid) {
            $k['paid']++;
            $k['sales'] += $amt;
            $k['profit'] += $profit;
            $k['markup'] += (float) $b->markup_amount;
            $k['commission'] += (float) $b->commission_amount;
            $k['pax'] += (int) $b->passenger_count;
        }
        if (in_array($b->status, [Booking::STATUS_CANCELLED, Booking::STATUS_REFUNDED, Booking::STATUS_REFUND_PROCESSING], true)) {
            $k['cancelled']++;
            if ($b->status !== Booking::STATUS_CANCELLED) {
                $k['refunds'] += (float) $b->total_amount;
            }
        }
        $k['failed'] += $b->status === Booking::STATUS_FAILED ? 1 : 0;
        $k['held'] += $b->status === Booking::STATUS_HELD ? 1 : 0;
    }

    protected function kpiOut(array $k, array $p, int $searches): array
    {
        $row = fn ($key, $label, $now, $prev, $fmt = 'number', $better = 'up') => ['key' => $key, 'label' => $label, 'value' => round($now, 2),
            'prev' => round($prev, 2), 'change_pct' => InsightMath::pctChange((float) $now, (float) $prev), 'format' => $fmt, 'better' => $better];
        $rate = fn ($a, $b) => $b > 0 ? $a / $b * 100 : 0;

        return [
            $row('sales', 'Gross sales', $k['sales'], $p['sales'], 'money'),
            $row('bookings', 'Paid bookings', $k['paid'], $p['paid']),
            $row('profit', 'Net profit', $k['profit'], $p['profit'], 'money'),
            $row('margin', 'Profit margin', $rate($k['profit'], $k['sales']), $rate($p['profit'], $p['sales']), 'pct'),
            $row('aov', 'Avg booking value', $k['paid'] ? $k['sales'] / $k['paid'] : 0, $p['paid'] ? $p['sales'] / $p['paid'] : 0, 'money'),
            $row('pax', 'Travellers', $k['pax'], $p['pax']),
            $row('conversion', 'Paid / started', $rate($k['paid'], $k['started']), $rate($p['paid'], $p['started']), 'pct'),
            $row('cancel_rate', 'Cancellation rate', $rate($k['cancelled'], $k['paid']), $rate($p['cancelled'], $p['paid']), 'pct', 'down'),
            $row('failed', 'Failed bookings', $k['failed'], $p['failed'], 'number', 'down'),
            $row('refunds', 'Refunds', $k['refunds'], $p['refunds'], 'money', 'down'),
            $row('commission', 'Partner commission', $k['commission'], $p['commission'], 'money', 'neutral'),
            $row('look_to_book', 'Searches per booking', $k['paid'] ? $searches / $k['paid'] : 0, 0, 'number', 'down'),
        ];
    }

    protected function buckets(Carbon $from, Carbon $to, string $grain): array
    {
        $out = [];
        $c = $from->copy()->startOfDay();
        while ($c->lte($to)) {
            $key = $this->bucketKey($c, $grain);
            $out[$key] ??= ['period' => $key, 'label' => $grain === 'month' ? $c->format('M Y') : $c->format('d M'), 'bookings' => 0, 'paid' => 0, 'sales' => 0.0, 'profit' => 0.0, 'by_module' => []];
            $c->addDay();
        }

        return $out;
    }

    protected function bucketKey(Carbon $d, string $grain): string
    {
        return match ($grain) {
            'week' => $d->copy()->startOfWeek()->toDateString(),
            'month' => $d->format('Y-m'),
            default => $d->toDateString(),
        };
    }

    protected function names(array $by): array
    {
        return [
            'users' => User::query()->whereIn('id', array_filter(array_keys($by['user'])))->get(['id', 'name', 'role'])
                ->mapWithKeys(fn ($u) => [$u->id => $u->name.' ('.str_replace('_', ' ', $u->role).')'])->all(),
            'tenants' => Tenant::query()->whereIn('id', array_filter(array_keys($by['tenant'])))->pluck('name', 'id')->all(),
        ];
    }

    protected function routesAndCountries(array $ids): array
    {
        if (! $ids) {
            return [[], []];
        }
        $segs = collect();
        foreach (array_chunk($ids, 1000) as $chunk) {
            $segs = $segs->merge(BookingSegment::query()->whereIn('booking_id', $chunk)->orderBy('sequence')->get(['booking_id', 'origin', 'destination', 'sequence']));
        }
        $byBooking = $segs->groupBy('booking_id');
        $codes = $segs->pluck('destination')->merge($segs->pluck('origin'))->filter()->unique()->values();
        $airports = Airport::query()->whereIn('code', $codes)->get(['code', 'city', 'country_code', 'country_name'])->keyBy('code');
        $routes = [];
        $countries = [];
        foreach ($byBooking as $list) {
            $o = $list->first()->origin;
            $d = $list->sortBy('sequence')->first(fn ($s) => $s->destination !== $o)?->destination ?? $list->first()->destination;
            $rk = $o.'-'.$d;
            $routes[$rk] ??= ['route' => $rk, 'from' => $o, 'to' => $d, 'from_city' => $airports[$o]->city ?? $o, 'to_city' => $airports[$d]->city ?? $d, 'count' => 0];
            $routes[$rk]['count']++;
            $a = $airports[$d] ?? null;
            if ($a && $a->country_code) {
                $countries[$a->country_code] ??= ['code' => $a->country_code, 'name' => $a->country_name, 'count' => 0, 'sales' => 0.0];
                $countries[$a->country_code]['count']++;
            }
        }

        return [collect($routes)->sortByDesc('count')->take(15)->values()->all(), $countries];
    }

    protected function filterOptions(User $user, ?array $tenantIds): array
    {
        $scope = Booking::withoutTenantScope()->when($tenantIds !== null, fn ($q) => $q->whereIn('tenant_id', $tenantIds));

        return [
            'modules' => array_values(array_map(fn ($m) => ['value' => $m, 'label' => ucfirst($m)], ['flight', 'hotel', 'bus', 'cab', 'holiday', 'visa', 'cruise', 'activity', 'insurance'])),
            'channels' => [['value' => 'direct', 'label' => 'Direct (B2C)'], ['value' => 'agent', 'label' => 'Agents (B2B)'], ['value' => 'sub_agent', 'label' => 'Sub-agents'], ['value' => 'white_label', 'label' => 'White-label'], ['value' => 'api_partner', 'label' => 'API partners']],
            'statuses' => array_map(fn ($s) => ['value' => $s, 'label' => ucfirst(str_replace('_', ' ', $s))], self::PIPELINE),
            'suppliers' => (clone $scope)->whereNotNull('supplier_code')->distinct()->orderBy('supplier_code')->pluck('supplier_code')->values(),
            'tenants' => Tenant::query()->when($tenantIds !== null, fn ($q) => $q->whereIn('id', $tenantIds))->orderBy('name')->limit(300)->get(['id', 'name', 'type']),
            'users' => User::query()->whereIn('id', (clone $scope)->whereNotNull('created_by_user_id')->where('created_at', '>=', now()->subYear())
                ->select('created_by_user_id')->groupBy('created_by_user_id')->orderByRaw('COUNT(*) DESC')->limit(100)->pluck('created_by_user_id'))
                ->orderBy('name')->get(['id', 'name', 'role']),
        ];
    }

    /** Plain-English findings, most important first. Computed here — no AI subscription. */
    protected function insights(array $d, array $k, array $p, ?array $tenantIds, Request $request): array
    {
        $out = [];
        $add = function ($level, $title, $text, $link = null) use (&$out) {
            $out[] = compact('level', 'title', 'text', 'link');
        };
        $money = fn ($v) => '₹'.number_format($v, 0);

        $ch = InsightMath::pctChange($k['sales'], $p['sales']);
        if ($ch !== null && $k['sales'] + $p['sales'] > 0) {
            $add($ch >= 0 ? 'good' : 'warn', 'Sales '.($ch >= 0 ? 'up' : 'down').' '.abs($ch).'%',
                'Gross sales were '.$money($k['sales']).' against '.$money($p['sales']).' in the previous '.$d['range']['days'].' days.');
        }
        $mods = collect($d['by_module'])->filter(fn ($m) => $m['change_pct'] !== null && ($m['sales'] > 0 || $m['prev_sales'] > 0));
        if ($best = $mods->sortByDesc('change_pct')->first()) {
            if ($best['change_pct'] > 10) {
                $add('good', ucfirst($best['key']).' growing fastest', ucfirst($best['key']).' sales grew '.$best['change_pct'].'% to '.$money($best['sales']).'.');
            }
        }
        if (($worst = $mods->sortBy('change_pct')->first()) && $worst['change_pct'] < -15) {
            $add('warn', ucfirst($worst['key']).' slowing', ucfirst($worst['key']).' sales fell '.abs($worst['change_pct']).'% to '.$money($worst['sales']).'. Check prices, supplier results and offers.');
        }
        foreach ($d['by_supplier'] as $s) {
            if ($s['count'] >= 5 && $s['success_rate'] !== null && $s['success_rate'] < 90 && $s['key'] !== 'own') {
                $add('bad', 'Supplier '.$s['key'].' failing', round(100 - $s['success_rate'], 1).'% of '.$s['count'].' bookings failed. Consider lowering its priority in Supplier routing.', '/supplier-routing');
            }
        }
        if ($k['paid'] >= 10 && $k['cancelled'] / $k['paid'] > 0.15) {
            $add('warn', 'High cancellations', round($k['cancelled'] / $k['paid'] * 100, 1).'% of paid bookings were cancelled or refunded.');
        }
        if ($k['held'] > 0) {
            $add('info', $k['held'].' bookings waiting for payment', 'Held bookings not yet paid. Open them, or set an AI & automation rule to remind customers.', '/bookings-desk?status=held');
        }
        $daily = array_column($d['series'], 'paid');
        if ($d['range']['grain'] === 'day' && ($z = InsightMath::zLast($daily)) !== null && abs($z) >= 2) {
            $add($z > 0 ? 'good' : 'warn', 'Unusual day', 'The latest day had '.end($daily).' paid bookings, '.($z > 0 ? 'well above' : 'well below').' the usual for this period (z = '.$z.').');
        }
        if ($d['forecast'] && array_sum($d['forecast']['sales']) > 0) {
            $add('info', 'Next 14 days forecast', 'At the current trend and weekday pattern, expect about '.$money(array_sum($d['forecast']['sales'])).' in sales over the next 14 days.');
        }
        $flat = [];
        foreach ($d['heatmap'] as $wd => $hours) {
            foreach ($hours as $h => $v) {
                $flat[] = [$v, $wd, $h];
            }
        }
        usort($flat, fn ($a, $b) => $b[0] <=> $a[0]);
        if (($flat[0][0] ?? 0) >= 3) {
            $wd = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'][$flat[0][1]];
            $add('info', 'Peak booking time', 'Most bookings come in on '.$wd.'s around '.sprintf('%02d:00', $flat[0][2]).'. Time offers and campaigns for then.');
        }
        if ($r = $d['routes'][0] ?? null) {
            $add('info', 'Top route '.$r['from_city'].' → '.$r['to_city'], $r['count'].' paid flight bookings. Feature it on the homepage and set a fare alert campaign.');
        }

        // Risk scan of the last 7 days (max 300 bookings), with the same fraud
        // rules and review score the booking flow uses (Admin settings › Fraud).
        $recent = $this->filtered($request, $tenantIds)->where('created_at', '>=', now()->subDays(7))
            ->whereNotIn('status', [Booking::STATUS_CART, Booking::STATUS_FAILED])->with('createdBy')->latest('id')->limit(300)->get();
        if ($recent->isNotEmpty()) {
            $fraud = app(FraudService::class);
            $review = (int) (app(SettingsService::class)->get('fraud')['review_score'] ?? 50);
            $risky = $recent->map(fn ($b) => ['b' => $b] + $fraud->score($b))->filter(fn ($r) => $r['score'] >= $review);
            if ($risky->isNotEmpty()) {
                $top = $risky->sortByDesc('score')->first();
                $add('bad', $risky->count().' high-risk booking'.($risky->count() > 1 ? 's' : '').' this week',
                    'Highest: '.$top['b']->booking_code.' (score '.$top['score'].': '.implode(', ', $top['reasons']).').', '/bookings-desk?open='.$top['b']->id);
            }
        }

        $order = ['bad' => 0, 'warn' => 1, 'good' => 2, 'info' => 3];
        usort($out, fn ($a, $b) => $order[$a['level']] <=> $order[$b['level']]);

        return $out;
    }
}
