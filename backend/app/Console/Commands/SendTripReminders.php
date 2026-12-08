<?php

namespace App\Console\Commands;

use App\Domains\Booking\Models\Booking;
use App\Domains\Notifications\Services\NotificationService;
use Illuminate\Console\Command;

/** Day-before-travel reminder (email, SMS, WhatsApp), once per booking. */
class SendTripReminders extends Command
{
    protected $signature = 'notifications:trip-reminders';

    protected $description = 'Remind travellers the day before their trip';

    public function handle(NotificationService $notify): int
    {
        $n = 0;
        Booking::withoutTenantScope()->notImported()->whereIn('status', [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED])
            ->whereDate('travel_date_start', now()->addDay()->toDateString())
            ->orderBy('id')->chunkById(100, function ($rows) use ($notify, &$n) {
                foreach ($rows as $b) {
                    $meta = $b->metadata ?? [];
                    if (! empty($meta['trip_reminder_sent_at'])) {
                        continue;
                    }
                    $notify->sendForBooking('trip_reminder', $b);
                    $meta['trip_reminder_sent_at'] = now()->toIso8601String();
                    $b->forceFill(['metadata' => $meta])->saveQuietly();
                    $n++;
                }
            });
        $this->info("Sent {$n} trip reminders.");

        return self::SUCCESS;
    }
}
