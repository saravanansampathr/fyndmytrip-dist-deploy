<?php

namespace App\Console\Commands;

use App\Domains\Automation\Models\AutomationRun;
use App\Domains\Automation\Services\BriefingService;
use App\Domains\Settings\Services\SettingsService;
use Illuminate\Console\Command;

/** Morning AI briefing to the staff alert list (Admin → AI & automation). Checked hourly. */
class SendDailyBriefing extends Command
{
    protected $signature = 'automation:briefing {--force}';

    protected $description = 'Email the daily AI briefing to the alert list';

    public function handle(SettingsService $settings, BriefingService $briefing): int
    {
        $cfg = $settings->value('automation', 'daily_briefing', []);
        if (! $this->option('force') && (empty($cfg['enabled']) || (int) now()->format('G') !== (int) ($cfg['hour'] ?? 8))) {
            return self::SUCCESS;
        }
        $key = 'briefing:'.now()->toDateString();
        if (! $this->option('force') && AutomationRun::already($key)) {
            return self::SUCCESS;
        }
        $sent = $briefing->email();
        AutomationRun::record('briefing', $sent ? 'done' : 'skipped', $sent ? "Morning briefing emailed to {$sent} people." : 'No alert emails set.', null, null, null, $this->option('force') ? null : $key);
        $this->info("Briefing sent to {$sent}.");

        return self::SUCCESS;
    }
}
