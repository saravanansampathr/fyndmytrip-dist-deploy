<?php

namespace App\Domains\Settings\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Health of the running site: database, cache, storage, whether the
 * scheduler (cron) is running, and when the last backup was made. Used by
 * the public /health check (for an uptime monitor) and the admin page.
 */
class SystemStatus
{
    public const HEARTBEAT_KEY = 'fyndmytrip:scheduler:last_run';

    public const BACKUP_KEY = 'fyndmytrip:backup:last';

    public function report(bool $detailed = false): array
    {
        $checks = [];

        try {
            DB::select('select 1');
            $checks['database'] = ['ok' => true];
        } catch (Throwable $e) {
            $checks['database'] = ['ok' => false, 'message' => $detailed ? $e->getMessage() : 'unreachable'];
        }

        try {
            Cache::put('fyndmytrip:health', 1, 60);
            $checks['cache'] = ['ok' => Cache::get('fyndmytrip:health') === 1];
        } catch (Throwable $e) {
            $checks['cache'] = ['ok' => false, 'message' => $detailed ? $e->getMessage() : 'unavailable'];
        }

        $checks['storage'] = ['ok' => is_writable(storage_path('app')) && is_writable(storage_path('logs'))];

        $beat = Cache::get(self::HEARTBEAT_KEY);
        $checks['scheduler'] = [
            'ok' => $beat && now()->diffInMinutes(\Carbon\Carbon::parse($beat), true) <= 10,
            'last_run' => $beat,
            'message' => $beat ? null : 'The cron job for "php artisan schedule:run" has not run yet. Add it in cPanel → Cron Jobs to run every minute.',
        ];

        // Every deploy runs "optimize:clear", which empties the cache, so the
        // last-backup note can vanish although the backup files are there.
        // Then go by the newest database dump on disk.
        $backup = Cache::get(self::BACKUP_KEY) ?? $this->newestBackupOnDisk();
        $checks['backup'] = [
            'ok' => $backup && ($backup['ok'] ?? false) && now()->diffInHours(\Carbon\Carbon::parse($backup['at']), true) <= 30,
            // The public check (uptime monitor) gets only when; file names and
            // error text are for the admin page.
            'last' => $detailed || ! $backup ? $backup : ['ok' => $backup['ok'] ?? false, 'at' => $backup['at'] ?? null],
        ];

        $critical = $checks['database']['ok'] && $checks['storage']['ok'];
        $report = ['status' => $critical ? (collect($checks)->every(fn ($c) => $c['ok']) ? 'ok' : 'degraded') : 'down', 'checks' => $checks, 'time' => now()->toIso8601String()];

        if ($detailed) {
            $report['app'] = [
                'environment' => app()->environment(),
                'debug' => (bool) config('app.debug'),
                'php' => PHP_VERSION,
                'queue' => config('queue.default'),
                'backups' => collect(File::exists(storage_path('app/backups')) ? File::files(storage_path('app/backups')) : [])
                    ->sortByDesc(fn ($f) => $f->getMTime())->take(10)
                    ->map(fn ($f) => ['file' => $f->getFilename(), 'size_kb' => (int) round($f->getSize() / 1024), 'at' => date('c', $f->getMTime())])->values(),
            ];
            if (config('app.debug') && app()->environment('production')) {
                $report['warnings'][] = 'APP_DEBUG is on in production: error pages can show secrets. Set APP_DEBUG=false in .env.';
            }
            // php artisan security:check, shown on Admin settings → Security & health.
            foreach (app(\App\Support\Security\SecurityAudit::class)->problems() as $problem) {
                $report['warnings'][] = $problem;
            }
            $report['warnings'] = array_values(array_unique($report['warnings'] ?? []));
        }

        return $report;
    }

    /** The newest database_* file in storage/app/backups, as a last-backup note. */
    protected function newestBackupOnDisk(): ?array
    {
        $dir = storage_path('app/backups');
        if (! File::isDirectory($dir)) {
            return null;
        }
        $newest = collect(File::files($dir))
            ->filter(fn ($f) => str_starts_with($f->getFilename(), 'database_') && $f->getSize() > 100)
            ->sortByDesc(fn ($f) => $f->getMTime())
            ->first();

        return $newest ? ['ok' => true, 'at' => \Carbon\Carbon::createFromTimestamp($newest->getMTime())->toIso8601String(), 'files' => [$newest->getFilename()], 'from' => 'disk'] : null;
    }
}
