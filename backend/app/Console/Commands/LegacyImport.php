<?php

namespace App\Console\Commands;

use App\Domains\LegacyImport\Services\LegacyImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

/**
 * Brings the old portal's agents, customers, bookings, payments and wallet
 * history over (docs/migration/OLD_PORTAL_IMPORT.md).
 *
 *   php artisan legacy:import storage/app/legacy/2026-12-03            (dry run: checks everything, writes nothing)
 *   php artisan legacy:import storage/app/legacy/2026-12-03 --commit   (backup first, then import in one transaction)
 *
 * Safe to run again: what is already imported is skipped, new bookings and
 * wallet transactions are added (final sync at cut-over).
 */
class LegacyImport extends Command
{
    protected $signature = 'legacy:import
        {dir : Folder with the staging CSV files}
        {--source=multiicon : Name of the old system (keeps its ids apart)}
        {--commit : Really write (default is a dry run)}
        {--skip-backup : Do not take a database backup first (tests only)}
        {--allow-balance-adjustment : Post a correction entry when a wallet history does not add up to its closing balance (default: stop)}
        {--ignore-running-balance : Do not stop when an old "balance after" figure differs from the recomputed one}
        {--keep-past-passports : Also keep passport numbers for trips already taken}
        {--as-of= : Date for "balance brought forward" entries (default: now)}
        {--label= : Note for this batch}
        {--report= : Write the full report (JSON) and wallet reconciliation (CSV) here}';

    protected $description = 'Import agents, customers, bookings, payments and wallets from the old portal';

    public function handle(): int
    {
        $dir = (string) $this->argument('dir');
        if (! is_dir($dir)) {
            $this->error("No such folder: {$dir}");

            return self::FAILURE;
        }
        $commit = (bool) $this->option('commit');
        if ($commit && ! $this->option('skip-backup')) {
            $this->info('Taking a database backup first...');
            if (Artisan::call('backup:run', ['--no-files' => true]) !== 0) {
                $this->error('Backup failed, so nothing was imported:');
                $this->line(Artisan::output());

                return self::FAILURE;
            }
            $this->line(trim(Artisan::output()));
        }

        $importer = new LegacyImporter($dir, (string) $this->option('source'), ! $commit, [
            'allow_balance_adjustment' => (bool) $this->option('allow-balance-adjustment'),
            'ignore_running_balance' => (bool) $this->option('ignore-running-balance'),
            'keep_past_passports' => (bool) $this->option('keep-past-passports'),
            'as_of' => $this->option('as-of'),
            'label' => $this->option('label'),
        ]);
        $report = $importer->run();

        $this->info(($report['dry_run'] ? 'DRY RUN' : 'IMPORT').' batch #'.($report['batch_id'] ?? '?'));
        foreach ($report['counts'] as $k => $v) {
            $this->line(sprintf('  %-40s %d', str_replace('_', ' ', $k), $v));
        }
        if ($report['card_data']['dropped_columns'] ?? []) {
            $this->warn('Card columns dropped (never imported): '.implode(', ', $report['card_data']['dropped_columns']));
        }
        if ($report['card_data']['masked_values'] ?? 0) {
            $this->warn("Card numbers masked inside other fields: {$report['card_data']['masked_values']}");
        }
        $w = collect($report['wallets']);
        if ($w->isNotEmpty()) {
            $this->line('');
            $this->table(['Owner', 'Name', 'Old balance', 'New balance', 'Entries added', 'Status'],
                $w->map(fn ($r) => [$r['owner'], mb_strimwidth($r['name'], 0, 40, '…'), $r['old_balance'] ?? '-', $r['new_balance'], $r['entries_added'], $r['status']])->all());
        }
        foreach (array_slice($report['warnings'], 0, 100) as $m) {
            $this->warn('  '.$m);
        }
        if (count($report['warnings']) > 100) {
            $this->warn('  ... and '.(count($report['warnings']) - 100).' more warnings (see --report)');
        }
        foreach (array_slice($report['errors'], 0, 200) as $m) {
            $this->error('  '.$m);
        }

        if ($path = $this->option('report')) {
            @mkdir($path, 0775, true);
            file_put_contents(rtrim($path, '/').'/report.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            $fh = fopen(rtrim($path, '/').'/wallet_reconciliation.csv', 'w');
            fputcsv($fh, ['owner', 'name', 'wallet_id', 'old_balance', 'new_balance', 'entries_added', 'already_imported', 'status'], ',', '"', '\\');
            foreach ($report['wallets'] as $r) {
                fputcsv($fh, [$r['owner'], $r['name'], $r['wallet_id'], $r['old_balance'], $r['new_balance'], $r['entries_added'], $r['already_imported'], $r['status']], ',', '"', '\\');
            }
            fclose($fh);
            $this->line("Report written to {$path}");
        }

        if (! $report['ok']) {
            $this->error(count($report['errors']).' problem(s). Nothing was written.');

            return self::FAILURE;
        }
        $this->info($report['dry_run']
            ? 'All checks passed. Nothing was written (dry run). Add --commit to import.'
            : ($w->every(fn ($r) => $r['status'] === 'ok')
                ? 'Imported. Every wallet matches the old portal to the paisa.'
                : 'Imported. Some wallets have a note (see the Status column).'));

        return self::SUCCESS;
    }
}
