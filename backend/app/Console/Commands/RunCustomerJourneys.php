<?php

namespace App\Console\Commands;

use App\Domains\Engagement\Services\EngagementService;
use Illuminate\Console\Command;

/**
 * Customer journeys (Admin → Customer journeys): sends the journey emails
 * that are due, scheduled announcements and new-coupon announcements, and
 * credits bookings to the email that brought them. Runs every 15 minutes;
 * nothing goes out outside the sending hours set in admin.
 */
class RunCustomerJourneys extends Command
{
    protected $signature = 'engagement:run {--now : Ignore the sending hours}';

    protected $description = 'Send due customer-journey emails and announcements, and record conversions';

    public function handle(EngagementService $engagement): int
    {
        $r = $engagement->run(null, (bool) $this->option('now'));
        $this->info("Sent {$r['sent']} journey emails, {$r['announcements']} announcements processed, {$r['conversions']} new conversions.".($r['skipped'] ? ' '.$r['skipped'] : ''));

        return self::SUCCESS;
    }
}
