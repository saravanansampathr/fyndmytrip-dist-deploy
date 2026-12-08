<?php

namespace App\Console\Commands;

use App\Domains\Booking\Models\Booking;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Settings\Services\SettingsService;
use Illuminate\Console\Command;

/**
 * One nudge per held, unpaid booking, half-way through its hold, to signed-in
 * customers and agents (guests have no My Trips page to pay from).
 */
class SendPaymentPendingReminders extends Command
{
    protected $signature = 'notifications:payment-pending';

    protected $description = 'Remind customers to pay for held bookings before the hold is released';

    public function handle(NotificationService $notify, SettingsService $settings): int
    {
        $minutes = (int) $settings->value('platform', 'hold_expiry_minutes', 60);
        if ($minutes < 20) {
            return self::SUCCESS;
        }
        $n = 0;
        Booking::withoutTenantScope()->notImported()->where('status', Booking::STATUS_HELD)
            ->where('created_at', '<=', now()->subMinutes(intdiv($minutes, 2)))
            ->where('created_at', '>', now()->subMinutes($minutes - 5))
            ->with('createdBy')->orderBy('id')->chunkById(100, function ($rows) use ($notify, $minutes, &$n) {
                foreach ($rows as $b) {
                    $meta = $b->metadata ?? [];
                    if (! empty($meta['payment_reminder_sent_at']) || ! $b->createdBy || ($b->createdBy->is_guest ?? false)) {
                        continue;
                    }
                    $vars = $notify->bookingVars($b);
                    $notify->sendForBooking('payment_pending', $b, [
                        'pay_url' => $vars['manage_url'],
                        'hold_expires' => $b->created_at->copy()->addMinutes($minutes)->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('d M, h:i A'),
                    ]);
                    $meta['payment_reminder_sent_at'] = now()->toIso8601String();
                    $b->forceFill(['metadata' => $meta])->saveQuietly();
                    $n++;
                }
            });
        $this->info("Sent {$n} payment reminders.");

        return self::SUCCESS;
    }
}
