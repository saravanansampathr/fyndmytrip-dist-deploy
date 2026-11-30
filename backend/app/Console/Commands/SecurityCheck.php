<?php

namespace App\Console\Commands;

use App\Support\Security\SecurityAudit;
use Illuminate\Console\Command;

/** `php artisan security:check` — run after every deploy. Exit code 1 on any failure. */
class SecurityCheck extends Command
{
    protected $signature = 'security:check';

    protected $description = 'Check this server for common security mistakes (debug on, demo payments, weak admin passwords...)';

    public function handle(SecurityAudit $audit): int
    {
        $failed = false;
        foreach ($audit->run() as $r) {
            $tag = ['fail' => '<error> FAIL </error>', 'warn' => '<comment> WARN </comment>', 'ok' => '<info>  OK  </info>'][$r['level']];
            $this->line("{$tag} {$r['check']}: {$r['message']}");
            $failed = $failed || $r['level'] === 'fail';
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
