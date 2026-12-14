<?php

namespace Tests\Feature;

use App\Domains\Coupons\Exceptions\InvalidCouponException;
use App\Domains\Coupons\Models\Coupon;
use App\Domains\Coupons\Services\CouponService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Coupons are for B2C customers only (Saravanan, 2026-12-08): no business
 * account (agent, sub-agent, partner admin/staff, API user, our staff) may
 * apply or redeem one.
 */
class CouponAudienceTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private function coupon(): Coupon
    {
        return Coupon::query()->create([
            'tenant_id' => null,
            'code' => 'RETAIL10',
            'discount_type' => Coupon::DISCOUNT_PERCENTAGE,
            'value' => '10.00',
            'min_booking_amount' => '0.00',
            'applicable_modules' => ['flight', 'hotel', 'holiday'],
            'max_uses_total' => null,
            'max_uses_per_user' => 5,
            'valid_from' => now()->subDay(),
            'valid_to' => now()->addMonth(),
            'is_stackable_with_wallet' => true,
            'status' => Coupon::STATUS_ACTIVE,
        ]);
    }

    public function test_customers_can_use_a_coupon(): void
    {
        $master = $this->createMasterTenant();
        $this->coupon();
        $customer = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($customer);

        $this->postJson('/api/coupons/validate', ['code' => 'RETAIL10', 'module' => 'flight', 'booking_amount' => 1000])
            ->assertOk()->assertJson(['valid' => true, 'discount_amount' => '100.00']);
    }

    public function test_business_accounts_can_never_use_a_coupon(): void
    {
        $master = $this->createMasterTenant();
        $this->coupon();
        $wl = $this->createChildTenant($master, 'white_label');
        $agentTenant = $this->createChildTenant($master, 'agent');
        $subTenant = $this->createChildTenant($agentTenant, 'sub_agent');
        $apiTenant = $this->createChildTenant($master, 'api_partner');

        $users = [
            $this->createUserForTenant($agentTenant, User::ROLE_AGENT),
            $this->createUserForTenant($subTenant, User::ROLE_SUB_AGENT),
            $this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN),
            $this->createUserForTenant($wl, User::ROLE_STAFF_USER),
            $this->createUserForTenant($apiTenant, User::ROLE_API_USER),
            $this->createUserForTenant($master, User::ROLE_STAFF),
            $this->createUserForTenant($master, User::ROLE_SUPER_ADMIN),
        ];

        foreach ($users as $u) {
            Sanctum::actingAs($u);
            $this->postJson('/api/coupons/validate', ['code' => 'RETAIL10', 'module' => 'flight', 'booking_amount' => 1000])
                ->assertStatus(422)->assertJson(['valid' => false]);

            try {
                app(CouponService::class)->validate('RETAIL10', $u->tenant, $u, 'flight', '1000');
                $this->fail("{$u->role} was allowed a coupon");
            } catch (InvalidCouponException $e) {
                $this->assertStringContainsString('customer bookings only', $e->getMessage());
            }
        }
    }
}
