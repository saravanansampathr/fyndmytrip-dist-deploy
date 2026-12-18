<?php

namespace App\Console\Commands;

use App\Domains\Marketing\Models\NewsletterSubscriber;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Api\EmailPreferencesController;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Sends the "promotion" email (Admin settings → Messages) to everyone of a
 * tenant who opted in: newsletter subscribers plus customers with offers
 * consent. Each email has a signed unsubscribe link. Run with --dry-run
 * first to see the count.
 *   php artisan promotions:send --tenant=1 --title="Monsoon sale" --text="Up to 20% off domestic flights" --code=MONSOON20 [--url=https://...] [--dry-run]
 */
class SendPromotion extends Command
{
    protected $signature = 'promotions:send {--tenant= : Tenant id (default: the master tenant)} {--title=} {--text=} {--code=} {--url=} {--dry-run} {--limit=5000} {--whatsapp : Also send the WhatsApp offer (fmt_promotion) to customers who agreed to offers}';

    protected $description = 'Email an offer to subscribers and customers who agreed to offers';

    public function handle(NotificationService $notify): int
    {
        $tenant = $this->option('tenant') ? Tenant::query()->find($this->option('tenant')) : Tenant::query()->where('type', Tenant::TYPE_MASTER)->first();
        if (! $this->option('title') || ! $this->option('text')) {
            $this->error('--title and --text are required.');

            return self::FAILURE;
        }
        $emails = NewsletterSubscriber::query()->where('tenant_id', $tenant?->id)->whereNull('unsubscribed_at')->pluck('email')
            ->merge(User::query()->where('tenant_id', $tenant?->id)->where('marketing_consent', true)->whereNull('erased_at')->whereNotNull('email')->pluck('email'))
            ->map(fn ($e) => strtolower(trim($e)))->filter(fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))->unique()->take((int) $this->option('limit'));

        $this->info(($this->option('dry-run') ? 'Would send to ' : 'Sending to ').$emails->count().' people.');
        $waUsers = $this->option('whatsapp')
            ? User::query()->where('tenant_id', $tenant?->id)->where('marketing_consent', true)->whereNull('erased_at')->whereNotNull('phone')->where('is_guest', false)->limit((int) $this->option('limit'))->get()
            : collect();
        if ($this->option('whatsapp')) {
            $this->info(($this->option('dry-run') ? 'Would send ' : 'Sending ').$waUsers->count().' WhatsApp offers (people who replied STOP are skipped).');
        }
        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }
        $brand = \App\Support\TenantMailBranding::resolve($tenant);
        $url = $this->option('url') ?: rtrim($tenant?->custom_domain ? 'https://'.$tenant->custom_domain : (string) config('app.frontend_url'), '/').'/?utm_source=email&utm_medium=promotion';
        $names = User::query()->whereIn('email', $emails)->pluck('name', 'email');
        foreach ($emails as $email) {
            $notify->send('promotion', 'email', $email, [
                'customer_name' => $names[$email] ?? 'there',
                'offer_title' => $this->option('title'), 'offer_text' => $this->option('text'), 'offer_code' => $this->option('code') ?: '—',
                'manage_url' => $url, 'unsubscribe_url' => EmailPreferencesController::link($email),
                'brand_name' => $brand['brand_name'], 'support_email' => $brand['support_email'], 'support_phone' => $brand['support_phone'] ?? '',
            ], $tenant);
        }

        foreach ($waUsers as $u) {
            \App\Domains\Notifications\Services\WhatsAppEvents::marketing('promotion', $u, $tenant, [
                'offer_text' => $this->option('text'), 'offer_code' => $this->option('code') ?: 'no code needed',
                'offer_path' => \App\Domains\Notifications\Services\WhatsAppEvents::path($this->option('url') ?: 'offers') ?: 'offers',
            ]);
        }

        return self::SUCCESS;
    }
}
