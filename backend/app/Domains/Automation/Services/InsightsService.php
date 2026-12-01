<?php

namespace App\Domains\Automation\Services;

use App\Domains\Automation\Models\AutomationRun;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingSegment;
use App\Domains\Marketing\Models\SearchEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The "AI insights" on the AI & automation page, worked out from the
 * platform's own data with plain statistics (no paid service):
 *  - forecast of bookings and sales for the next 14 days (Holt-Winters);
 *  - anomalies: yesterday against the 4 weeks before (z-score), per metric
 *    and per supplier failure rate;
 *  - demand: routes searched and booked most, rising week on week, and
 *    routes searched a lot but rarely booked (price / margin opportunity);
 *  - customer segments (recency, frequency, value) with people to win back;
 *  - cross-sell: flyers with a trip coming up and no hotel booked;
 *  - a plain-language morning briefing that ties it together.
 */
class InsightsService
{
    public const BOOKED = [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED, Booking::STATUS_CANCELLED, Booking::STATUS_REFUND_PROCESSING, Booking::STATUS_REFUNDED];

    public function overview(?Carbon $today = null): array
    {
        $today = ($today ?? now())->copy()->startOfDay();
        $daily = $this->daily($today, 56);
        $bookings = array_column($daily, 'bookings');
        $revenue = array_column($daily, 'revenue');
        $fb = Forecaster::holtWinters($bookings, 14);
        $fr = Forecaster::holtWinters($revenue, 14);
        $days = [];
        for ($h = 1; $h <= 14; $h++) {
            $days[] = $today->copy()->addDays($h - 1)->toDateString();
        }

        $out = [
            'generated_at' => now()->toIso8601String(),
            'history' => $daily,
            'forecast' => [
                'days' => $days,
                'bookings' => $fb['forecast'], 'bookings_low' => $fb['lower'], 'bookings_high' => $fb['upper'],
                'revenue' => $fr['forecast'], 'revenue_low' => $fr['lower'], 'revenue_high' => $fr['upper'],
                'method' => $fb['method'],
                'next_7_bookings' => round(array_sum(array_slice($fb['forecast'], 0, 7))),
                'next_7_revenue' => round(array_sum(array_slice($fr['forecast'], 0, 7)), 2),
                'last_7_bookings' => array_sum(array_slice($bookings, -7)),
                'last_7_revenue' => round(array_sum(array_slice($revenue, -7)), 2),
            ],
            'anomalies' => $this->anomalies($daily, $today),
            'demand' => $this->demand($today),
            'segments' => $this->segments($today),
            'cross_sell' => $this->crossSell($today),
            'automation' => $this->automationStats($today),
        ];
        $out['briefing'] = $this->briefing($out);

        return $out;
    }

    /** One row per day (oldest first) up to yesterday, plus today so far is excluded. */
    public function daily(Carbon $today, int $days): array
    {
        $from = $today->copy()->subDays($days);
        $rows = Booking::withoutTenantScope()->where('created_at', '>=', $from)->where('created_at', '<', $today)
            ->get(['id', 'status', 'total_amount', 'gross_amount', 'markup_amount', 'created_at', 'module', 'supplier_code']);
        $by = [];
        for ($d = $from->copy(); $d->lt($today); $d->addDay()) {
            $by[$d->toDateString()] = ['date' => $d->toDateString(), 'bookings' => 0, 'revenue' => 0.0, 'margin' => 0.0, 'failed' => 0, 'cancelled' => 0, 'held' => 0];
        }
        foreach ($rows as $b) {
            $k = $b->created_at->toDateString();
            if (! isset($by[$k])) {
                continue;
            }
            if (in_array($b->status, self::BOOKED, true)) {
                $by[$k]['bookings']++;
                $by[$k]['revenue'] += (float) ($b->total_amount > 0 ? $b->total_amount : $b->gross_amount);
                $by[$k]['margin'] += (float) $b->markup_amount;
            }
            if ($b->status === Booking::STATUS_FAILED) {
                $by[$k]['failed']++;
            }
            if (in_array($b->status, [Booking::STATUS_CANCELLED, Booking::STATUS_REFUND_PROCESSING, Booking::STATUS_REFUNDED], true)) {
                $by[$k]['cancelled']++;
            }
            if ($b->status === Booking::STATUS_HELD) {
                $by[$k]['held']++;
            }
        }

        return array_values(array_map(fn ($r) => ['revenue' => round($r['revenue'], 2), 'margin' => round($r['margin'], 2)] + $r, $by));
    }

