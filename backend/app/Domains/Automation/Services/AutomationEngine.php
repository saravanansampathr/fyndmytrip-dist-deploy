<?php

namespace App\Domains\Automation\Services;

use App\Domains\Automation\Models\AutomationRule;
use App\Domains\Automation\Models\AutomationRun;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\GroupEnquiry;
use App\Domains\Booking\Services\BookingLifecycle;
use App\Domains\Booking\Services\BookingStatusService;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Reporting\Models\FraudFlag;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Booking automations. Each rule watches for a situation (its trigger),
 * narrowed by conditions (service, channel, minimum amount, minutes...),
 * and takes one action on every booking or request that matches. A rule
 * acts at most once per subject (unique run row), so running often is
 * safe. "AI" here is the risk scorer, forecasting and anomaly maths in
 * this folder: no outside service and no subscription.
 */
class AutomationEngine
{
    public const TRIGGERS = [
        'hold_expiring' => ['Held booking not paid', 'A booking is held but not paid after the minutes you set.', ['minutes' => 30]],
        'booking_stuck' => ['Paid but not ticketed', 'Payment went through but the supplier has not ticketed or confirmed after the minutes you set.', ['minutes' => 15]],
        'booking_failed' => ['Booking failed', 'A booking failed at the supplier or at payment.', []],
        'high_risk' => ['High-risk booking (AI score)', 'The risk score (value vs usual, last-minute travel, new or guest login, throwaway email, repeated failures) is at or above the threshold.', ['threshold' => 50]],
        'travel_soon_unticketed' => ['Travel soon, still not ticketed', 'Travel starts within the hours you set and the booking is not ticketed yet.', ['hours' => 48]],
        'refund_pending' => ['Refund waiting too long', 'A refund has been processing longer than the hours you set.', ['hours' => 48]],
        'group_unanswered' => ['Group request not quoted', 'A new group request has had no quote for the hours you set.', ['hours' => 4]],
        'group_quote_expiring' => ['Group quote about to expire', 'A group quote expires within the days you set and has not been accepted.', ['days' => 2]],
        'supplier_failure_spike' => ['Supplier failing', 'A supplier\'s failed bookings in the last 24 hours reach the percentage you set.', ['threshold' => 20, 'min_bookings' => 5]],
        'sales_anomaly' => ['Unusual sales day (AI)', 'Today\'s bookings are far above or below the normal pattern of the last 4 weeks.', ['z' => 2]],
    ];

    public const ACTIONS = [
        'alert_staff' => 'Alert the team (dashboard + email to the alert list)',
        'notify_customer' => 'Remind the customer (email/SMS/WhatsApp template)',
        'flag_review' => 'Flag for review (fraud & risk queue)',
        'auto_cancel_hold' => 'Cancel the unpaid hold and release seats',
        'log_only' => 'Only record it in the log',
    ];

    /** Ready-made rules the admin can add with one click. */
    public const TEMPLATES = [
        ['name' => 'Remind customers to pay held bookings after 30 minutes', 'trigger' => 'hold_expiring', 'conditions' => ['minutes' => 30], 'action' => 'notify_customer', 'action_params' => ['event' => 'payment_pending']],
        ['name' => 'Alert ops when a paid booking is not ticketed in 15 minutes', 'trigger' => 'booking_stuck', 'conditions' => ['minutes' => 15], 'action' => 'alert_staff'],
        ['name' => 'Flag high-risk bookings (AI score 50+) for review', 'trigger' => 'high_risk', 'conditions' => ['threshold' => 50], 'action' => 'flag_review'],
        ['name' => 'Alert ops when travel is within 48 hours and not ticketed', 'trigger' => 'travel_soon_unticketed', 'conditions' => ['hours' => 48], 'action' => 'alert_staff'],
        ['name' => 'Alert finance when a refund waits 2 days', 'trigger' => 'refund_pending', 'conditions' => ['hours' => 48], 'action' => 'alert_staff'],
        ['name' => 'Chase group requests not quoted in 4 hours', 'trigger' => 'group_unanswered', 'conditions' => ['hours' => 4], 'action' => 'alert_staff'],
        ['name' => 'Follow up group quotes expiring in 2 days', 'trigger' => 'group_quote_expiring', 'conditions' => ['days' => 2], 'action' => 'alert_staff'],
        ['name' => 'Warn when a supplier fails 20% of bookings', 'trigger' => 'supplier_failure_spike', 'conditions' => ['threshold' => 20, 'min_bookings' => 5], 'action' => 'alert_staff'],
        ['name' => 'Spot unusual sales days', 'trigger' => 'sales_anomaly', 'conditions' => ['z' => 2], 'action' => 'alert_staff'],
        ['name' => 'Cancel unpaid holds after 2 hours', 'trigger' => 'hold_expiring', 'conditions' => ['minutes' => 120], 'action' => 'auto_cancel_hold'],
    ];

