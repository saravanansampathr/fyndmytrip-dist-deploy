<?php

namespace App\Domains\WhatsApp\Services;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\WhatsApp\Models\WhatsAppMessage;
use App\Domains\WhatsApp\Models\WhatsAppTemplateApproval;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * What a WhatsApp number has cost with Meta this month, and the monthly
 * spend limit each business can set on it (Inbox → Settings).
 *
 * Meta charges per delivered message by category: marketing (offers),
 * utility (booking updates), authentication (codes) and service (free
 * replies beyond the first 1,000 a month). Meta's own invoice is the real
 * figure; this is an estimate from the messages the CRM sent, counted when
 * they leave (so a broadcast in progress is counted at once), at the rates
 * saved in whatsapp_settings.rates, plus GST.
 *
 * When the limit is reached, offers stop: broadcasts are refused or stop part
 * way, and automatic offer messages (fare drop, unfinished search) are held.
 * Booking updates, codes and replies keep going, because travellers need them.
 *
 * The managers of the number are emailed once a month when spend passes the
 * alert level (80% unless changed) and once when it reaches the limit.
 */
class WhatsAppSpend
{
    public const GROUP = 'whatsapp_spend_caps';

    public const CATEGORIES = ['marketing', 'utility', 'authentication', 'service'];

    /** Meta's India list rates in rupees per delivered message (rate card from 1 Oct 2026). */
    public const DEFAULT_RATES = [
        'marketing' => 0.8631,
        'utility' => 0.1150,
        'authentication' => 0.1150,
        'service' => 0.1150,
        'service_free' => 1000,
        'gst_percent' => 18,
    ];

    /** Messages that Meta has taken (a "failed" one is not charged; "queued" has not left yet). */
    protected const COUNTED = ['sent', 'delivered', 'read'];

    public function __construct(protected SettingsService $settings, protected TemplateCatalogue $catalogue)
    {
    }

    public function rates(): array
    {
        $saved = (array) $this->settings->value('whatsapp_settings', 'rates', []);
        $out = [];
        foreach (self::DEFAULT_RATES as $k => $v) {
            $out[$k] = is_numeric($saved[$k] ?? null) ? (float) $saved[$k] : (float) $v;
        }
        $out['service_free'] = (int) $out['service_free'];

        return $out;
    }

    /** @return array{monthly_limit: float, alert_percent: int} 0 means no limit */
    public function cap(int $gatewayId): array
    {
        $c = (array) $this->settings->value(self::GROUP, 'gw_'.$gatewayId, []);

        return [
            'monthly_limit' => max(0.0, (float) ($c['monthly_limit'] ?? 0)),
            'alert_percent' => min(99, max(10, (int) ($c['alert_percent'] ?? 80))),
        ];
    }

    public function setCap(int $gatewayId, float $limit, int $alertPercent, ?int $userId): array
    {
        $this->settings->put(self::GROUP, ['gw_'.$gatewayId => [
            'monthly_limit' => round(max(0.0, $limit), 2),
            'alert_percent' => min(99, max(10, $alertPercent)),
        ]], $userId);

        return $this->cap($gatewayId);
    }