    /** Yesterday against the 28 days before it. */
    public function anomalies(array $daily, Carbon $today): array
    {
        if (count($daily) < 15) {
            return [];
        }
        $y = end($daily);
        $hist = array_slice($daily, -29, 28);
        $out = [];
        $check = function (string $metric, string $label, float $value, array $history, bool $upIsBad, float $minChange) use (&$out) {
            $mean = Forecaster::mean($history);
            // Counts vary at least like a Poisson process (sd ≈ √mean), sales by ~10 %:
            // a quiet history (all zeros) must not make every small change "unusual".
            $z = Forecaster::zScore($value, $history, $metric === 'revenue' ? max(1.0, 0.1 * $mean) : sqrt(max(1.0, $mean)));
            if (abs($z) >= 2 && abs($value - $mean) >= $minChange) {
                $up = $value > $mean;
                $out[] = [
                    'metric' => $metric, 'label' => $label, 'value' => round($value, 2), 'usual' => round($mean, 2), 'z' => round($z, 1),
                    'direction' => $up ? 'up' : 'down', 'severity' => ($up === $upIsBad) ? (abs($z) >= 3 ? 'high' : 'medium') : 'good',
                    'text' => sprintf('%s yesterday: %s (usually about %s).', $label, $metric === 'revenue' ? self::money($value) : self::fmt($value), $metric === 'revenue' ? self::money($mean) : self::fmt($mean)),
                ];
            }
        };
        $check('bookings', 'Bookings', $y['bookings'], array_column($hist, 'bookings'), false, 2);
        $check('revenue', 'Sales', $y['revenue'], array_column($hist, 'revenue'), false, 1000);
        $check('failed', 'Failed bookings', $y['failed'], array_column($hist, 'failed'), true, 2);
        $check('cancelled', 'Cancellations', $y['cancelled'], array_column($hist, 'cancelled'), true, 2);

        // Supplier failure rate, last 24 h against the 4 weeks before.
        $since = $today->copy()->subDays(29);
        $rows = Booking::withoutTenantScope()->where('created_at', '>=', $since)->whereNotNull('supplier_code')
            ->whereIn('status', [...self::BOOKED, Booking::STATUS_FAILED])->get(['supplier_code', 'status', 'created_at']);
        foreach ($rows->groupBy('supplier_code') as $code => $list) {
            $recent = $list->filter(fn ($b) => $b->created_at->gte($today->copy()->subDay()));
            $before = $list->filter(fn ($b) => $b->created_at->lt($today->copy()->subDay()));
            if ($recent->count() < 3) {
                continue;
            }
            $rate = $recent->where('status', Booking::STATUS_FAILED)->count() / $recent->count();
            $usual = $before->count() ? $before->where('status', Booking::STATUS_FAILED)->count() / $before->count() : 0;
            if ($rate >= 0.2 && $rate >= $usual * 2) {
                $out[] = ['metric' => 'supplier_failures', 'label' => "Supplier {$code} failures", 'value' => round($rate * 100), 'usual' => round($usual * 100), 'z' => null,
                    'direction' => 'up', 'severity' => $rate >= 0.5 ? 'high' : 'medium',
                    'text' => sprintf('Supplier %s failed %d%% of bookings in the last day (usually %d%%). Check its balance and connection, or route to another supplier.', $code, round($rate * 100), round($usual * 100))];
            }
        }

        return $out;
    }

