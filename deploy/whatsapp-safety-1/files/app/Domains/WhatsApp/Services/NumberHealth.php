<?php

namespace App\Domains\WhatsApp\Services;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Keeps the number safe from being limited or blocked by Meta.
 *
 * Meta never says who blocked the number or reported it as spam. What it
 * does say is the number's quality rating (green, yellow, red), which falls
 * when people block or report it, and the daily limit of new people it may
 * message. This reads both every few minutes, pauses offers when quality is
 * not green, and emails managers when either changes.
 */
class NumberHealth
{
    /** Quality values Meta uses (old and new names). */
    public const GOOD = ['GREEN', 'HIGH'];

    public const PLAIN = [
        'GREEN' => 'High', 'HIGH' => 'High', 'YELLOW' => 'Medium', 'MEDIUM' => 'Medium',
        'RED' => 'Low', 'LOW' => 'Low', 'UNKNOWN' => 'Not rated yet', 'NA' => 'Not rated yet',
    ];

    public function __construct(protected MetaCloudClient $meta, protected WhatsAppSpend $spend)
    {
    }

    /** @return array{quality: string, quality_label: string, limit: string, checked_at: string}|null */
    public function status(NotificationGatewayConfig $gateway, bool $fresh = false): ?array
    {
        $key = 'wa-health-'.$gateway->id;
        if (! $fresh && ($c = Cache::get($key))) {
            return $c;
        }
        try {
            $n = $this->meta->numberStatus($gateway);
        } catch (Throwable $e) {
            Log::info('WhatsApp number health not read: '.$e->getMessage());

            return Cache::get($key.'-last');
        }
        $quality = strtoupper((string) ($n['quality_rating'] ?? 'UNKNOWN'));
        $s = [
            'quality' => $quality,
            'quality_label' => self::PLAIN[$quality] ?? ucfirst(strtolower($quality)),
            'limit' => $this->limitText((string) ($n['messaging_limit_tier'] ?? '')),
            'checked_at' => now()->toIso8601String(),
        ];
        Cache::put($key, $s, now()->addMinutes(10));
        Cache::forever($key.'-last', $s);

        return $s;
    }

    /** True while offers may go out from this number (quality unknown counts as fine). */
    public function allowsOffers(NotificationGatewayConfig $gateway): bool
    {
        $s = $this->status($gateway);

        return ! $s || ! in_array($s['quality'], ['YELLOW', 'MEDIUM', 'RED', 'LOW'], true);
    }

    /** Emails managers once when quality or the daily limit changes. Runs every minute with broadcasts. */
    public function alertOnChange(NotificationGatewayConfig $gateway): bool
    {
        $s = $this->status($gateway);
        if (! $s) {
            return false;
        }
        $key = 'wa-health-seen-'.$gateway->id;
        $seen = Cache::get($key);
        Cache::forever($key, ['quality' => $s['quality'], 'limit' => $s['limit']]);
        if (! $seen || ($seen['quality'] === $s['quality'] && $seen['limit'] === $s['limit'])) {
            return false;
        }
        $was = self::PLAIN[$seen['quality']] ?? $seen['quality'];
        $bad = ! in_array($s['quality'], array_merge(self::GOOD, ['UNKNOWN', 'NA']), true);
        $subject = $bad ? "WhatsApp number quality is now {$s['quality_label']}: offers are paused" : "WhatsApp number quality: {$s['quality_label']}, limit {$s['limit']}";
        $body = implode("\n", [
            'Hello,',
            '',
            "Meta's quality rating for WhatsApp number #{$gateway->id} changed from {$was} to {$s['quality_label']}. Its limit is now {$s['limit']}.",
            $bad
                ? 'Quality falls when people block the number or report messages as spam. The CRM has paused offers and broadcasts from this number; booking updates and replies keep going. Send fewer offers, only to people who asked for them, and check that they are useful. When Meta shows High again you can continue paused broadcasts from the Broadcasts tab.'
                : 'Nothing needs doing.',
        ]);
        foreach ($this->spend->managerEmails($gateway) as $email) {
            try {
                Mail::raw($body, fn ($m) => $m->to($email)->subject($subject));
            } catch (Throwable $e) {
                Log::warning('WhatsApp quality alert not sent: '.$e->getMessage());
            }
        }

        return true;
    }

    protected function limitText(string $tier): string
    {
        return match (strtoupper($tier)) {
            'TIER_50' => '50 new people a day',
            'TIER_250' => '250 new people a day',
            'TIER_1K' => '1,000 new people a day',
            'TIER_10K' => '10,000 new people a day',
            'TIER_100K' => '100,000 new people a day',
            'TIER_UNLIMITED' => 'no daily limit',
            '' => 'not shown yet',
            default => $tier,
        };
    }
}