    public function __construct(
        protected BookingRiskScorer $scorer,
        protected NotificationService $notifications,
        protected BookingStatusService $status,
    ) {}

    /**
     * Runs every active rule (or one rule). With $dryRun nothing is
     * changed or logged; the matches are returned so the admin can preview.
     *
     * @return array<int, array{rule:int, matches:array}>
     */
    public function run(?AutomationRule $only = null, bool $dryRun = false): array
    {
        $rules = $only ? collect([$only]) : AutomationRule::query()->where('is_active', true)->get();
        $out = [];
        foreach ($rules as $rule) {
            try {
                $matches = $this->matches($rule);
            } catch (Throwable $e) {
                report($e);
                $matches = collect();
            }
            $done = [];
            foreach ($matches as $m) {
                if ($dryRun) {
                    $done[] = $m;
                    continue;
                }
                if (AutomationRun::query()->where('automation_rule_id', $rule->id)->where('subject_type', $m['type'])->where('subject_id', $m['id'])->exists()) {
                    continue;
                }
                [$outcome, $msg] = $this->act($rule, $m);
                try {
                    AutomationRun::query()->create([
                        'automation_rule_id' => $rule->id, 'tenant_id' => $m['tenant_id'] ?? $rule->tenant_id,
                        'trigger' => $rule->trigger, 'action' => $rule->action, 'subject_type' => $m['type'], 'subject_id' => $m['id'],
                        'subject_label' => mb_substr($m['label'], 0, 191), 'outcome' => $outcome, 'message' => mb_substr($msg, 0, 500), 'score' => $m['score'] ?? null,
                    ]);
                    $done[] = $m + ['outcome' => $outcome, 'message' => $msg];
                } catch (\Illuminate\Database\QueryException) {
                    // Another run logged it first.
                }
            }
            if (! $dryRun) {
                $rule->forceFill(['last_run_at' => now(), 'actions_count' => $rule->actions_count + count($done)])->save();
            }
            $out[] = ['rule' => $rule->id, 'name' => $rule->name, 'matches' => $done];
        }

        return $out;
    }

