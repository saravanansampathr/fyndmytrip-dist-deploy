<?php

namespace App\Domains\Automation\Services;

use App\Domains\Automation\Models\WorkflowRule;
use App\Domains\Automation\Models\WorkflowRun;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingEvent;
use App\Domains\Booking\Services\BookingStatusService;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Support\Models\SupportTicket;
use App\Domains\Tenancy\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Workflow automations: "when this happens to a booking, and these
 * conditions hold, do that". Booking events (paid, ticketed, failed,
 * cancelled, refunded, flagged as risky) fire straight from the booking
 * lifecycle; time-based triggers (unpaid hold, trip coming up, trip over)
 * are checked by the scheduler every few minutes. Each rule acts at most
 * once per booking and trigger. Everything runs on this server.
 */
class WorkflowEngine
{
    public const TRIGGERS = [
        'booking_paid' => ['label' => 'Booking paid', 'help' => 'Payment received (confirmed or ticketed).', 'timed' => false],
        'booking_ticketed' => ['label' => 'Booking ticketed', 'help' => 'Supplier issued the ticket / voucher.', 'timed' => false],
        'booking_failed' => ['label' => 'Booking failed', 'help' => 'The supplier refused the booking.', 'timed' => false],
        'booking_cancelled' => ['label' => 'Booking cancelled', 'help' => 'Cancelled by the customer, staff or the system.', 'timed' => false],
        'booking_refunded' => ['label' => 'Booking refunded', 'help' => 'The refund has been paid.', 'timed' => false],
        'risk_flagged' => ['label' => 'Fraud check flagged it', 'help' => 'Risk score at or above the review level.', 'timed' => false],
        'hold_unpaid' => ['label' => 'Held but not paid', 'help' => 'Still unpaid this many minutes after the hold.', 'timed' => true, 'unit' => 'minutes'],
        'travel_soon' => ['label' => 'Trip coming up', 'help' => 'This many hours before the travel date.', 'timed' => true, 'unit' => 'hours'],
        'trip_completed' => ['label' => 'Trip finished', 'help' => 'This many days after the trip ended.', 'timed' => true, 'unit' => 'days'],
    ];

    public const ACTIONS = [
        'message_customer' => 'Send the customer a message (email / SMS / WhatsApp)',
        'alert_staff' => 'Email the staff alert list',
        'tag' => 'Tag the booking',
        'create_ticket' => 'Open a support ticket for the ops team',
        'cancel_hold' => 'Cancel the unpaid hold (releases seats)',
    ];

    public const STATUS_TRIGGERS = [
        Booking::STATUS_CONFIRMED => 'booking_paid',
        Booking::STATUS_TICKETED => 'booking_ticketed',
        Booking::STATUS_FAILED => 'booking_failed',
        Booking::STATUS_CANCELLED => 'booking_cancelled',
        Booking::STATUS_REFUNDED => 'booking_refunded',
    ];