    /**
     * This month's estimate for one number.
     *
     * @return array{period: string, counts: array<string,int>, costs: array<string,float>, service_free_left: int, cost: float, gst: float, total: float, monthly_limit: float, alert_percent: int, percent: ?int, reached: bool}
     */
    public function month(int $gatewayId, ?CarbonInterface $at = null): array
    {
        $at ??= now();
        $rates = $this->rates();
        $counts = array_fill_keys(self::CATEGORIES, 0);

        $rows = WhatsAppMessage::query()
            ->join('whatsapp_conversations as c', 'c.id', '=', 'whatsapp_messages.conversation_id')
            ->where('c.gateway_config_id', $gatewayId)
            ->where('whatsapp_messages.direction', WhatsAppMessage::OUT)
            ->where('whatsapp_messages.origin', WhatsAppMessage::ORIGIN_CLOUD) // typed on the phone app is free
            ->whereIn('whatsapp_messages.status', self::COUNTED)
            ->whereBetween('whatsapp_messages.created_at', [$at->copy()->startOfMonth(), $at->copy()->endOfMonth()])
            ->groupBy('whatsapp_messages.type', 'whatsapp_messages.template_name')
            ->get([DB::raw("whatsapp_messages.type as type"), 'whatsapp_messages.template_name as template_name', DB::raw('count(*) as n')]);

        $categories = $this->templateCategories($gatewayId);
        foreach ($rows as $r) {
            $cat = $r->type === 'template' ? ($categories[(string) $r->template_name] ?? 'marketing') : 'service';
            $counts[$cat] += (int) $r->n;
        }

        $charged = $counts;
        $charged['service'] = max(0, $counts['service'] - $rates['service_free']);
        $costs = [];
        foreach (self::CATEGORIES as $cat) {
            $costs[$cat] = round($charged[$cat] * $rates[$cat], 2);
        }
        $cost = round(array_sum($costs), 2);
        $gst = round($cost * $rates['gst_percent'] / 100, 2);
        $total = round($cost + $gst, 2);
        $cap = $this->cap($gatewayId);

        return [
            'period' => $at->format('Y-m'),
            'counts' => $counts,
            'costs' => $costs,
            'service_free_left' => max(0, $rates['service_free'] - $counts['service']),
            'cost' => $cost,
            'gst' => $gst,
            'total' => $total,
            'monthly_limit' => $cap['monthly_limit'],
            'alert_percent' => $cap['alert_percent'],
            'percent' => $cap['monthly_limit'] > 0 ? (int) floor($total * 100 / $cap['monthly_limit']) : null,
            'reached' => $cap['monthly_limit'] > 0 && $total >= $cap['monthly_limit'],
        ];
    }

    /** What sending $messages more offers would cost, GST included. */
    public function marketingCost(int $messages): float
    {
        $r = $this->rates();

        return round($messages * $r['marketing'] * (1 + $r['gst_percent'] / 100), 2);
    }

    /** True while offers may still go out on this number this month. */
    public function allowsMarketing(int $gatewayId): bool
    {
        return ! $this->month($gatewayId)['reached'];
    }

    /**
     * Refuses a broadcast that the limit has no room for. Returns null when it
     * may start, or the reason to show the manager.
     */
    public function refuseBroadcast(int $gatewayId, int $people): ?string
    {
        $m = $this->month($gatewayId);
        if ($m['monthly_limit'] <= 0) {
            return null;
        }
        $rupees = fn (float $v) => '₹'.number_format($v, 0, '.', ',');
        if ($m['reached']) {
            return 'This number has reached its monthly WhatsApp spend limit of '.$rupees($m['monthly_limit']).' (about '.$rupees($m['total']).' used). Offers start again next month, or raise the limit in Settings.';
        }
        $cost = $this->marketingCost($people);
        if ($m['total'] + $cost > $m['monthly_limit']) {
            return 'This broadcast to '.number_format($people).' people costs about '.$rupees($cost).' with GST, and only '.$rupees(max(0, $m['monthly_limit'] - $m['total'])).' is left of this month\'s '.$rupees($m['monthly_limit']).' limit. Narrow the audience or raise the limit in Settings.';
        }

        return null;
    }

    /**
     * Emails the managers once a month when spend passes the alert level and
     * once when it reaches the limit. Called by the every-minute broadcast run.
     * Returns how many emails went out.
     */
    public function sendAlerts(): int
    {
        $sent = 0;
        $caps = (array) $this->settings->get(self::GROUP);
        foreach ($caps as $key => $cap) {
            if (! is_string($key) || ! str_starts_with($key, 'gw_') || (float) ($cap['monthly_limit'] ?? 0) <= 0) {
                continue;
            }
            $gatewayId = (int) substr($key, 3);
            $gateway = NotificationGatewayConfig::query()->find($gatewayId);
            if (! $gateway) {
                continue;
            }
            $m = $this->month($gatewayId);
            $level = $m['reached'] ? 100 : ($m['percent'] !== null && $m['percent'] >= $m['alert_percent'] ? $m['alert_percent'] : 0);
            $marker = $m['period'].':'.$level;
            if ($level === 0 || in_array($marker, (array) ($cap['alerted'] ?? []), true)) {
                continue;
            }
            // Remember first, so a mail error never repeats the alert every minute.
            $this->settings->put(self::GROUP, [$key => ['alerted' => array_values(array_slice(array_merge((array) ($cap['alerted'] ?? []), [$marker]), -6))]]);
            $sent += $this->mailManagers($gateway, $m);
        }

        return $sent;
    }