    /** @return Collection<int, array{type:string,id:int,label:string,tenant_id:?int,booking?:Booking,score?:int,reason:string}> */
    public function matches(AutomationRule $rule): Collection
    {
        $bookings = function () use ($rule) {
            $q = Booking::withoutTenantScope();
            if ($rule->tenant_id) {
                $q->whereIn('tenant_id', app(TenantService::class)->getDescendantIdsRobust(Tenant::query()->findOrFail($rule->tenant_id)));
            }
            if ($m = $rule->cond('module')) {
                $q->whereIn('module', (array) $m);
            }
            if ($c = $rule->cond('channel')) {
                $q->whereIn('channel', (array) $c);
            }
            if ($min = $rule->cond('min_amount')) {
                $q->where('total_amount', '>=', $min);
            }

            return $q;
        };
        $asRows = fn ($list, string $reason) => collect($list)->map(fn (Booking $b) => [
            'type' => 'booking', 'id' => $b->id, 'tenant_id' => $b->tenant_id, 'booking' => $b,
            'label' => $b->booking_code.' · '.ucfirst($b->module).' · '.$b->currency.' '.number_format((float) $b->total_amount, 2), 'reason' => $reason,
        ]);

        switch ($rule->trigger) {
            case 'hold_expiring':
                $min = (int) $rule->cond('minutes', 30);

                return $asRows($bookings()->where('status', Booking::STATUS_HELD)->where('created_at', '<=', now()->subMinutes($min))
                    ->where('created_at', '>=', now()->subDays(3))->limit(200)->get()
                    ->reject(fn ($b) => BookingLifecycle::wasPaid($b)), "Held more than {$min} minutes without payment");
            case 'booking_stuck':
                $min = (int) $rule->cond('minutes', 15);

                return $asRows($bookings()->where('status', Booking::STATUS_CONFIRMED)->whereNotIn('module', BookingLifecycle::CONFIRM_ONLY_MODULES)
                    ->where('updated_at', '<=', now()->subMinutes($min))->where('created_at', '>=', now()->subDays(7))->limit(200)->get(), "Paid, not ticketed after {$min} minutes");
            case 'booking_failed':
                return $asRows($bookings()->where('status', Booking::STATUS_FAILED)->where('updated_at', '>=', now()->subDay())->limit(200)->get(), 'Booking failed');
            case 'travel_soon_unticketed':
                $h = (int) $rule->cond('hours', 48);

                return $asRows($bookings()->whereIn('status', [Booking::STATUS_CONFIRMED, Booking::STATUS_HELD])
                    ->whereNotIn('module', BookingLifecycle::CONFIRM_ONLY_MODULES)
                    ->whereBetween('travel_date_start', [now()->startOfDay(), now()->addHours($h)])->limit(200)->get(), "Travel within {$h} hours, not ticketed");
            case 'high_risk':
                $t = (int) $rule->cond('threshold', 50);
                $rows = collect();
                $list = $bookings()->whereNotIn('status', [Booking::STATUS_CART, Booking::STATUS_FAILED])->where('created_at', '>=', now()->subDay())->with('createdBy')->limit(300)->get();
                $typical = $this->typicalValues($list->pluck('tenant_id')->unique()->all());
                foreach ($list as $b) {
                    $r = $this->scorer->score($b, $typical[$b->tenant_id] ?? null);
                    if ($r['score'] >= $t) {
                        $rows->push(['type' => 'booking', 'id' => $b->id, 'tenant_id' => $b->tenant_id, 'booking' => $b, 'score' => $r['score'],
                            'label' => $b->booking_code.' · risk '.$r['score'], 'reason' => implode('; ', $r['reasons'])]);
                    }
                }

                return $rows;
            case 'refund_pending':
                $h = (int) $rule->cond('hours', 48);

                return $asRows($bookings()->where('status', Booking::STATUS_REFUND_PROCESSING)->where('updated_at', '<=', now()->subHours($h))->limit(200)->get(), "Refund processing over {$h} hours");
            case 'group_unanswered':
                $h = (int) $rule->cond('hours', 4);

                return GroupEnquiry::query()->where('status', GroupEnquiry::STATUS_NEW)->where('created_at', '<=', now()->subHours($h))
                    ->when($rule->tenant_id, fn ($q) => $q->whereIn('tenant_id', app(TenantService::class)->getDescendantIdsRobust(Tenant::query()->findOrFail($rule->tenant_id))))
                    ->limit(200)->get()->map(fn ($g) => ['type' => 'group_enquiry', 'id' => $g->id, 'tenant_id' => $g->tenant_id,
                        'label' => $g->reference.' · '.$g->title.' · '.$g->paxCount().' pax', 'reason' => "No quote after {$h} hours"]);
            case 'group_quote_expiring':
                $d = (int) $rule->cond('days', 2);

                return GroupEnquiry::query()->where('status', GroupEnquiry::STATUS_QUOTED)->whereBetween('quote_valid_until', [now()->toDateString(), now()->addDays($d)->toDateString()])
                    ->when($rule->tenant_id, fn ($q) => $q->whereIn('tenant_id', app(TenantService::class)->getDescendantIdsRobust(Tenant::query()->findOrFail($rule->tenant_id))))
                    ->limit(200)->get()->map(fn ($g) => ['type' => 'group_enquiry', 'id' => $g->id, 'tenant_id' => $g->tenant_id,
                        'label' => $g->reference.' · '.$g->title, 'reason' => 'Quote expires '.$g->quote_valid_until->toDateString()]);
            case 'supplier_failure_spike':
                $t = (float) $rule->cond('threshold', 20);
                $min = (int) $rule->cond('min_bookings', 5);
                $day = (int) now()->format('Ymd');

                return $bookings()->where('created_at', '>=', now()->subDay())->whereNotNull('supplier_code')
                    ->whereNotIn('status', [Booking::STATUS_CART])
                    ->select('supplier_code', DB::raw('COUNT(*) as n'), DB::raw("SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed"))
                    ->groupBy('supplier_code')->get()
                    ->filter(fn ($r) => $r->n >= $min && $r->failed / $r->n * 100 >= $t)
                    ->map(fn ($r) => ['type' => 'supplier', 'id' => $day * 1000 + (crc32($r->supplier_code) % 1000), 'tenant_id' => $rule->tenant_id,
                        'label' => $r->supplier_code.' · '.$r->failed.'/'.$r->n.' failed', 'reason' => round($r->failed / $r->n * 100).'% of bookings failed in 24 hours'])->values();
            case 'sales_anomaly':
                $z = (float) $rule->cond('z', 2);
                $start = now()->subDays(28)->startOfDay();
                $rows = $bookings()->where('created_at', '>=', $start)->whereNotIn('status', [Booking::STATUS_CART, Booking::STATUS_FAILED])->get(['created_at']);
                $daily = [];
                for ($d = $start->copy(); $d->lte(now()); $d->addDay()) {
                    $daily[$d->toDateString()] = 0;
                }
                foreach ($rows as $r) {
                    $k = $r->created_at->toDateString();
                    if (isset($daily[$k])) {
                        $daily[$k]++;
                    }
                }
                $score = InsightMath::zLast(array_values($daily));
                if ($score === null || abs($score) < $z) {
                    return collect();
                }
                $today = end($daily);

                return collect([['type' => 'day', 'id' => (int) now()->format('Ymd'), 'tenant_id' => $rule->tenant_id,
                    'label' => now()->toDateString().' · '.$today.' bookings', 'score' => (int) min(100, abs($score) * 20),
                    'reason' => ($score > 0 ? 'Unusually high' : 'Unusually low').' bookings today (z = '.$score.') against the last 4 weeks']]);
        }

        return collect();
    }