    /** Ready-made rules, added switched off so the owner turns on what fits. */
    public static function recipes(): array
    {
        return [
            ['recipe' => 'pay_nudge', 'name' => 'Remind customers to pay for a held booking', 'trigger' => 'hold_unpaid',
                'conditions' => ['wait' => 20],
                'actions' => [['type' => 'message_customer', 'channels' => ['email', 'whatsapp'], 'subject' => 'Your {{service}} booking {{booking_code}} is waiting',
                    'body' => "Hi {{customer_name}}, your {{service}} booking {{booking_code}} is on hold but not paid yet. Prices can change, so pay now to keep it: {{manage_url}}"]]],
            ['recipe' => 'failed_sorry', 'name' => 'Tell the customer when a booking fails, and open a ticket', 'trigger' => 'booking_failed',
                'conditions' => [],
                'actions' => [
                    ['type' => 'message_customer', 'channels' => ['email', 'sms'], 'subject' => 'We are working on your booking {{booking_code}}',
                        'body' => 'Hi {{customer_name}}, the airline/hotel did not confirm booking {{booking_code}} straight away. We are retrying automatically and will confirm or refund you in full shortly. No action needed.'],
                    ['type' => 'create_ticket', 'subject' => 'Booking failed after payment', 'priority' => 'high'],
                ]],
            ['recipe' => 'vip_alert', 'name' => 'Alert staff about high-value bookings', 'trigger' => 'booking_paid',
                'conditions' => ['min_amount' => 200000],
                'actions' => [['type' => 'alert_staff', 'text' => 'High-value booking {{booking_code}} ({{currency}} {{amount}}) just paid. Give it white-glove care.'], ['type' => 'tag', 'tag' => 'VIP']]],
            ['recipe' => 'risky_hold', 'name' => 'Open a review ticket for risky bookings', 'trigger' => 'risk_flagged',
                'conditions' => ['min_risk_score' => 70],
                'actions' => [['type' => 'create_ticket', 'subject' => 'Check this booking before issuing / travel (fraud score)', 'priority' => 'high'], ['type' => 'tag', 'tag' => 'Fraud review']]],
            ['recipe' => 'intl_docs', 'name' => 'Passport & visa reminder 3 days before an international trip', 'trigger' => 'travel_soon',
                'conditions' => ['wait' => 72, 'international' => 'yes'],
                'actions' => [['type' => 'message_customer', 'channels' => ['email', 'whatsapp'], 'subject' => 'Your trip {{booking_code}} is in 3 days: documents check',
                    'body' => 'Hi {{customer_name}}, your trip is on {{travel_date}}. Please carry your passport (valid 6+ months), visa and the e-ticket. Arrive 3 hours early for international flights.']]],
            ['recipe' => 'review_ask', 'name' => 'Ask for a review the day after the trip', 'trigger' => 'trip_completed',
                'conditions' => ['wait' => 1],
                'actions' => [['type' => 'message_customer', 'channels' => ['email'], 'subject' => 'How was your trip?',
                    'body' => 'Hi {{customer_name}}, welcome back! How was your {{service}} booking {{booking_code}}? Reply to this email and tell us; it helps other travellers.']]],
            ['recipe' => 'hotel_cross_sell', 'name' => 'Suggest a hotel after a flight is ticketed', 'trigger' => 'booking_ticketed',
                'conditions' => ['modules' => ['flight']],
                'actions' => [['type' => 'message_customer', 'channels' => ['email'], 'subject' => 'Need a stay at your destination?',
                    'body' => 'Hi {{customer_name}}, your flight {{booking_code}} is confirmed. Book your hotel now and save: {{manage_url}}']]],
            ['recipe' => 'release_holds', 'name' => 'Cancel holds still unpaid after 2 hours', 'trigger' => 'hold_unpaid',
                'conditions' => ['wait' => 120],
                'actions' => [['type' => 'cancel_hold']]],
        ];
    }

    /** @var array<int, array<int,int>> */
    protected array $subtrees = [];

