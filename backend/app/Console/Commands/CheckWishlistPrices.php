<?php

namespace App\Console\Commands;

use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Reviews\Models\WishlistItem;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Console\Command;

/** Re-price saved holiday packages and email the traveller when one gets cheaper. */
class CheckWishlistPrices extends Command
{
    protected $signature = 'wishlist:check-prices {--limit=500}';

    protected $description = 'Email travellers when a package in their wishlist drops in price';

    public function handle(NotificationService $notify, SettingsService $settings): int
    {
        $pct = (float) $settings->value('reviews', 'wishlist_drop_pct', 3);
        $sent = 0;
        WishlistItem::query()->where('module', 'holiday')
            ->where(fn ($q) => $q->whereNull('last_checked_at')->orWhere('last_checked_at', '<', now()->subHours(20)))
            ->orderBy('last_checked_at')->limit((int) $this->option('limit'))->get()
            ->each(function (WishlistItem $w) use ($notify, $pct, &$sent) {
                $price = HolidayPackage::query()->where('slug', substr($w->subject_key, 8))->where('status', HolidayPackage::STATUS_ACTIVE)->value('sell_price');
                $old = (float) $w->last_price;
                $w->last_checked_at = now();
                if ($price === null) {
                    $w->save();

                    return;
                }
                $price = (float) $price;
                $dropped = $old > 0 && $price <= $old * (1 - $pct / 100);
                $w->last_price = $price;
                if ($dropped && $w->notify_price_drop && (! $w->notified_at || $w->notified_at->lt(now()->subDays(3)))) {
                    $u = User::query()->find($w->user_id);
                    if ($u?->email) {
                        try {
                            $tenant = $w->tenant_id ? Tenant::query()->find($w->tenant_id) : null;
                            $notify->send('wishlist_price_drop', 'email', $u->email, [
                                'customer_name' => $u->name, 'item' => $w->title, 'old_price' => $w->currency.' '.number_format($old),
                                'new_price' => $w->currency.' '.number_format($price), 'saving' => $w->currency.' '.number_format($old - $price),
                                'item_url' => rtrim($tenant?->custom_domain ? 'https://'.$tenant->custom_domain : config('app.frontend_url'), '/').$w->url,
                                'brand_name' => $tenant?->name ?: 'FyndMyTrip',
                            ], $tenant);
                            \App\Domains\Notifications\Services\WhatsAppEvents::marketing('wishlist_price_drop', $u, $tenant, ['item' => $w->title, 'old_price' => $w->currency.' '.number_format($old), 'new_price' => $w->currency.' '.number_format($price), 'item_path' => ltrim((string) $w->url, '/')]);
                            $w->notified_at = now();
                            $sent++;
                        } catch (\Throwable $e) {
                            report($e);
                        }
                    }
                }
                $w->save();
            });
        $this->info("Sent {$sent} wishlist price-drop emails.");

        return self::SUCCESS;
    }
}
