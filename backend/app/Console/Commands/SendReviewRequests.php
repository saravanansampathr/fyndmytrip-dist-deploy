<?php

namespace App\Console\Commands;

use App\Domains\Booking\Models\Booking;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Reviews\Models\Review;
use App\Domains\Settings\Services\SettingsService;
use App\Http\Controllers\Api\ReviewController;
use Illuminate\Console\Command;

/** "How was your trip?" email a day after travel, once per booking. */
class SendReviewRequests extends Command
{
    protected $signature = 'reviews:send-requests {--limit=300}';

    protected $description = 'Ask travellers to review trips that just finished';

    public function handle(NotificationService $notify, SettingsService $settings): int
    {
        if (! $settings->value('reviews', 'enabled', true) || ! $settings->value('reviews', 'request_emails', true)) {
            return self::SUCCESS;
        }
        $after = max(0, (int) $settings->value('reviews', 'request_after_days', 1));
        $sent = 0;
        Booking::withoutTenantScope()->notImported()->with(['segments', 'createdBy', 'tenant'])
            ->whereIn('status', [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED])
            ->whereNotNull('created_by_user_id')
            ->whereRaw('COALESCE(travel_date_end, travel_date_start) <= ?', [now()->subDays($after)->toDateString()])
            ->whereRaw('COALESCE(travel_date_end, travel_date_start) >= ?', [now()->subDays($after + 14)->toDateString()])
            ->whereNotIn('id', Review::query()->select('booking_id'))
            ->limit((int) $this->option('limit'))->get()
            ->each(function (Booking $b) use ($notify, &$sent) {
                $meta = $b->metadata ?? [];
                if (! empty($meta['review_requested_at']) || ! $b->createdBy?->email) {
                    return;
                }
                [, $name] = app(ReviewController::class)->subjectFor($b);
                $base = rtrim($b->tenant?->custom_domain ? 'https://'.$b->tenant->custom_domain : config('app.frontend_url'), '/');
                try {
                    $notify->send('review_request', 'email', $b->createdBy->email, [
                        'customer_name' => $b->createdBy->name, 'booking_code' => $b->booking_code, 'item' => $name,
                        'review_url' => $base.'/my-reviews?booking='.$b->id, 'brand_name' => $b->tenant?->name ?: 'FyndMyTrip',
                    ], $b->tenant, $b->id);
                    \App\Domains\Notifications\Services\WhatsAppEvents::marketing('review_request', $b->createdBy, $b->tenant, ['booking_code' => $b->booking_code, 'item' => $name, 'manage_path' => 'my-reviews?booking='.$b->id]);
                    $sent++;
                } catch (\Throwable $e) {
                    report($e);
                }
                $meta['review_requested_at'] = now()->toIso8601String();
                $b->metadata = $meta;
                $b->saveQuietly();
            });
        $this->info("Sent {$sent} review requests.");

        return self::SUCCESS;
    }
}