    /** Average paid booking value per account over 90 days. */
    public function typicalValues(array $tenantIds): array
    {
        if (! $tenantIds) {
            return [];
        }

        return Booking::withoutTenantScope()->whereIn('tenant_id', $tenantIds)->where('created_at', '>=', now()->subDays(90))
            ->whereNotIn('status', [Booking::STATUS_CART, Booking::STATUS_HELD, Booking::STATUS_FAILED])
            ->groupBy('tenant_id')->select('tenant_id', DB::raw('AVG(total_amount) as avg_value'), DB::raw('COUNT(*) as n'))
            ->get()->filter(fn ($r) => $r->n >= 5)->mapWithKeys(fn ($r) => [$r->tenant_id => (float) $r->avg_value])->all();
    }

    /** @return array{0:string,1:string} [outcome, message] */
    protected function act(AutomationRule $rule, array $m): array
    {
        $b = $m['booking'] ?? null;
        try {
            switch ($rule->action) {
                case 'notify_customer':
                    if (! $b) {
                        return ['skipped', 'Only bookings have a customer to remind.'];
                    }
                    $event = ($rule->action_params ?? [])['event'] ?? 'payment_pending';
                    $this->notifications->sendForBooking($event, $b);

                    return ['done', "Sent \"{$event}\" to the customer. ".$m['reason']];
                case 'flag_review':
                    if ($b) {
                        FraudFlag::query()->firstOrCreate(
                            ['subject_type' => FraudFlag::SUBJECT_BOOKING, 'subject_id' => $b->id, 'status' => FraudFlag::STATUS_OPEN],
                            ['risk_score' => $m['score'] ?? 50, 'reason' => mb_substr('Automation: '.$m['reason'], 0, 250)]
                        );
                    }

                    return ['done', 'Flagged for review. '.$m['reason']];
                case 'auto_cancel_hold':
                    if (! $b || $b->status !== Booking::STATUS_HELD || BookingLifecycle::wasPaid($b)) {
                        return ['skipped', 'Not an unpaid hold any more.'];
                    }
                    $this->status->transition($b, Booking::STATUS_CANCELLED, null, 'Automation "'.$rule->name.'": not paid in time.');
                    app(\App\Domains\Suppliers\Services\FlightSeatMapService::class)->releaseForBooking($b->id);
                    app(\App\Domains\Suppliers\Services\BusSeatMapService::class)->releaseForBooking($b->id);

                    return ['done', 'Hold cancelled and seats released. '.$m['reason']];
                case 'alert_staff':
                    $this->notifications->alertStaff('automation_alert', ['title' => $rule->name, 'subject' => $m['label'], 'message' => $m['reason']], $b?->id);

                    return ['alert', $m['reason']];
                default:
                    return ['alert', $m['reason']];
            }
        } catch (Throwable $e) {
            report($e);

            return ['failed', mb_substr($e->getMessage(), 0, 300)];
        }
    }
}