    /** Routes and cities: searched, booked, conversion, trend. */
    public function demand(Carbon $today): array
    {
        $w1 = $today->copy()->subDays(7);
        $w2 = $today->copy()->subDays(14);
        $searches = SearchEvent::query()->where('searched_at', '>=', $w2)->get(['module', 'summary', 'searched_at']);
        $booked = BookingSegment::query()->join('bookings', 'bookings.id', '=', 'booking_segments.booking_id')
            ->where('bookings.created_at', '>=', $w2)->whereIn('bookings.status', self::BOOKED)
            ->where('booking_segments.sequence', '<=', 1)
            ->get(['bookings.id as bid', 'bookings.module', 'bookings.created_at', 'booking_segments.origin', 'booking_segments.destination']);

        $routes = [];
        $touch = function (string $key, string $module) use (&$routes) {
            $routes[$key] ??= ['route' => $key, 'module' => $module, 'searches' => 0, 'searches_prev' => 0, 'bookings' => 0, 'bookings_prev' => 0];
        };
        foreach ($searches as $s) {
            $key = $s->summary;
            $touch($key, $s->module);
            $routes[$key][$s->searched_at->gte($w1) ? 'searches' : 'searches_prev']++;
        }
        foreach ($booked->unique('bid') as $b) {
            if (! $b->origin || ! $b->destination) {
                continue;
            }
            $key = $b->module === 'hotel' ? 'Hotels in '.$b->destination : strtoupper($b->origin).' → '.strtoupper($b->destination);
            $touch($key, $b->module);
            $routes[$key][Carbon::parse($b->created_at)->gte($w1) ? 'bookings' : 'bookings_prev']++;
        }
        $list = collect($routes)->map(function ($r) {
            $r['conversion'] = $r['searches'] > 0 ? round(min(1, $r['bookings'] / $r['searches']) * 100, 1) : null;
            $prev = $r['searches_prev'] + $r['bookings_prev'];
            $now = $r['searches'] + $r['bookings'];
            $r['growth'] = $prev > 0 ? round(($now - $prev) / $prev * 100) : ($now > 0 ? 100 : 0);

            return $r;
        });

        $suggestions = [];
        foreach ($list as $r) {
            if ($r['searches'] >= 10 && ($r['conversion'] ?? 0) < 3) {
                $suggestions[] = ['route' => $r['route'], 'kind' => 'lower_price', 'text' => "{$r['route']}: {$r['searches']} searches but only {$r['bookings']} bookings this week. Try a smaller margin or a route coupon."];
            } elseif ($r['bookings'] >= 5 && ($r['conversion'] ?? 0) >= 20) {
                $suggestions[] = ['route' => $r['route'], 'kind' => 'raise_margin', 'text' => "{$r['route']}: {$r['conversion']}% of searches book. Demand is strong; a slightly higher margin is likely fine."];
            }
        }

        return [
            'top' => $list->sortByDesc(fn ($r) => $r['bookings'] * 5 + $r['searches'])->take(10)->values(),
            'rising' => $list->filter(fn ($r) => $r['searches'] + $r['bookings'] >= 3 && $r['growth'] >= 30)->sortByDesc('growth')->take(6)->values(),
            'suggestions' => array_slice($suggestions, 0, 8),
        ];
    }

    /** Recency / frequency / value per customer (by contact email), last 365 days. */
    public function segments(Carbon $today): array
    {
        $rows = Booking::withoutTenantScope()->where('created_at', '>=', $today->copy()->subDays(365))
            ->whereIn('status', [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED])->whereNotNull('contact_email')
            ->get(['contact_email', 'total_amount', 'created_at']);
        $groups = ['champions' => 0, 'loyal' => 0, 'new' => 0, 'at_risk' => 0, 'lost' => 0, 'regular' => 0];
        $winBack = [];
        foreach ($rows->groupBy(fn ($b) => strtolower($b->contact_email)) as $email => $list) {
            $n = $list->count();
            $value = (float) $list->sum('total_amount');
            $days = (int) $list->max('created_at')->diffInDays($today);
            $seg = match (true) {
                $n >= 3 && $days <= 60 => 'champions',
                $n >= 2 && $days <= 120 => 'loyal',
                $n === 1 && $days <= 30 => 'new',
                $n >= 2 && $days > 120 => 'at_risk',
                $n === 1 && $days > 180 => 'lost',
                default => 'regular',
            };
            $groups[$seg]++;
            if ($seg === 'at_risk') {
                $winBack[] = ['email' => $email, 'bookings' => $n, 'value' => round($value, 2), 'days_since' => $days];
            }
        }
        usort($winBack, fn ($a, $b) => $b['value'] <=> $a['value']);

        return ['counts' => $groups, 'customers' => array_sum($groups), 'win_back' => array_slice($winBack, 0, 10)];
    }

    /** Flyers with a trip in the next 30 days and no hotel booked for it. */
    public function crossSell(Carbon $today): array
    {
        $flights = Booking::withoutTenantScope()->with('segments')->where('module', Booking::MODULE_FLIGHT)
            ->whereIn('status', [Booking::STATUS_TICKETED, Booking::STATUS_CONFIRMED])
            ->whereBetween('travel_date_start', [$today->toDateString(), $today->copy()->addDays(30)->toDateString()])
            ->whereNotNull('contact_email')->limit(500)->get();
        if ($flights->isEmpty()) {
            return ['count' => 0, 'value' => 0, 'list' => []];
        }
        $hotelsBy = Booking::withoutTenantScope()->where('module', Booking::MODULE_HOTEL)
            ->whereIn('status', [Booking::STATUS_TICKETED, Booking::STATUS_CONFIRMED, Booking::STATUS_HELD])
            ->whereIn('contact_email', $flights->pluck('contact_email')->unique())
            ->where('travel_date_start', '>=', $today->copy()->subDay()->toDateString())->get(['contact_email', 'travel_date_start'])
            ->groupBy(fn ($b) => strtolower($b->contact_email));
        $list = [];
        foreach ($flights as $f) {
            $hotels = $hotelsBy[strtolower($f->contact_email)] ?? collect();
            $covered = $hotels->contains(fn ($h) => abs($h->travel_date_start->diffInDays($f->travel_date_start, false)) <= 2);
            if (! $covered) {
                $seg = $f->segments->sortBy('sequence')->first();
                $list[] = ['booking_id' => $f->id, 'booking_code' => $f->booking_code, 'email' => $f->contact_email,
                    'destination' => $seg?->destination, 'travel_date' => $f->travel_date_start?->toDateString(), 'passengers' => $f->passenger_count];
            }
        }

        return ['count' => count($list), 'list' => array_slice($list, 0, 15)];
    }

