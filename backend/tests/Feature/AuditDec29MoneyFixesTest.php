<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Commission\Models\CommissionRule;
use App\Domains\Commission\Services\CommissionService;
use App\Domains\Inventory\Models\HotelInventoryItem;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Payments\Services\OfflinePaymentService;
use App\Domains\PaymentOffers\Models\PaymentOffer;
use App\Domains\PaymentOffers\Services\PaymentOfferService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Http\Resources\BookingResource;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Money fixes from the full audit of 29 Dec 2026 (report: Dec 29 audit).
 * Each test is named after the finding it closes.
 */
class AuditDec29MoneyFixesTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    protected function paidBooking(Tenant $t, User $u, array $attrs, string $paid): Booking
    {
        $b = Booking::create(array_merge([
            'tenant_id' => $t->id, 'created_by_user_id' => $u->id, 'module' => Booking::MODULE_FLIGHT,
            'supplier_code' => 'MOCKAIR', 'status' => Booking::STATUS_HELD, 'passenger_count' => 1, 'currency' => 'INR',
            'travel_date_start' => now()->addDays(10)->toDateString(),
        ], $attrs));
        $b->total_amount = $b->recalculateTotal();
        $b->saveQuietly();
        $w = $this->walletFor($u);
        app(WalletService::class)->credit($w, $paid, WalletLedgerEntry::REF_TOPUP);
        app(WalletService::class)->debit($w, $paid, WalletLedgerEntry::REF_BOOKING_PAYMENT, $b->id, 'test payment');
        $b->update(['status' => Booking::STATUS_TICKETED]);

        return $b->fresh();
    }

    public function test_sec1_customer_cannot_book_inventory_without_paying(): void
    {
        $master = $this->createMasterTenant();
        $item = HotelInventoryItem::create([
            'tenant_id' => $master->id, 'title' => 'Test Hotel', 'city' => 'Chennai', 'hotel_name' => 'Test Hotel',
            'check_in_date' => now()->addDays(10)->toDateString(), 'check_out_date' => now()->addDays(12)->toDateString(),
            'room_type' => 'Deluxe', 'capacity' => 5, 'net_price' => '5000.00', 'currency' => 'INR', 'status' => 'active',
        ]);
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_CUSTOMER), ['*']);

        $this->postJson("/api/inventory/hotels/{$item->id}/bookings", ['guests' => [['name' => 'Guest']]])->assertForbidden();
        $this->assertSame(0, Booking::withoutTenantScope()->count());
    }

    public function test_sec2_acc1_coupon_cannot_be_removed_after_payment(): void
    {
        $m = $this->createMasterTenant();
        $c = $this->createUserForTenant($m, User::ROLE_CUSTOMER);
        $b = $this->paidBooking($m, $c, ['gross_amount' => '10000.00', 'supplier_net_amount' => '9000.00', 'markup_amount' => '1000.00',
            'coupon_code' => 'SAVE1000', 'discount_amount' => '1000.00'], '9000.00');
        Sanctum::actingAs($c, ['*']);

        $this->deleteJson("/api/flights/bookings/{$b->id}/coupon")->assertStatus(409);
        $this->assertSame('9000.00', (string) $b->fresh()->total_amount);
    }

    public function test_acc2_paid_visa_is_not_refunded_online(): void
    {
        $m = $this->createMasterTenant();
        $c = $this->createUserForTenant($m, User::ROLE_CUSTOMER);
        $b = $this->paidBooking($m, $c, ['module' => Booking::MODULE_VISA, 'gross_amount' => '13855.00',
            'supplier_net_amount' => '12000.00', 'markup_amount' => '1855.00'], '13855.00');
        $b->update(['status' => Booking::STATUS_CONFIRMED]);
        Sanctum::actingAs($c, ['*']);

        $q = $this->getJson("/api/my-bookings/{$b->id}/cancellation-quote")->assertOk()->json('data');
        $this->assertFalse($q['cancellable']);
        $this->assertSame('0.00', $q['refund_amount']);
        $this->assertStringContainsString('non-refundable', $q['reason']);
    }

    public function test_acc5_non_refundable_fare_is_not_refunded_online(): void
    {
        $m = $this->createMasterTenant();
        $c = $this->createUserForTenant($m, User::ROLE_CUSTOMER);
        $b = $this->paidBooking($m, $c, ['gross_amount' => '10000.00', 'supplier_net_amount' => '9500.00', 'markup_amount' => '500.00'], '10000.00');
        $b->segments()->create(['sequence' => 1, 'origin' => 'MAA', 'destination' => 'DEL', 'departure_at' => now()->addDays(10),
            'arrival_at' => now()->addDays(10)->addHours(3), 'raw_supplier_payload' => ['is_refundable' => false]]);
        Sanctum::actingAs($c, ['*']);

        $q = $this->getJson("/api/my-bookings/{$b->id}/cancellation-quote")->assertOk()->json('data');
        $this->assertSame('0.00', $q['refund_amount']);
        $this->assertStringContainsString('Non-refundable', $q['band_label']);
    }

    public function test_acc3_payment_offer_cashback_capped_once_and_kept_back_on_cancel(): void
    {
        $m = $this->createMasterTenant();
        $c = $this->createUserForTenant($m, User::ROLE_CUSTOMER);
        // Margin 1,000, coupon 500: 500 of room left for cashback.
        $b = $this->paidBooking($m, $c, ['gross_amount' => '11000.00', 'supplier_net_amount' => '10000.00', 'markup_amount' => '1000.00',
            'coupon_code' => 'X', 'discount_amount' => '500.00'], '10500.00');
        PaymentTransaction::query()->create(['booking_id' => $b->id, 'tenant_id' => $m->id, 'gateway' => 'razorpay',
            'gateway_txn_id' => 'T1', 'amount' => '10500.00', 'currency' => 'INR', 'status' => 'success', 'method' => 'credit_card']);
        foreach ([1, 2] as $i) {
            PaymentOffer::query()->create(['title' => "Card offer {$i}", 'kind' => 'cashback', 'payment_method' => 'any',
                'value_type' => 'percentage', 'value' => 10, 'max_reward' => 1000, 'min_amount' => 0, 'audience' => 'all', 'status' => 'active', 'priority' => $i]);
        }

        app(PaymentOfferService::class)->creditCashback($b, $c);

        $credited = (float) WalletLedgerEntry::query()->where('reference_type', WalletLedgerEntry::REF_CASHBACK)->where('reference_id', $b->id)->sum('amount');
        $this->assertEqualsWithDelta(500.0, $credited, 0.001, 'One offer only, capped at the 500 of margin left');

        Sanctum::actingAs($c, ['*']);
        $q = $this->getJson("/api/my-bookings/{$b->id}/cancellation-quote")->assertOk()->json('data');
        $this->assertSame('500.00', $q['cashback_deducted']);
    }

    public function test_acc4_commission_never_takes_booking_below_cost(): void
    {
        $m = $this->createMasterTenant();
        $agent = $this->createChildTenant($m, Tenant::TYPE_AGENT);
        $u = $this->createUserForTenant($agent, User::ROLE_AGENT);
        $b = Booking::create(['tenant_id' => $agent->id, 'created_by_user_id' => $u->id, 'module' => Booking::MODULE_FLIGHT,
            'supplier_code' => 'MOCKAIR', 'gross_amount' => '10500.00', 'supplier_net_amount' => '10000.00', 'markup_amount' => '500.00',
            'discount_amount' => '500.00', 'status' => Booking::STATUS_HELD, 'travel_date_start' => now()->addDays(10)->toDateString()]);
        $rule = new CommissionRule(['rule_type' => CommissionRule::TYPE_PERCENTAGE]);
        $rule->config = ['percentage' => '5'];

        $this->assertSame('0.00', app(CommissionService::class)->computeAmount($rule, $b));
    }

    public function test_acc6_agent_can_spend_credit_limit_at_checkout(): void
    {
        $m = $this->createMasterTenant();
        $agent = $this->createChildTenant($m, Tenant::TYPE_AGENT);
        $u = $this->createUserForTenant($agent, User::ROLE_AGENT);
        $w = $this->walletFor($u);
        $w->update(['credit_limit' => '50000.00']);
        $this->assertSame('50000.00', $w->fresh()->availableToSpend());
        $b = Booking::create(['tenant_id' => $agent->id, 'created_by_user_id' => $u->id, 'module' => Booking::MODULE_FLIGHT,
            'supplier_code' => 'MOCKAIR', 'supplier_booking_ref' => 'MOCK-HOLD-1', 'gross_amount' => '10500.00', 'supplier_net_amount' => '10000.00', 'markup_amount' => '500.00',
            'status' => Booking::STATUS_HELD, 'travel_date_start' => now()->addDays(10)->toDateString()]);
        $b->total_amount = $b->recalculateTotal();
        $b->saveQuietly();
        Sanctum::actingAs($u, ['*']);

        $r = $this->postJson("/api/flights/bookings/{$b->id}/confirm", ['wallet_amount' => (string) $b->total_amount]);
        $this->assertNotSame(402, $r->status(), (string) $r->getContent());
        $this->assertStringNotContainsString('exceeds your available balance', (string) $r->getContent());
    }

    public function test_sec5_acc8_staff_and_agents_do_not_see_supplier_cost(): void
    {
        $m = $this->createMasterTenant();
        $staff = $this->createUserForTenant($m, User::ROLE_STAFF);
        $boss = $this->createUserForTenant($m, User::ROLE_SUPER_ADMIN);
        $agentUser = $this->createUserForTenant($this->createChildTenant($m, Tenant::TYPE_AGENT), User::ROLE_AGENT);
        $as = function (User $u) {
            $r = Request::create('/');
            $r->setUserResolver(fn () => $u);

            return $r;
        };

        $this->assertFalse(BookingResource::canSeeBookingMargin($as($staff)));
        $this->assertFalse(BookingResource::canSeeBookingMargin($as($agentUser)));
        $this->assertTrue(BookingResource::canSeeBookingMargin($as($boss)));
        $this->assertFalse(BookingResource::canSeeMargin($as($agentUser)), 'agents never see catalogue cost');
    }

    public function test_sec6_same_bank_reference_cannot_be_sent_twice(): void
    {
        $m = $this->createMasterTenant();
        $agent = $this->createChildTenant($m, Tenant::TYPE_AGENT);
        $u = $this->createUserForTenant($agent, User::ROLE_AGENT);
        $w = $this->walletFor($u);
        $svc = app(OfflinePaymentService::class);
        $data = ['payment_mode' => 'neft', 'amount' => '25000.00', 'transaction_date' => now()->toDateString(), 'transaction_ref_number' => 'UTR 1234 5678'];

        $svc->submit($u, $w, $data);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $svc->submit($u, $w, ['transaction_ref_number' => 'utr12345678'] + $data);
    }
}