    protected function mailManagers(NotificationGatewayConfig $gateway, array $m): int
    {
        $to = $this->managerEmails($gateway);
        if (! $to) {
            return 0;
        }
        $rupees = fn (float $v) => 'Rs '.number_format($v, 0, '.', ',');
        $month = \Illuminate\Support\Carbon::parse($m['period'].'-01')->format('F Y');
        $subject = $m['reached']
            ? "WhatsApp spend limit reached for {$month}: offers are paused"
            : "WhatsApp spend has passed {$m['alert_percent']}% of the {$month} limit";
        $body = implode("\n", [
            'Hello,',
            '',
            $m['reached']
                ? "WhatsApp number #{$gateway->id} has used about {$rupees($m['total'])} of its {$rupees($m['monthly_limit'])} limit for {$month}, so broadcasts and automatic offers are paused until next month. Booking updates, codes and replies keep going."
                : "WhatsApp number #{$gateway->id} has used about {$rupees($m['total'])} ({$m['percent']}%) of its {$rupees($m['monthly_limit'])} limit for {$month}. Offers stop when the limit is reached.",
            '',
            "Offers: {$m['counts']['marketing']}, booking updates: {$m['counts']['utility']}, codes: {$m['counts']['authentication']}, replies: {$m['counts']['service']}.",
            'This is an estimate from the messages the CRM sent, with GST. Meta\'s invoice is the final figure.',
            '',
            'You can change the limit in the WhatsApp inbox under Settings.',
        ]);
        $n = 0;
        foreach ($to as $email) {
            try {
                Mail::raw($body, fn ($msg) => $msg->to($email)->subject($subject));
                $n++;
            } catch (Throwable $e) {
                Log::warning('WhatsApp spend alert not sent: '.$e->getMessage());
            }
        }

        return $n;
    }

    /** The platform's alert list and super admins, or a partner's admins for the partner's own number. */
    protected function managerEmails(NotificationGatewayConfig $gateway): array
    {
        $q = User::query()->where('status', User::STATUS_ACTIVE)->whereNotNull('email');
        if ($gateway->tenant_id) {
            $emails = $q->where('tenant_id', $gateway->tenant_id)
                ->whereIn('role', [User::ROLE_PARTNER_ADMIN, User::ROLE_AGENT, User::ROLE_SUB_AGENT])->limit(10)->pluck('email')->all();
        } else {
            $emails = array_merge(
                (array) $this->settings->value('monitoring', 'alert_emails', []),
                $q->where('role', User::ROLE_SUPER_ADMIN)->limit(10)->pluck('email')->all(),
            );
        }

        return array_values(array_unique(array_filter($emails, fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))));
    }

    /** Template name → category, from Meta's answers for this number, then the catalogue. */
    protected function templateCategories(int $gatewayId): array
    {
        $map = ['hello_world' => 'utility'];
        foreach ($this->catalogue->all() as $key => $def) {
            $map[$this->catalogue->name($key)] = strtolower((string) ($def['category'] ?? 'MARKETING'));
        }
        WhatsAppTemplateApproval::query()->where('gateway_config_id', $gatewayId)->whereNotNull('category')->get(['name', 'category'])
            ->each(function ($t) use (&$map) {
                $map[$t->name] = strtolower((string) $t->category);
            });

        return array_map(fn ($c) => in_array($c, self::CATEGORIES, true) ? $c : 'marketing', $map);
    }
}
