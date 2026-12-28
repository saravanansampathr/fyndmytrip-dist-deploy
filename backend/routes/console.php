<?php

use App\Console\Commands\SendScheduledReports;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// "Anything missed... scheduled/emailed reports" — see
// SendScheduledReports's own docblock for why a single daily run (rather
// than separate daily/weekly/monthly cron timings) is enough to cover
// every frequency. This requires ONE cron entry on the server itself:
//   * * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
// — Laravel's scheduler checks every minute whether anything registered
// here is due, and dailyAt('02:00') only actually fires once a day.
Schedule::command(SendScheduledReports::class)->dailyAt('02:00');

// Phase 1 (launch blockers). All need the same single cron entry above.
Schedule::call(fn () => \Illuminate\Support\Facades\Cache::forever(\App\Domains\Settings\Services\SystemStatus::HEARTBEAT_KEY, now()->toIso8601String()))
    ->everyMinute()->name('scheduler-heartbeat');
Schedule::command(\App\Console\Commands\ReconcilePayments::class)->everyTenMinutes()->withoutOverlapping();
Schedule::command(\App\Console\Commands\BackupDatabase::class)->dailyAt('01:30')->withoutOverlapping();

// Phase 2 jobs (same single cron entry).
Schedule::command(\App\Console\Commands\ExpireHeldBookings::class)->everyFiveMinutes()->withoutOverlapping();
Schedule::command(\App\Console\Commands\TicketingDeadlineAlerts::class)->hourly()->withoutOverlapping();
Schedule::call(fn () => app(\App\Domains\Webhooks\Services\WebhookDispatcher::class)->retryDue())
    ->everyMinute()->name('webhooks-retry')->withoutOverlapping();
Schedule::command(\App\Console\Commands\KycExpiryReminders::class)->dailyAt('09:00')->withoutOverlapping();

// Phase 3 jobs (same single cron entry).
Schedule::command(\App\Console\Commands\CheckFareAlerts::class)->everySixHours()->withoutOverlapping();
Schedule::command(\App\Console\Commands\CheckWishlistPrices::class)->dailyAt('07:30')->withoutOverlapping();
// Uploaded passports are deleted when no longer needed (see config/passport.php).
Schedule::command(\App\Console\Commands\PurgePassportScans::class)->hourlyAt(23)->withoutOverlapping();
Schedule::command(\App\Console\Commands\SendReviewRequests::class)->dailyAt('10:00')->withoutOverlapping();
Schedule::command(\App\Console\Commands\CreditLoyaltyPoints::class)->dailyAt('02:45')->withoutOverlapping();
Schedule::call(fn () => app(\App\Domains\Loyalty\Services\LoyaltyService::class)->expire())->dailyAt('03:00')->name('loyalty-expire')->withoutOverlapping();

// Customer emails (templates in Admin settings → Messages; branded HTML layout
// in resources/views/emails/layout.blade.php).
Schedule::command(\App\Console\Commands\SendTripReminders::class)->dailyAt('09:00')->withoutOverlapping();
Schedule::command(\App\Console\Commands\SendPaymentPendingReminders::class)->everyFiveMinutes()->withoutOverlapping();
Schedule::command(\App\Console\Commands\SendAbandonedSearchEmails::class)->hourlyAt(17)->withoutOverlapping();

// AI & automation: auto-ticketing retries + time-based workflow rules, and
// the optional morning briefing email (Admin → AI & automation).
Schedule::command(\App\Console\Commands\RunWorkflows::class)->everyMinute()->withoutOverlapping();
Schedule::command(\App\Console\Commands\SendDailyBriefing::class)->hourlyAt(5)->withoutOverlapping();

// Customer journeys: welcome / services / offer / need-help / can-we-help
// emails, announcements and conversion tracking (Admin → Customer journeys).
Schedule::command(\App\Console\Commands\RunCustomerJourneys::class)->everyFifteenMinutes()->withoutOverlapping();
// Travel assistant: delete conversations older than the kept period (default 180 days).
Schedule::command(\App\Console\Commands\PruneAssistantConversations::class)->dailyAt('03:30')->withoutOverlapping();

// WhatsApp: read Meta's approval decisions for the message templates.
Schedule::command(\App\Console\Commands\WhatsAppTemplates::class, ['sync'])->dailyAt('06:20')->withoutOverlapping();
// WhatsApp: send started broadcasts a little at a time.
Schedule::command(\App\Console\Commands\WhatsAppBroadcastsSend::class)->everyMinute()->withoutOverlapping(5);
// Paid WhatsApp add-on: this month's fee from wallets (or listed to invoice); daily, so a low wallet is tried again.
Schedule::command(\App\Console\Commands\WhatsAppAddonCharges::class)->dailyAt('06:40')->withoutOverlapping();
