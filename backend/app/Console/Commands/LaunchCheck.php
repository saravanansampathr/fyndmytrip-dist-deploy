<?php

namespace App\Console\Commands;

use App\Domains\Settings\Services\LaunchReadiness;
use Illuminate\Console\Command;

/** `php artisan launch:check` — can this site take a real booking? Exit code 1 while anything blocks it. */
class LaunchCheck extends Command
{
    protected $signature = 'launch:check';

    protected $description = 'List what still blocks real bookings (payment gateway, suppliers, email, cron, company details...)';

    public function handle(LaunchReadiness $readiness): int
    {
        $s = $readiness->summary();
        $group = null;
        foreach ($s['items'] as $i) {
            if ($i['group'] !== $group) {
                $group = $i['group'];
                $this->newLine();
                $this->line('<options=bold>'.strtoupper($group).'</>');
            }
            $tag = ['fail' => '<error> BLOCKS </error>', 'warn' => '<comment>  WARN  </comment>', 'ok' => '<info>   OK   </info>'][$i['level']];
            $this->line("{$tag} {$i['title']}: {$i['message']}");
        }
        $this->newLine();
        $this->line($s['ready'] ? '<info>Ready to take real bookings.</info>' : "<error>{$s['fail']} item(s) block real bookings.</error>");

        return $s['ready'] ? self::SUCCESS : self::FAILURE;
    }
}
