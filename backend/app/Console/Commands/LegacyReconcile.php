<?php

namespace App\Console\Commands;

use App\Domains\Booking\Models\Booking;
use App\Domains\LegacyImport\Services\LegacyImporter;
use App\Domains\LegacyImport\Services\StagingReader;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use Brick\Math\BigDecimal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only check after an import (and again just before go-live): every
 * wallet's balance here vs the old portal's closing balance, the ledger
 * adding up to the wallet balance, and per agent the number and value of
 * bookings. Writes nothing.
 */
class LegacyReconcile extends Command
{
    protected $signature = 'legacy:reconcile {dir : Folder with the staging CSV files} {--source=multiicon} {--csv= : Also write the comparison to this CSV file}';

    protected $description = 'Compare imported wallets and bookings with the old portal export (read-only)';

    public function handle(): int
    {
        $reader = new StagingReader((string) $this->argument('dir'));
        $source = (string) $this->option('source');
        $map = DB::table('legacy_import_map')->where('source', $source)->get()->keyBy(fn ($r) => $r->entity.'|'.$r->legacy_id);
        $problems = 0;
        $rows = [];

        foreach ($reader->rows('wallet_balances') as $b) {
            $key = ($b['owner_type'] ?? '').':'.($b['owner_legacy_id'] ?? '');
            $m = $map[LegacyImporter::ENTITY_WALLET.'|'.$key] ?? null;
            $expected = StagingReader::money($b['balance'] ?? '', true) ?? '0.00';
            if (! $m) {
                $rows[] = [$key, $expected, '-', '-', 'NOT IMPORTED'];
                $problems++;

                continue;
            }
            $w = Wallet::withoutTenantScope()->find($m->new_id);
            $credits = (string) WalletLedgerEntry::query()->where('wallet_id', $m->new_id)->where('entry_type', 'credit')->sum('amount');
            $debits = (string) WalletLedgerEntry::query()->where('wallet_id', $m->new_id)->where('entry_type', 'debit')->sum('amount');
            $ledger = BigDecimal::of($credits ?: '0')->minus($debits ?: '0')->toScale(2);
            $balance = BigDecimal::of((string) ($w?->balance ?? '0'))->toScale(2);
            $ok = $ledger->isEqualTo($balance) && $balance->isEqualTo(BigDecimal::of($expected));
            $status = $ok ? 'ok' : (! $ledger->isEqualTo($balance) ? 'LEDGER != BALANCE' : 'DIFFERS FROM OLD PORTAL');
            if (! $ok) {
                $problems++;
            }
            $rows[] = [$key, $expected, (string) $balance, (string) $ledger, $status];
        }
        $this->table(['Wallet', 'Old portal', 'Wallet here', 'Ledger sum', 'Status'], $rows);

        // Bookings per agent / customer: count and total.
        $want = [];
        foreach ($reader->rows('bookings') as $r) {
            $owner = ($r['agent_legacy_id'] ?? '') !== '' ? 'agent:'.$r['agent_legacy_id'] : (($r['customer_legacy_id'] ?? '') !== '' ? 'customer:'.$r['customer_legacy_id'] : 'guest');
            $want[$owner]['n'] = ($want[$owner]['n'] ?? 0) + 1;
            $want[$owner]['sum'] = BigDecimal::of($want[$owner]['sum'] ?? '0')->plus(StagingReader::money($r['total_amount'] ?? '') ?? '0');
            $want[$owner]['ids'][] = $r['legacy_id'] ?? '';
        }
        $brows = [];
        foreach ($want as $owner => $w) {
            $ids = collect($w['ids'])->map(fn ($id) => $map[LegacyImporter::ENTITY_BOOKING.'|'.$id]->new_id ?? null)->filter();
            $have = Booking::withoutTenantScope()->withTrashed()->whereIn('id', $ids)->where('imported_from', $source);
            $n = (clone $have)->count();
            $sum = BigDecimal::of((string) ((clone $have)->sum('total_amount') ?: '0'))->toScale(2);
            $ok = $n === $w['n'] && $sum->isEqualTo($w['sum']->toScale(2));
            if (! $ok) {
                $problems++;
            }
            $brows[] = [$owner, $w['n'], $n, (string) $w['sum']->toScale(2), (string) $sum, $ok ? 'ok' : 'DIFFERENT'];
        }
        $this->table(['Bookings of', 'Old count', 'Here', 'Old total', 'Here total', 'Status'], $brows);

        if ($path = $this->option('csv')) {
            $fh = fopen($path, 'w');
            fputcsv($fh, ['kind', 'owner', 'old', 'here', 'extra', 'status'], ',', '"', '\\');
            foreach ($rows as $r) {
                fputcsv($fh, ['wallet', $r[0], $r[1], $r[2], $r[3], $r[4]], ',', '"', '\\');
            }
            foreach ($brows as $r) {
                fputcsv($fh, ['bookings', $r[0], $r[1].' / '.$r[3], $r[2].' / '.$r[4], '', $r[5]], ',', '"', '\\');
            }
            fclose($fh);
        }

        if ($problems) {
            $this->error("{$problems} difference(s) found.");

            return self::FAILURE;
        }
        $this->info('Everything matches the old portal export.');

        return self::SUCCESS;
    }
}
