<?php

namespace App\Console\Commands;

use App\Domains\Booking\Models\Booking;
use App\Domains\Marketing\Models\SearchEvent;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Api\EmailPreferencesController;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * "Still planning your trip?" Sent 2–26 hours after a signed-in customer
 * who agreed to offers searched and did not book that service since, at
 * most once every 3 days per person, never for a date already past.
 */
class SendAbandonedSearchEmails extends Command
{
    protected $signature = 'notifications:abandoned-searches';

    protected $description = 'Email customers (with offers consent) about searches they did not book';

    protected const PATHS = ['flight' => '/flights', 'hotel' => '/hotels', 'bus' => '/buses'];

    public function handle(NotificationService $notify): int
    {
        SearchEvent::query()->where('searched_at', '<', now()->subDays(30))->delete();

        $latest = SearchEvent::query()->whereNull('emailed_at')
            ->whereBetween('searched_at', [now()->subHours(26), now()->subHours(2)])
            ->where(fn ($q) => $q->whereNull('travel_date')->orWhere('travel_date', '>=', now()->toDateString()))
            ->orderByDesc('searched_at')->get()->unique('user_id');
        $n = 0;
        foreach ($latest as $ev) {
            $user = User::query()->find($ev->user_id);
            if (! $user || ! $user->marketing_consent || ! $user->email) {
                continue;
            }
            $recent = SearchEvent::query()->where('user_id', $user->id)->where('emailed_at', '>', now()->subDays(3))->exists();
            $booked = Booking::withoutTenantScope()->where('created_by_user_id', $user->id)->where('module', $ev->module)
                ->where('created_at', '>=', $ev->searched_at)->exists();
            if ($recent || $booked) {
                SearchEvent::query()->where('user_id', $user->id)->whereNull('emailed_at')->where('searched_at', '<=', $ev->searched_at)->update(['emailed_at' => now()]);

                continue;
            }
            $tenant = $ev->tenant_id ? Tenant::query()->find($ev->tenant_id) : null;
            $brand = \App\Support\TenantMailBranding::resolve($tenant);
            $notify->send('abandoned_search', 'email', $user->email, [
                'customer_name' => $user->name ?: 'there',
                'service' => ['flight' => 'flight', 'hotel' => 'hotel', 'bus' => 'bus'][$ev->module] ?? $ev->module,
                'trip' => $ev->summary,
                'travel_date' => $ev->travel_date?->format('d M Y') ?? 'your dates',
                'search_url' => $this->searchUrl($ev, $tenant),
                'unsubscribe_url' => EmailPreferencesController::link($user->email),
                'brand_name' => $brand['brand_name'], 'support_email' => $brand['support_email'], 'support_phone' => $brand['support_phone'] ?? '',
            ], $tenant);
            \App\Domains\Notifications\Services\WhatsAppEvents::marketing('abandoned_search', $user, $tenant, [
                'service' => ['flight' => 'flight', 'hotel' => 'hotel', 'bus' => 'bus'][$ev->module] ?? $ev->module,
                'trip' => $ev->summary, 'travel_date' => $ev->travel_date?->format('d M Y') ?? 'your dates',
                'search_path' => \App\Domains\Notifications\Services\WhatsAppEvents::path($this->searchUrl($ev, $tenant)),
            ]);
            SearchEvent::query()->where('user_id', $user->id)->whereNull('emailed_at')->update(['emailed_at' => now()]);
            $n++;
        }
        $this->info("Sent {$n} abandoned-search emails.");

        return self::SUCCESS;
    }

    protected function searchUrl(SearchEvent $ev, ?Tenant $tenant): string
    {
        $base = rtrim($tenant?->custom_domain ? 'https://'.$tenant->custom_domain : (string) config('app.frontend_url'), '/');
        $q = $ev->query ?? [];
        $params = match ($ev->module) {
            'hotel' => ['city' => $q['city'] ?? '', 'check_in' => $q['check_in_date'] ?? '', 'check_out' => $q['check_out_date'] ?? ''],
            default => ['from' => $q['origin'] ?? '', 'to' => $q['destination'] ?? '', 'date' => $q['departure_date'] ?? ''],
        };

        return $base.(self::PATHS[$ev->module] ?? '/').'?'.http_build_query(array_filter($params)).'&utm_source=email&utm_medium=abandoned_search';
    }
}
