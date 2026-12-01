<?php

namespace App\Domains\Automation\Services;

use App\Domains\Booking\Models\Booking;
use Illuminate\Support\Carbon;

/**
 * "Ask your data": a question in plain English ("sales by service last
 * month", "how many hotel bookings failed this week", "top routes in the
 * last 90 days") becomes a query over bookings and comes back as a sentence,
 * a table and a chart. Understanding the question is done with built-in
 * word rules (free); when an AI key is set up it is used only to turn an
 * unusual question into the same small query plan, never to make numbers up.
 */
class AskDataService
{
    public const METRICS = [
        'bookings' => ['label' => 'Bookings', 'words' => ['booking', 'bookings', 'how many', 'count', 'number of', 'orders', 'pnr']],
        'sales' => ['label' => 'Sales', 'words' => ['sales', 'revenue', 'turnover', 'gmv', 'sold', 'income', 'amount']],
        'margin' => ['label' => 'Margin', 'words' => ['margin', 'markup', 'profit', 'earning', 'earned']],
        'average' => ['label' => 'Average booking value', 'words' => ['average', 'avg', 'aov', 'basket', 'ticket size']],
        'cancellations' => ['label' => 'Cancellations', 'words' => ['cancel', 'cancelled', 'cancellations', 'refund', 'refunds', 'refunded']],
        'failed' => ['label' => 'Failed bookings', 'words' => ['fail', 'failed', 'failure', 'failures', 'error']],
        'passengers' => ['label' => 'Travellers', 'words' => ['passenger', 'passengers', 'traveller', 'travellers', 'pax', 'guests']],
    ];

    public const GROUPS = [
        'module' => ['by service', 'by module', 'per service', 'each service', 'by product', 'which service'],
        'day' => ['by day', 'daily', 'per day', 'each day', 'trend', 'day wise', 'daywise'],
        'month' => ['by month', 'monthly', 'per month', 'month wise', 'monthwise'],
        'channel' => ['by channel', 'per channel', 'b2b', 'b2c', 'channel'],
        'supplier' => ['by supplier', 'per supplier', 'supplier wise', 'which supplier', 'suppliers'],
        'account' => ['by account', 'by agent', 'by partner', 'per agent', 'agent wise', 'top agents', 'top partners', 'which agent'],
        'route' => ['by route', 'top routes', 'routes', 'destinations', 'by destination', 'sectors'],
        'status' => ['by status', 'per status', 'status wise'],
    ];

    public const MODULE_WORDS = [
        'flight' => ['flight', 'flights', 'air', 'airline'], 'hotel' => ['hotel', 'hotels', 'stay', 'stays'], 'bus' => ['bus', 'buses'],
        'cab' => ['cab', 'cabs', 'taxi'], 'holiday' => ['holiday', 'holidays', 'package', 'packages'], 'insurance' => ['insurance'],
        'visa' => ['visa', 'visas'], 'cruise' => ['cruise', 'cruises'], 'activity' => ['activity', 'activities', 'tour', 'tours'],
    ];

    public function __construct(protected AiProvider $ai) {}

    public function ask(string $question, ?int $userId = null, ?Carbon $now = null): array
    {
        $now ??= now();
        $plan = $this->parse($question, $now);
        if (! $plan['understood'] && $this->ai->enabled('insights')) {
            $plan = $this->parseWithAi($question, $now, $userId) ?? $plan;
        }
        $result = $this->run($plan);
        $result['plan'] = $plan;
        $result['question'] = $question;

        return $result;
    }

    /** Word rules: metric, grouping, service filter, period. */
    public function parse(string $question, Carbon $now): array
    {
        $q = ' '.mb_strtolower(preg_replace('/[^\pL\pN\s]/u', ' ', $question)).' ';
        $metric = null;
        // Most specific first: "average sales" is an average, "failed bookings" are failures.
        foreach (['average', 'margin', 'failed', 'cancellations', 'passengers', 'sales', 'bookings'] as $key) {
            foreach (self::METRICS[$key]['words'] as $w) {
                if ($metric === null && preg_match('/\b'.preg_quote($w, '/').'/u', $q)) {
                    $metric = $key;
                }
            }
        }
        $group = null;
        foreach (self::GROUPS as $key => $words) {
            foreach ($words as $w) {
                if (str_contains($q, ' '.$w.' ')) {
                    $group ??= $key;
                }
            }
        }
        if (! $group && preg_match('/\b(top|best|most|which)\b/', $q)) {
            $group = str_contains($q, 'agent') || str_contains($q, 'partner') ? 'account' : (str_contains($q, 'supplier') ? 'supplier' : (str_contains($q, 'route') || str_contains($q, 'destination') ? 'route' : 'module'));
        }
        $modules = [];
        foreach (self::MODULE_WORDS as $mod => $words) {
            foreach ($words as $w) {
                if (preg_match('/\b'.preg_quote($w, '/').'\b/u', $q)) {
                    $modules[] = $mod;
                    break;
                }
            }
        }
        [$from, $to, $periodLabel, $periodFound] = $this->period($q, $now);

        return [
            'understood' => $metric !== null || $group !== null || $periodFound,
            'metric' => $metric ?? 'bookings',
            'group' => $group,
            'modules' => array_values(array_unique($modules)),
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'period' => $periodLabel,
        ];
    }

