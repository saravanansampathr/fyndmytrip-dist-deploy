<?php

namespace App\Domains\Notifications\Services;

use App\Domains\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * WhatsApp automations for things that are not a booking status change:
 * sign-ups, partner applications, wallet entries, support requests.
 * Never throws: a messaging problem must not break what it reports on.
 * Nothing is sent until a WhatsApp provider is connected.
 */
class WhatsAppEvents
{
    public static function send(string $event, ?string $phone, ?Tenant $tenant, array $vars = []): void
    {
        $phone = trim((string) $phone);
        if (strlen(preg_replace('/\D/', '', $phone)) < 10) {
            return;
        }
        $run = function () use ($event, $phone, $tenant, $vars) {
            try {
                app(NotificationService::class)->send($event, 'whatsapp', $phone, self::common($tenant) + $vars, $tenant);
            } catch (Throwable $e) {
                Log::warning("WhatsApp {$event} failed: ".$e->getMessage());
            }
        };
        app()->runningInConsole() ? $run() : app()->terminating($run);
    }

    /**
     * Offers and reminders: only to people who agreed to offers
     * (users.marketing_consent) and have a phone; STOP replies are
     * checked again when sending.
     */
    public static function marketing(string $event, ?\App\Models\User $user, ?Tenant $tenant, array $vars = []): void
    {
        if (! $user || ! $user->marketing_consent || ! $user->phone || ($user->is_guest ?? false) || $user->erased_at) {
            return;
        }
        self::send($event, $user->phone, $tenant, ['customer_name' => $user->name ?: 'there'] + $vars);
    }

    /** The part of a site address after the domain (for button links). */
    public static function path(?string $url): string
    {
        $url = (string) $url;
        $p = parse_url($url);
        if ($p === false || ! isset($p['host'])) {
            return ltrim($url, '/');
        }

        return ltrim(($p['path'] ?? '').(isset($p['query']) ? '?'.$p['query'] : '').(isset($p['fragment']) ? '#'.$p['fragment'] : ''), '/');
    }

    /** Brand and support details, as customers know them. */
    public static function common(?Tenant $tenant): array
    {
        $master = Tenant::query()->where('type', Tenant::TYPE_MASTER)->first();

        return [
            'brand_name' => self::brand($tenant),
            'support_email' => $tenant?->support_email ?: ($master?->support_email ?: (string) config('mail.from.address')),
            'support_phone' => $tenant?->support_phone ?: ($master?->support_phone ?: ($tenant?->support_email ?: ($master?->support_email ?: (string) config('mail.from.address')))),
        ];
    }

    /**
     * The brand name (FyndMyTrip, or a partner's own), never the company's
     * legal name: AFYND PRIVATE LIMITED is for invoices only.
     */
    public static function brand(?Tenant $tenant): string
    {
        $tenant ??= Tenant::query()->where('type', Tenant::TYPE_MASTER)->first();
        $name = trim((string) preg_replace('/\s*\(master\)\s*$/i', '', (string) ($tenant?->name ?? '')));

        return $name !== '' ? $name : 'FyndMyTrip';
    }
}