    public function automationStats(Carbon $today): array
    {
        $since = $today->copy()->subDays(30);
        $runs = AutomationRun::query()->where('created_at', '>=', $since)->get(['kind', 'outcome', 'summary']);

        return [
            'auto_ticketed' => $runs->where('kind', 'auto_ticketing')->where('outcome', 'done')->count(),
            'auto_ticket_failures' => $runs->where('kind', 'auto_ticketing')->where('outcome', 'failed')->filter(fn ($r) => str_starts_with((string) $r->summary, 'Could not'))->count(),
            'rule_actions' => $runs->where('kind', 'rule')->where('outcome', 'done')->count(),
            'waiting_retry' => Booking::withoutTenantScope()->whereIn('status', [Booking::STATUS_FAILED, Booking::STATUS_CONFIRMED])
                ->where('metadata', 'like', '%"state":"retrying"%')->count(),
        ];
    }

    /** A plain-language summary built from the numbers above (no AI needed). */
    public function briefing(array $o): array
    {
        $f = $o['forecast'];
        $lines = [];
        $trend = $f['last_7_bookings'] > 0 ? round(($f['next_7_bookings'] - $f['last_7_bookings']) / $f['last_7_bookings'] * 100) : null;
        $lines[] = sprintf('Last 7 days: %d bookings worth %s. Expected next 7 days: about %d bookings (%s)%s.',
            $f['last_7_bookings'], self::money($f['last_7_revenue']), $f['next_7_bookings'], self::money($f['next_7_revenue']),
            $trend === null ? '' : ($trend >= 0 ? ", {$trend}% up" : ', '.abs($trend).'% down'));
        foreach (array_slice($o['anomalies'], 0, 3) as $a) {
            $lines[] = ($a['severity'] === 'good' ? 'Good news: ' : 'Watch: ').$a['text'];
        }
        if ($o['demand']['rising']->isNotEmpty()) {
            $r = $o['demand']['rising']->first();
            $lines[] = "Rising demand: {$r['route']} (+{$r['growth']}% week on week).";
        }
        foreach (array_slice($o['demand']['suggestions'], 0, 2) as $s) {
            $lines[] = 'Idea: '.$s['text'];
        }
        if ($o['cross_sell']['count'] > 0) {
            $lines[] = "{$o['cross_sell']['count']} flyers have a trip in the next 30 days and no hotel booked: a hotel offer could convert.";
        }
        if (($o['segments']['counts']['at_risk'] ?? 0) > 0) {
            $lines[] = "{$o['segments']['counts']['at_risk']} repeat customers have not booked for 4+ months: send them a win-back offer.";
        }
        $a = $o['automation'];
        if ($a['auto_ticketed'] || $a['auto_ticket_failures'] || $a['waiting_retry']) {
            $lines[] = "Auto-ticketing (30 days): {$a['auto_ticketed']} ".($a['auto_ticketed'] === 1 ? 'booking' : 'bookings')." rescued, {$a['auto_ticket_failures']} handed to staff, {$a['waiting_retry']} retrying now.";
        }

        return ['lines' => $lines, 'text' => implode("\n", $lines), 'source' => 'rules'];
    }

    /** ₹ with Indian digit grouping: ₹15,12,374. */
    public static function money(float $v): string
    {
        $n = (string) (int) round(abs($v));
        $last3 = substr($n, -3);
        $rest = substr($n, 0, -3);
        $out = $rest !== '' ? preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest).','.$last3 : $last3;

        return ($v < 0 ? '-' : '').'₹'.$out;
    }

    public static function fmt(float $v): string
    {
        return abs($v) >= 1000 ? number_format($v, 0) : (string) round($v, 1);
    }
}