    /** @return array{0: Carbon, 1: Carbon, 2: string, 3: bool} */
    protected function period(string $q, Carbon $now): array
    {
        $d = $now->copy()->startOfDay();
        $map = [
            'today' => [$d->copy(), $d->copy(), 'today'],
            'yesterday' => [$d->copy()->subDay(), $d->copy()->subDay(), 'yesterday'],
            'this week' => [$d->copy()->startOfWeek(), $d->copy(), 'this week'],
            'last week' => [$d->copy()->subWeek()->startOfWeek(), $d->copy()->subWeek()->endOfWeek()->startOfDay(), 'last week'],
            'this month' => [$d->copy()->startOfMonth(), $d->copy(), 'this month'],
            'last month' => [$d->copy()->subMonthNoOverflow()->startOfMonth(), $d->copy()->subMonthNoOverflow()->endOfMonth()->startOfDay(), 'last month'],
            'this year' => [$d->copy()->startOfYear(), $d->copy(), 'this year'],
            'last year' => [$d->copy()->subYear()->startOfYear(), $d->copy()->subYear()->endOfYear()->startOfDay(), 'last year'],
            'this quarter' => [$d->copy()->firstOfQuarter(), $d->copy(), 'this quarter'],
        ];
        foreach ($map as $words => $p) {
            if (str_contains($q, ' '.$words.' ')) {
                return [$p[0], $p[1], $p[2], true];
            }
        }
        if (preg_match('/\b(?:last|past|previous)\s+(\d{1,3})\s+(day|days|week|weeks|month|months)\b/', $q, $m)) {
            $n = (int) $m[1];
            $days = str_starts_with($m[2], 'week') ? $n * 7 : (str_starts_with($m[2], 'month') ? $n * 30 : $n);

            return [$d->copy()->subDays(max(1, $days) - 1), $d->copy(), "last {$n} {$m[2]}", true];
        }
        if (preg_match('/\b(\d{1,3})\s+days\b/', $q, $m)) {
            return [$d->copy()->subDays(max(1, (int) $m[1]) - 1), $d->copy(), "last {$m[1]} days", true];
        }

        return [$d->copy()->subDays(29), $d->copy(), 'last 30 days', false];
    }

    protected function parseWithAi(string $question, Carbon $now, ?int $userId): ?array
    {
        $system = 'You convert a travel-business question into a JSON query plan. Reply with JSON only: '
            .'{"metric": one of '.implode('|', array_keys(self::METRICS)).', "group": null or one of '.implode('|', array_keys(self::GROUPS))
            .', "modules": array of '.implode('|', array_keys(self::MODULE_WORDS)).', "from": "YYYY-MM-DD", "to": "YYYY-MM-DD"}. Today is '.$now->toDateString().'.';
        $reply = $this->ai->complete($system, [['role' => 'user', 'text' => mb_substr($question, 0, 300)]], 150, 'ask_data', $userId);
        if (! $reply || ! preg_match('/\{.*\}/s', $reply, $m)) {
            return null;
        }
        $j = json_decode($m[0], true);
        if (! is_array($j) || ! isset(self::METRICS[$j['metric'] ?? ''])) {
            return null;
        }
        try {
            $from = Carbon::parse($j['from'] ?? $now->copy()->subDays(29));
            $to = Carbon::parse($j['to'] ?? $now);
        } catch (\Throwable) {
            return null;
        }

        return [
            'understood' => true, 'by_ai' => true,
            'metric' => $j['metric'],
            'group' => isset(self::GROUPS[$j['group'] ?? '']) ? $j['group'] : null,
            'modules' => array_values(array_intersect((array) ($j['modules'] ?? []), array_keys(self::MODULE_WORDS))),
            'from' => $from->toDateString(), 'to' => min($to, $now)->toDateString(),
            'period' => $from->toDateString().' to '.$to->toDateString(),
        ];
    }

