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
// Partner API: forget Idempotency-Keys older than a day (config/partner_api.php).
Schedule::call(fn () => \App\Http\Middleware\EnsurePartnerIdempotency::prune())
    ->dailyAt('03:10')->name('partner-idempotency-prune')->withoutOverlapping();
// Interest on overdue partner credit (Partner terms: 18% a year from the due date).
Schedule::command(\App\Console\Commands\AccrueCreditInterest::class)->dailyAt('00:20')->withoutOverlapping();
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

// Booking accounts: remind suppliers about refunds past their due date (and tell staff).
Schedule::command('accounts:supplier-refund-reminders')->dailyAt('10:00');

// TripJack hotels: refresh TripJack's city list weekly (does nothing until a
// TripJack key is saved). Reads TripJack's content API only.
Schedule::command(\App\Console\Commands\SyncTripJackHotelCities::class)->weeklyOn(1, '04:10')->withoutOverlapping();

// Partner finance (Dec 31 2026, gaps-1): low balance emails hourly, GST-on-commission
// statements on the 2nd for last month (only when switched on), credit statements on the 1st (only when switched on).
Schedule::command(\App\Console\Commands\SendLowBalanceAlerts::class)->hourlyAt(41)->withoutOverlapping();
Schedule::command(\App\Console\Commands\BuildCommissionGstStatements::class)->monthlyOn(2, '06:00')->withoutOverlapping();
Schedule::command(\App\Console\Commands\SendCreditStatements::class)->monthlyOn(1, '08:00')->withoutOverlapping();
// The bell (gaps-2): old read notifications go after 90 days.
Schedule::command(\App\Console\Commands\PruneUserNotifications::class)->dailyAt('03:40')->withoutOverlapping();
// Download centre (gaps-3): files are kept 30 days.
Schedule::command(\App\Console\Commands\PruneReportDownloads::class)->dailyAt('03:50')->withoutOverlapping();

// CRM lead to cash (Jan 2027): confirm payment links the gateway reported paid, expire old links,
// and put due lead follow-ups on the assignee's bell.
Schedule::command(\App\Console\Commands\RunPaymentRequests::class)->everyFiveMinutes()->withoutOverlapping();
