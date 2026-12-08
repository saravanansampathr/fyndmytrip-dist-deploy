<?php

namespace App\Console\Commands;

use App\Domains\Booking\Models\Booking;
use App\Domains\LegacyImport\Services\LegacyImporter;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Undo one import batch (meant for demo, before go-live). Removes exactly
 * what that batch created: ledger entries, payments, bookings, users and
 * accounts, then recomputes the wallets from what is left. Refuses when
 * anything made on the new portal depends on those rows.
 */
class LegacyRollback extends Command
{
    protected $signature = 'legacy:rollback {batch : Batch id printed by legacy:import} {--force : Really delete (default: show what would go)}';

    protected $description = 'Undo one legacy:import batch';

    public function handle(): int
    {
        $batchId = (int) $this->argument('batch');
        $batch = DB::table('legacy_import_batches')->find($batchId);
        if (! $batch || $batch->status !== 'done') {
            $this->error('No completed import batch with that id.');

            return self::FAILURE;
        }
        if (DB::table('legacy_import_batches')->where('source', $batch->source)->where('status', 'done')->where('id', '>', $batchId)->exists()) {
            $this->error('A later import batch exists for this source; roll that one back first.');

            return self::FAILURE;
        }
        $rows = DB::table('legacy_import_map')->where('batch_id', $batchId)->where('created_new', true)->get()->groupBy('entity');
        $ids = fn (string $e) => ($rows[$e] ?? collect())->pluck('new_id')->filter()->map(fn ($v) => (int) $v)->values()->all();

        $ledger = $ids(LegacyImporter::ENTITY_LEDGER);
        $payments = $ids(LegacyImporter::ENTITY_PAYMENT);
        $bookings = $ids(LegacyImporter::ENTITY_BOOKING);
        $users = $ids(LegacyImporter::ENTITY_USER);
        $tenants = $ids(LegacyImporter::ENTITY_TENANT);
        $activity = $ids(LegacyImporter::ENTITY_ACTIVITY);

        // Anything new-portal that hangs on these rows blocks the rollback.
        $blockers = [];
        $liveBookings = Booking::withoutTenantScope()->withTrashed()->whereNull('imported_from')
            ->where(fn ($q) => $q->whereIn('created_by_user_id', $users ?: [0])->orWhereIn('tenant_id', $tenants ?: [0]))->count();
        if ($liveBookings) {
            $blockers[] = "{$liveBookings} booking(s) made on the new portal by imported accounts";
        }
        $walletIds = Wallet::withoutTenantScope()->where(fn ($q) => $q->where(fn ($w) => $w->where('owner_type', Wallet::OWNER_USER)->whereIn('owner_id', $users ?: [0]))
            ->orWhere(fn ($w) => $w->where('owner_type', Wallet::OWNER_TENANT)->whereIn('owner_id', $tenants ?: [0])))->pluck('id');
        $allImportedLedger = DB::table('legacy_import_map')->where('entity', LegacyImporter::ENTITY_LEDGER)->pluck('new_id');
        $liveLedger = DB::table('wallet_ledger_entries')->whereIn('wallet_id', $walletIds->all() ?: [0])->whereNotIn('id', $allImportedLedger->all() ?: [0])->count();
        if ($liveLedger) {
            $blockers[] = "{$liveLedger} wallet entr(y/ies) made on the new portal for imported accounts";
        }

        $this->table(['What', 'Rows'], [
            ['wallet entries', count($ledger)], ['payments', count($payments)], ['bookings', count($bookings)],
            ['logins (users)', count($users)], ['agent accounts', count($tenants)], ['activity rows', count($activity)],
        ]);
        if ($blockers) {
            $this->error('Cannot roll back: '.implode('; ', $blockers).'.');

            return self::FAILURE;
        }
        if (! $this->option('force')) {
            $this->info('Nothing deleted. Add --force to roll this batch back.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($ledger, $payments, $bookings, $users, $tenants, $activity, $batchId) {
            $touched = DB::table('wallet_ledger_entries')->whereIn('id', $ledger ?: [0])->distinct()->pluck('wallet_id');
            DB::table('refund_transactions')->whereIn('wallet_ledger_entry_id', $ledger ?: [0])->update(['wallet_ledger_entry_id' => null]);
            DB::table('wallet_ledger_entries')->whereIn('id', $ledger ?: [0])->delete();
            DB::table('payment_transactions')->whereIn('id', $payments ?: [0])->delete();
            Booking::withoutTenantScope()->withTrashed()->whereIn('id', $bookings ?: [0])->get()->each(fn ($b) => $b->forceDelete());
            DB::table('admin_audit_logs')->whereIn('id', $activity ?: [0])->delete();
            foreach (Wallet::withoutTenantScope()->whereIn('id', $touched)->get() as $w) {
                app(WalletService::class)->reconcileBalance($w);
            }
            Wallet::withoutTenantScope()->where('owner_type', Wallet::OWNER_USER)->whereIn('owner_id', $users ?: [0])->delete();
            Wallet::withoutTenantScope()->where('owner_type', Wallet::OWNER_TENANT)->whereIn('owner_id', $tenants ?: [0])->delete();
            User::withTrashed()->whereIn('id', $users ?: [0])->get()->each(function ($u) {
                $u->tokens()->delete();
                $u->forceDelete();
            });
            // Children first (sub-agents before their parents).
            Tenant::withTrashed()->whereIn('id', $tenants ?: [0])->orderByDesc('id')->get()->each(fn ($t) => $t->forceDelete());
            DB::table('legacy_import_map')->where('batch_id', $batchId)->delete();
            DB::table('legacy_import_batches')->where('id', $batchId)->update(['status' => 'rolled_back', 'updated_at' => now()]);
        });
        $this->info("Batch #{$batchId} rolled back.");

        return self::SUCCESS;
    }
}
