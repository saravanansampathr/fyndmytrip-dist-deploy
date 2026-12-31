<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingPassenger;
use App\Domains\Booking\Models\RefundTransaction;
use App\Domains\Payments\Models\OfflinePaymentRequest;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Profile history (owner's ask, 29 Dec 2026): every agent, traveller, API
 * user and white-label account shows its whole story end to end: bookings,
 * payments, wallet debits and credits, credit, refunds, cancellations,
 * deposits and commission. Never supplier cost or our margin.
 */
class ProfileHistoryTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
    }

    /** @return array{0: Tenant, 1: User, 2: Booking, 3: Booking} */
    protected function story(string $type = Tenant::TYPE_AGENT, string $role = User::ROLE_AGENT): array
    {
        $account = $this->createChildTenant($this->master, $type, ['name' => 'Sky Travels']);
        $login = $this->createUserForTenant($account, $role);
        $wallet = Wallet::withoutTenantScope()->create(['tenant_id' => $account->id, 'owner_type' => Wallet::OWNER_USER, 'owner_id' => $login->id, 'balance' => '0.00', 'credit_limit' => '10000.00']);
        $ws = app(WalletService::class);
        $ws->credit($wallet, '20000.00', WalletLedgerEntry::REF_OFFLINE_PAYMENT, null, 'Bank transfer approved');
        OfflinePaymentRequest::withoutTenantScope()->create(['tenant_id' => $account->id, 'wallet_id' => $wallet->id, 'requested_by_user_id' => $login->id,
            'payment_mode' => 'neft', 'amount' => '20000.00', 'transaction_date' => now()->toDateString(), 'transaction_ref_number' => 'UTR1', 'status' => 'approved']);

        $make = function (string $status) use ($account, $login) {
            $b = Booking::withoutTenantScope()->create([
                'tenant_id' => $account->id, 'channel' => Booking::CHANNEL_AGENT, 'created_by_user_id' => $login->id, 'module' => Booking::MODULE_FLIGHT,
                'supplier_code' => 'MOCKAIR', 'supplier_booking_ref' => 'MOCK-'.uniqid(), 'status' => Booking::STATUS_HELD,
                'supplier_net_amount' => '4500.00', 'markup_amount' => '500.00', 'gross_amount' => '5000.00', 'total_amount' => '5000.00',
                'passenger_count' => 1, 'currency' => 'INR', 'travel_date_start' => now()->addDays(10)->toDateString(),
            ]);
            $b->update(['status' => $status]);
            BookingPassenger::create(['booking_id' => $b->id, 'first_name' => 'Asha', 'last_name' => 'Rao', 'name' => 'Asha Rao', 'passenger_type' => 'adult', 'dob' => '1990-04-02']);

            return $b;
        };
        $ticketed = $make(Booking::STATUS_TICKETED);
        $cancelled = $make(Booking::STATUS_TICKETED);
        foreach ([$ticketed, $cancelled] as $b) {
            $ws->debit($wallet, '5000.00', WalletLedgerEntry::REF_BOOKING_PAYMENT, $b->id, 'Booking paid');
            PaymentTransaction::withoutTenantScope()->create(['booking_id' => $b->id, 'tenant_id' => $account->id, 'gateway' => 'wallet', 'gateway_txn_id' => 'W'.$b->id,
                'amount' => '5000.00', 'currency' => 'INR', 'status' => 'success', 'method' => 'wallet']);
        }
        $cancelled->statusHistory()->create(['from_status' => 'ticketed', 'to_status' => 'cancelled', 'changed_by' => $login->id, 'reason' => 'Plans changed']);
        $cancelled->update(['status' => Booking::STATUS_REFUNDED]);
        RefundTransaction::query()->create(['booking_id' => $cancelled->id, 'method' => 'wallet', 'status' => 'completed', 'previous_booking_status' => 'cancelled', 'requested_amount' => '4500.00', 'currency' => 'INR', 'initiated_by_user_id' => $login->id, 'completed_at' => now()]);
        $ws->credit($wallet, '4500.00', WalletLedgerEntry::REF_REFUND, $cancelled->id, 'Refund');

        return [$account, $login, $ticketed, $cancelled];
    }

    public function test_account_history_has_every_section_end_to_end(): void
    {
        [$account, , $ticketed, $cancelled] = $this->story();
        Sanctum::actingAs($this->admin);
        $url = "/api/admin/profiles/accounts/{$account->id}/history";

        $s = $this->getJson($url)->assertOk()->json('data.summary');
        $this->assertSame(2, $s['bookings']);
        $this->assertSame(1, $s['cancelled']);
        $this->assertEquals(10000, $s['paid_online']);
        $this->assertEquals(4500, $s['refunded']);
        $this->assertEquals(24500, $s['wallet']['credits']);
        $this->assertEquals(10000, $s['wallet']['debits']);
        $this->assertEquals(14500, $s['wallet']['balance']);
        $this->assertEquals(20000, $s['deposits']['approved']);

        $rows = $this->getJson("{$url}?section=bookings")->assertOk()->json('data.rows');
        $this->assertSame([$cancelled->id, $ticketed->id], array_column($rows, 'id'));
        $this->assertEquals(4500, $rows[0]['refunded']);
        $this->assertArrayNotHasKey('supplier_net_amount', $rows[0]);
        $this->assertArrayNotHasKey('markup_amount', $rows[0]);

        $this->assertCount(4, $this->getJson("{$url}?section=ledger")->json('data.rows'));
        $this->assertCount(2, $this->getJson("{$url}?section=payments")->json('data.rows'));
        $this->assertSame('Plans changed', $this->getJson("{$url}?section=cancellations")->json('data.rows.0.reason'));
        $this->assertEquals(4500, $this->getJson("{$url}?section=refunds")->json('data.rows.0.amount'));
        $this->assertSame('UTR1', $this->getJson("{$url}?section=deposits")->json('data.rows.0.reference'));
        $this->getJson("{$url}?section=commission")->assertOk();
        $this->getJson("{$url}?section=nope")->assertStatus(422);
    }

    public function test_login_and_traveller_and_api_partner_history(): void
    {
        [$account, $login, $ticketed] = $this->story(Tenant::TYPE_API_PARTNER, User::ROLE_API_USER);
        Sanctum::actingAs($this->admin);

        $this->getJson("/api/admin/profiles/users/{$login->id}/history?section=summary")->assertOk()->assertJsonPath('data.summary.bookings', 2);
        $this->getJson("/api/admin/profiles/accounts/{$account->id}/history?section=api_keys")->assertOk();

        $pax = BookingPassenger::query()->where('booking_id', $ticketed->id)->first();
        $this->assertCount(2, $this->getJson("/api/admin/profiles/travellers/{$pax->id}/history?section=bookings")->json('data.rows'),
            'the same traveller (name and date of birth) on both trips');
    }

    public function test_date_range_and_partner_cannot_open_another_account(): void
    {
        [$account] = $this->story();
        Sanctum::actingAs($this->admin);
        $this->getJson("/api/admin/profiles/accounts/{$account->id}/history?section=summary&from=2020-01-01&to=2020-01-31")
            ->assertOk()->assertJsonPath('data.summary.bookings', 0);

        $other = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL);
        Sanctum::actingAs($this->createUserForTenant($other, User::ROLE_PARTNER_ADMIN));
        $this->getJson("/api/admin/profiles/accounts/{$account->id}/history")->assertForbidden();
    }
}