    public function __construct(protected SettingsService $settings) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->value('automation', 'workflows_enabled', true);
    }

    /** Called by the booking lifecycle after a status change. */
    public function onStatusChange(Booking $booking, string $to): void
    {
        if (isset(self::STATUS_TRIGGERS[$to])) {
            $this->fire(self::STATUS_TRIGGERS[$to], $booking);
        }
    }

    public function fire(string $trigger, Booking $booking): int
    {
        if (! $this->enabled()) {
            return 0;
        }
        $n = 0;
        foreach ($this->rulesFor($trigger, $booking) as $rule) {
            if ($this->matches($rule, $booking)) {
                $n += $this->execute($rule, $booking, $trigger) ? 1 : 0;
            }
        }

        return $n;
    }

    /** Time-based triggers. Run by workflows:run. */
    public function runTimed(?Carbon $now = null): int
    {
        if (! $this->enabled()) {
            return 0;
        }
        $now ??= now();
        $done = 0;
        $rules = WorkflowRule::query()->where('is_enabled', true)->whereIn('trigger', ['hold_unpaid', 'travel_soon', 'trip_completed'])->get();
        foreach ($rules as $rule) {
            foreach ($this->dueBookings($rule, $now) as $booking) {
                if ($this->matches($rule, $booking)) {
                    $done += $this->execute($rule, $booking, $rule->trigger) ? 1 : 0;
                }
            }
        }

        return $done;
    }

    /** Bookings a timed rule is due for (window: the last day, so a missed cron run catches up). */
    public function dueBookings(WorkflowRule $rule, Carbon $now): \Illuminate\Support\Collection
    {
        $n = max(0, (int) (($rule->conditions ?? [])['wait'] ?? 0));
        $q = Booking::withoutTenantScope()->notImported()->with(['tenant', 'createdBy']);
        $q = match ($rule->trigger) {
            'hold_unpaid' => $q->where('status', Booking::STATUS_HELD)
                ->where('created_at', '<=', $now->copy()->subMinutes($n))->where('created_at', '>=', $now->copy()->subMinutes($n)->subDay()),
            'travel_soon' => $q->whereIn('status', [Booking::STATUS_TICKETED, Booking::STATUS_CONFIRMED])
                ->whereNotNull('travel_date_start')
                ->where('travel_date_start', '<=', $now->copy()->addHours($n)->toDateString())->where('travel_date_start', '>=', $now->toDateString()),
            'trip_completed' => $q->whereIn('status', [Booking::STATUS_TICKETED, Booking::STATUS_CONFIRMED])
                ->whereRaw('COALESCE(travel_date_end, travel_date_start) <= ?', [$now->copy()->subDays($n)->toDateString()])
                ->whereRaw('COALESCE(travel_date_end, travel_date_start) >= ?', [$now->copy()->subDays($n + 3)->toDateString()]),
            default => $q->whereRaw('1 = 0'),
        };
        if ($rule->tenant_id) {
            $q->whereIn('tenant_id', $this->subtreeIds($rule->tenant_id));
        }

        return $q->limit(500)->get();
    }

    protected function rulesFor(string $trigger, Booking $booking): \Illuminate\Support\Collection
    {
        return WorkflowRule::query()->where('is_enabled', true)->where('trigger', $trigger)->get()
            ->filter(fn (WorkflowRule $r) => ! $r->tenant_id || in_array($booking->tenant_id, $this->subtreeIds($r->tenant_id), true));
    }

    /** Do the rule's conditions hold for this booking? */
    public function matches(WorkflowRule $rule, Booking $booking): bool
    {
        $c = $rule->conditions ?? [];
        $amount = (float) ($booking->total_amount > 0 ? $booking->total_amount : $booking->gross_amount);
        if (! empty($c['modules']) && ! in_array($booking->module, (array) $c['modules'], true)) {
            return false;
        }
        if (! empty($c['channels']) && ! in_array($booking->channel, (array) $c['channels'], true)) {
            return false;
        }
        if (isset($c['min_amount']) && $c['min_amount'] !== '' && $amount < (float) $c['min_amount']) {
            return false;
        }
        if (isset($c['max_amount']) && $c['max_amount'] !== '' && $c['max_amount'] !== null && $amount > (float) $c['max_amount']) {
            return false;
        }
        $intl = $c['international'] ?? 'any';
        if ($intl === 'yes' && ! $booking->is_international || $intl === 'no' && $booking->is_international) {
            return false;
        }
        if (! empty($c['min_risk_score']) && (int) (($booking->metadata ?? [])['fraud_score'] ?? 0) < (int) $c['min_risk_score']) {
            return false;
        }

        return true;
    }

    /** Runs a rule's actions once for this booking. */
    public function execute(WorkflowRule $rule, Booking $booking, string $trigger): bool
    {
        $key = "rule:{$rule->id}:{$trigger}:{$booking->id}";
        if (WorkflowRun::already($key)) {
            return false;
        }
        $done = [];
        $failed = [];
        foreach ((array) $rule->actions as $action) {
            try {
                $r = $this->act($action, $booking);
                if ($r) {
                    $done[] = $r;
                }
            } catch (Throwable $e) {
                $failed[] = ($action['type'] ?? '?').': '.$e->getMessage();
                Log::warning("Automation rule {$rule->id} on booking {$booking->id}: ".$e->getMessage());
            }
        }
        $summary = trim(implode('; ', $done).($failed ? ' | failed: '.implode('; ', $failed) : '')) ?: 'Nothing to do';
        WorkflowRun::record('rule', $failed && ! $done ? 'failed' : 'done', $rule->name.': '.$summary, $booking->id, $rule->id, $trigger, $key);
        $rule->forceFill(['run_count' => $rule->run_count + 1, 'last_run_at' => now()])->saveQuietly();

        return true;
    }

    protected function act(array $a, Booking $booking): ?string
    {
        $notify = app(NotificationService::class);
        $vars = $notify->bookingVars($booking->loadMissing(['tenant', 'createdBy']));

        switch ($a['type'] ?? '') {
            case 'message_customer':
                $email = $booking->contact_email ?: $booking->createdBy?->email;
                $phone = $booking->contact_phone ?: $booking->createdBy?->phone;
                $sent = [];
                foreach ((array) ($a['channels'] ?? ['email']) as $ch) {
                    $to = $ch === 'email' ? $email : $phone;
                    if ($to && in_array($ch, ['email', 'sms', 'whatsapp'], true)) {
                        $log = $notify->deliver('automation', ['subject' => $a['subject'] ?? 'About your booking {{booking_code}}', 'body' => (string) ($a['body'] ?? '')], $ch, $to, $vars, $booking->tenant, $booking->id);
                        if ($log && $log->status === 'sent') {
                            $sent[] = $ch;
                        }
                    }
                }

                return $sent ? 'messaged customer ('.implode(', ', $sent).')' : 'no message sent (no contact or provider)';
            case 'alert_staff':
                $text = NotificationService::render((string) ($a['text'] ?? 'Booking {{booking_code}} needs attention.'), $vars);
                $notify->alertStaff('staff_alert', $notify->bookingVars($booking, ['reason' => $text]), $booking->id);

                return 'alerted staff';
            case 'tag':
                $tag = mb_substr(trim((string) ($a['tag'] ?? '')), 0, 40);
                if ($tag === '') {
                    return null;
                }
                $meta = $booking->fresh()->metadata ?? [];
                $meta['tags'] = array_values(array_unique([...((array) ($meta['tags'] ?? [])), $tag]));
                $booking->forceFill(['metadata' => $meta])->saveQuietly();

                return "tagged \"{$tag}\"";
            case 'create_ticket':
                $t = SupportTicket::withoutGlobalScopes()->create([
                    'tenant_id' => $booking->tenant_id, 'booking_id' => $booking->id, 'category' => SupportTicket::CATEGORY_OTHER,
                    'subject' => mb_substr(NotificationService::render((string) ($a['subject'] ?? 'Automation: check booking {{booking_code}}'), $vars).' ('.($booking->booking_code ?? $booking->id).')', 0, 191),
                    'description' => 'Opened automatically by an AI & automation rule.',
                    'status' => 'open', 'priority' => in_array($a['priority'] ?? '', SupportTicket::PRIORITIES, true) ? $a['priority'] : 'normal',
                    'raised_by_user_id' => $booking->created_by_user_id,
                ]);

                return "opened ticket #{$t->id}";
            case 'cancel_hold':
                $fresh = $booking->fresh();
                if ($fresh->status !== Booking::STATUS_HELD) {
                    return null;
                }
                app(BookingStatusService::class)->transition($fresh, Booking::STATUS_CANCELLED, null, 'Unpaid hold released by an automation rule.');
                BookingEvent::log($booking->id, BookingEvent::TYPE_MANUAL_NOTE, 'Unpaid hold cancelled automatically.');

                return 'cancelled unpaid hold';
        }

        return null;
    }

    /** How many bookings in the last N days this rule would have acted on (dry run). */
    public function preview(WorkflowRule $rule, int $days = 30): array
    {
        $trigger = $rule->trigger;
        $q = Booking::withoutTenantScope()->notImported()->where('created_at', '>=', now()->subDays($days));
        $statusFor = array_flip(self::STATUS_TRIGGERS);
        if (isset($statusFor[$trigger])) {
            $q->whereHas('statusHistory', fn ($h) => $h->where('to_status', $statusFor[$trigger]));
        } elseif ($trigger === 'risk_flagged') {
            $q->where('metadata', 'like', '%fraud_score%');
        } elseif ($trigger === 'hold_unpaid') {
            $q->whereIn('status', [Booking::STATUS_HELD, Booking::STATUS_CANCELLED]);
        } else {
            $q->whereIn('status', [Booking::STATUS_TICKETED, Booking::STATUS_CONFIRMED]);
        }
        if ($rule->tenant_id) {
            $q->whereIn('tenant_id', $this->subtreeIds($rule->tenant_id));
        }
        $rows = $q->latest('id')->limit(1000)->get()->filter(fn ($b) => $this->matches($rule, $b));
        if ($trigger === 'risk_flagged') {
            $min = (int) $this->settings->value('fraud', 'review_score', 50);
            $rows = $rows->filter(fn ($b) => (int) (($b->metadata ?? [])['fraud_score'] ?? 0) >= $min);
        }

        return [
            'days' => $days,
            'matches' => $rows->count(),
            'examples' => $rows->take(5)->map(fn ($b) => ['id' => $b->id, 'booking_code' => $b->booking_code, 'module' => $b->module, 'status' => $b->status, 'amount' => (float) $b->total_amount])->values(),
        ];
    }

    /** @return array<int,int> the account and every account under it */
    public function subtreeIds(int $tenantId): array
    {
        if (isset($this->subtrees[$tenantId])) {
            return $this->subtrees[$tenantId];
        }
        $ids = [$tenantId];
        $frontier = [$tenantId];
        for ($i = 0; $i < 8 && $frontier; $i++) {
            $frontier = Tenant::query()->whereIn('parent_tenant_id', $frontier)->pluck('id')->all();
            $ids = [...$ids, ...$frontier];
        }

        return $this->subtrees[$tenantId] = array_values(array_unique(array_map('intval', $ids)));
    }
}