    public function run(array $plan): array
    {
        $q = Booking::withoutTenantScope()->with('tenant:id,name')
            ->whereBetween('created_at', [Carbon::parse($plan['from'])->startOfDay(), Carbon::parse($plan['to'])->endOfDay()]);
        if ($plan['modules']) {
            $q->whereIn('module', $plan['modules']);
        }
        $metric = $plan['metric'];
        $statuses = match ($metric) {
            'failed' => [Booking::STATUS_FAILED],
            'cancellations' => [Booking::STATUS_CANCELLED, Booking::STATUS_REFUND_PROCESSING, Booking::STATUS_REFUNDED],
            default => $plan['group'] === 'status' ? null : InsightsService::BOOKED,
        };
        if ($statuses) {
            $q->whereIn('status', $statuses);
        }
        $rows = $q->with('segments')->limit(20000)->get();

        $value = function ($list) use ($metric) {
            return match ($metric) {
                'sales' => round((float) $list->sum(fn ($b) => (float) ($b->total_amount > 0 ? $b->total_amount : $b->gross_amount)), 2),
                'margin' => round((float) $list->sum(fn ($b) => (float) $b->markup_amount), 2),
                'average' => $list->count() ? round((float) $list->avg(fn ($b) => (float) ($b->total_amount > 0 ? $b->total_amount : $b->gross_amount)), 2) : 0,
                'passengers' => (int) $list->sum('passenger_count'),
                default => $list->count(),
            };
        };
        $labels = ['flight' => 'Flights', 'hotel' => 'Hotels', 'bus' => 'Buses', 'cab' => 'Cabs', 'holiday' => 'Holidays', 'insurance' => 'Insurance', 'visa' => 'Visa', 'cruise' => 'Cruises', 'activity' => 'Activities'];
        $keyFn = match ($plan['group']) {
            'module' => fn ($b) => $labels[$b->module] ?? $b->module,
            'day' => fn ($b) => $b->created_at->toDateString(),
            'month' => fn ($b) => $b->created_at->format('Y-m'),
            'channel' => fn ($b) => str_replace('_', ' ', (string) $b->channel),
            'supplier' => fn ($b) => $b->supplier_code ?: 'Own / offline',
            'account' => fn ($b) => $b->tenant?->name ?? '#'.$b->tenant_id,
            'route' => function ($b) {
                $s = $b->segments->sortBy('sequence')->first();

                return $s && $s->origin ? strtoupper($s->origin).' → '.strtoupper((string) $s->destination) : ($s?->destination ?: 'Other');
            },
            'status' => fn ($b) => $b->status,
            default => null,
        };

        $table = [];
        if ($keyFn) {
            foreach ($rows->groupBy($keyFn) as $k => $list) {
                $table[] = ['label' => (string) $k, 'value' => $value($list), 'count' => $list->count()];
            }
            if (in_array($plan['group'], ['day', 'month'], true)) {
                usort($table, fn ($a, $b) => strcmp($a['label'], $b['label']));
            } else {
                usort($table, fn ($a, $b) => $b['value'] <=> $a['value']);
                $table = array_slice($table, 0, 15);
            }
        }
        $total = $value($rows);
        $mLabel = self::METRICS[$metric]['label'];
        $money = in_array($metric, ['sales', 'margin', 'average'], true);
        $fmt = fn ($v) => $money ? InsightsService::money((float) $v) : number_format((float) $v);
        $scope = $plan['modules'] ? ' for '.implode(', ', array_map(fn ($m) => strtolower($labels[$m] ?? $m), $plan['modules'])) : '';
        $answer = "{$mLabel}{$scope}, {$plan['period']}: {$fmt($total)}.";
        if ($table && ! in_array($plan['group'], ['day', 'month'], true)) {
            $answer .= " Top: {$table[0]['label']} ({$fmt($table[0]['value'])})".(isset($table[1]) ? ", then {$table[1]['label']} ({$fmt($table[1]['value'])})" : '').'.';
        }

        return [
            'answer' => $answer,
            'total' => $total,
            'metric_label' => $mLabel,
            'money' => $money,
            'rows' => $table,
            'chart' => in_array($plan['group'], ['day', 'month'], true) ? 'line' : ($table ? 'bar' : null),
        ];
    }

    /** Questions shown as one-tap examples. */
    public static function examples(): array
    {
        return [
            'Sales by service this month',
            'How many bookings failed this week by supplier',
            'Top routes in the last 90 days',
            'Margin by agent last month',
            'Daily bookings last 30 days',
            'Average booking value for hotels this year',
            'Cancellations by service last 3 months',
        ];
    }
}
