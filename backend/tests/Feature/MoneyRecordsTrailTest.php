<?php

namespace Tests\Feature;

use App\Domains\Audit\Models\AuditLog;
use App\Domains\Audit\Services\BookingMoneyTrail;
use App\Domains\Booking\Models\Booking;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** Audit ACC-20 (30 Dec 2026): booking money changes are written down; money records can't be edited. */
class MoneyRecordsTrailTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    private function booking(): array
    {
        $master = $this->createMasterTenant();
        $staff = $this->createUserForTenant($master, User::ROLE_STAFF);
        $b = Booking::create([
            'tenant_id' => $master->id, 'created_by_user_id' => $staff->id, 'module' => Booking::MODULE_FLIGHT, 'supplier_code' => 'MOCKAIR',
            'status' => Booking::STATUS_HELD, 'passenger_count' => 1, 'currency' => 'INR', 'gross_amount' => '1000.00', 'supplier_net_amount' => '900.00', 'markup_amount' => '100.00',
            'travel_date_start' => now()->addDays(10)->toDateString(),
        ]);

        return [$b, $staff];
    }

    public function test_a_money_change_on_a_booking_is_written_down_with_who_old_and_new(): void
    {
        [$b, $staff] = $this->booking();
        Sanctum::actingAs($staff, ['*']);

        $b->update(['discount_amount' => '50.00', 'metadata' => ['customer_markup' => '200.00', 'note' => 'x']]);

        $row = AuditLog::query()->where('subject_type', 'Booking')->where('subject_id', $b->id)->where('action', 'money_changed')->latest('id')->first();
        $this->assertNotNull($row);
        $this->assertSame($staff->id, $row->user_id);
        $this->assertEquals(50, (float) $row->changes['discount_amount'][1]);
        $this->assertEquals(0, (float) $row->changes['discount_amount'][0]);
        $this->assertSame([null, '200.00'], $row->changes['metadata.customer_markup']);
        $this->assertArrayNotHasKey('metadata.note', $row->changes);
    }

    public function test_quiet_saves_that_change_money_are_written_down_too(): void
    {
        [$b] = $this->booking();
        $b->metadata = ['pay_charge' => '59.83'];
        $b->total_amount = '1159.83';
        BookingMoneyTrail::saveQuietly($b);

        $row = AuditLog::query()->where('subject_id', $b->id)->where('action', 'money_changed')->latest('id')->first();
        $this->assertSame([null, '59.83'], $row->changes['metadata.pay_charge']);
    }

    public function test_a_change_that_touches_no_money_writes_nothing(): void
    {
        [$b] = $this->booking();
        $before = AuditLog::query()->where('action', 'money_changed')->count();
        $b->update(['contact_email' => 'new@example.com']);
        $this->assertSame($before, AuditLog::query()->where('action', 'money_changed')->count());
    }

    public function test_wallet_ledger_rows_cannot_be_changed_or_deleted(): void
    {
        $master = $this->createMasterTenant();
        $user = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        $entry = app(WalletService::class)->credit($this->walletFor($user), '1000.00', WalletLedgerEntry::REF_TOPUP);

        try {
            $entry->update(['amount' => '5000.00']);
            $this->fail('a ledger row was changed');
        } catch (LogicException) {
        }
        try {
            $entry->delete();
            $this->fail('a ledger row was deleted');
        } catch (LogicException) {
        }
        $this->assertSame('1000.00', (string) $entry->fresh()->amount);
    }
}
