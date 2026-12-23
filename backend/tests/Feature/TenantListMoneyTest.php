<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** Tenants list: wallet, credit and bookings for each account (Dec 23 2026). */
class TenantListMoneyTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private function booking(Tenant $tenant, User $user, string $status, string $total, $at): void
    {
        $b = Booking::withoutTenantScope()->create([
            'tenant_id' => $tenant->id, 'channel' => Booking::CHANNEL_AGENT, 'created_by_user_id' => $user->id, 'module' => Booking::MODULE_FLIGHT,
            'supplier_code' => 'MOCKAIR', 'supplier_booking_ref' => 'MOCK-'.uniqid(), 'status' => $status,
            'supplier_net_amount' => $total, 'markup_amount' => '0.00', 'gross_amount' => $total, 'total_amount' => $total,
            'passenger_count' => 1, 'currency' => 'INR', 'travel_date_start' => now()->addDays(10)->toDateString(),
            'contact_email' => 'traveller@example.test', 'contact_phone' => '9000000000',
        ]);
        Booking::withoutTenantScope()->whereKey($b->id)->update(['created_at' => $at]);
    }

    public function test_each_account_shows_its_wallet_credit_and_bookings(): void
    {
        $master = $this->createMasterTenant();
        $agent = $this->createChildTenant($master, Tenant::TYPE_AGENT, ['name' => 'Abu Travels']);
        $quiet = $this->createChildTenant($master, Tenant::TYPE_AGENT, ['name' => 'Zed Tours']);
        $a1 = $this->createUserForTenant($agent, User::ROLE_AGENT);
        $a2 = $this->createUserForTenant($agent, User::ROLE_AGENT);
        Wallet::withoutTenantScope()->create(['tenant_id' => $agent->id, 'owner_type' => Wallet::OWNER_USER, 'owner_id' => $a1->id, 'balance' => '12000.00']);
        Wallet::withoutTenantScope()->create(['tenant_id' => $agent->id, 'owner_type' => Wallet::OWNER_USER, 'owner_id' => $a2->id, 'balance' => '-3000.00', 'credit_limit' => '10000.00', 'credit_next_due_at' => now()->subDays(2)->toDateString()]);
        // The commission wallet is not the agent's money.
        Wallet::withoutTenantScope()->create(['tenant_id' => $agent->id, 'owner_type' => Wallet::OWNER_TENANT, 'owner_id' => $agent->id, 'balance' => '999.00']);
        $this->booking($agent, $a1, Booking::STATUS_TICKETED, '5000.00', now()->startOfMonth()->addHour());
        $this->booking($agent, $a1, Booking::STATUS_CONFIRMED, '2500.00', now());
        $this->booking($agent, $a1, Booking::STATUS_CANCELLED, '1000.00', now());
        $this->booking($agent, $a1, Booking::STATUS_FAILED, '700.00', now());
        $this->booking($agent, $a1, Booking::STATUS_TICKETED, '4000.00', now()->subMonths(2));

        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_SUPER_ADMIN), ['*']);
        $rows = collect($this->getJson("/api/tenants?parent_id={$master->id}")->assertOk()->json('data'))->keyBy('name');

        $s = $rows['Abu Travels']['stats'];
        $this->assertEquals(9000, $s['balance']);
        $this->assertEquals(10000, $s['credit_limit']);
        $this->assertEquals(3000, $s['credit_used']);
        $this->assertSame(now()->subDays(2)->toDateString(), $s['credit_due_at']);
        $this->assertSame(4, $s['bookings']);          // failed is not a booking
        $this->assertSame(3, $s['bookings_month']);
        $this->assertEquals(7500, $s['sales_month']);  // ticketed + confirmed this month
        $this->assertNotNull($s['last_booking_at']);

        $z = $rows['Zed Tours']['stats'];
        $this->assertEquals([0, 0, 0, null, 0, 0, 0, null], array_values($z));
        $this->assertArrayNotHasKey('stats', $this->getJson("/api/tenants/{$agent->id}")->json('data'));
    }
}
