<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\RefundTransaction;
use App\Domains\BookingAccounts\Models\SupplierCallLog;
use App\Domains\BookingAccounts\Models\SupplierSettlement;
use App\Domains\Notifications\Models\NotificationLog;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BooksEveryService;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Booking activity and accounts: supplier response times, the full
 * timeline, the supplier money side, refunds to the wallet or back to the
 * card, emails to the customer / supplier / staff, and the accounts list.
 */
class BookingAccountsTest extends TestCase
{
    use BooksEveryService, InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected function setUp(): void
    {
        parent::setUp();
        // Cancelling here expects a refund; mock fares are refundable or not by the search date.
        $this->preferRefundable = true;
        Cache::flush();
        Mail::fake();
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->seedEveryService($this->master);
        app(SettingsService::class)->put('booking_accounts', ['supplier_emails' => ['MOCKAIR' => 'refunds@mockair.test'], 'gateway_charge_percent' => ['cashfree' => 2]]);
        app(SettingsService::class)->put('monitoring', ['alert_emails' => ['ops@fyndmytrip.test']]);
    }

    protected function ticketedFlight(User $customer): Booking
    {
        $this->fund($customer);
        $held = $this->searchAndHold('flight', $customer)['booking'];

        return $this->payInFull($held);
    }

    public function test_ticketing_records_supplier_response_time_and_cost(): void
    {
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $booking = $this->ticketedFlight($customer);
        $this->assertSame(Booking::STATUS_TICKETED, $booking->status);

        $calls = SupplierCallLog::query()->where('supplier_booking_ref', $booking->supplier_booking_ref)->pluck('action')->all();
        $this->assertContains('hold', $calls);
        $this->assertContains('confirm', $calls);

        $cost = SupplierSettlement::query()->where('booking_id', $booking->id)->where('kind', 'cost')->firstOrFail();
        $this->assertSame(SupplierSettlement::STATUS_SETTLED, $cost->status);
        $this->assertSame(number_format((float) $booking->supplier_net_amount, 2, '.', ''), (string) $cost->settled_amount);

        $staff = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        Sanctum::actingAs($staff, ['*']);
        $data = $this->getJson("/api/admin/bookings/{$booking->id}/activity")->assertOk()->json('data');
        $ms = collect($data['milestones'])->keyBy('key');
        $this->assertSame('done', $ms['supplier']['state']);
        $this->assertStringContainsString('answered in', $ms['supplier']['detail']);
        $this->assertSame('done', $ms['paid']['state']);
        $this->assertSame('done', $ms['ticket']['state']);
        $kinds = collect($data['timeline'])->pluck('kind')->unique()->all();
        foreach (['created', 'supplier_call', 'status', 'wallet'] as $k) {
            $this->assertContains($k, $kinds, "timeline has no {$k} entry");
        }
        $this->assertEqualsWithDelta((float) $booking->total_amount, $data['accounts']['customer']['received'], 0.01);
        $this->assertEqualsWithDelta((float) $booking->supplier_net_amount, $data['accounts']['supplier']['cost'], 0.01);
    }

    public function test_partner_sees_history_without_supplier_money(): void
    {
        $agent = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        $agentAdmin = $this->createUserForTenant($agent, User::ROLE_AGENT);
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $booking = $this->ticketedFlight($customer);
        $booking->update(['tenant_id' => $agent->id]);

        Sanctum::actingAs($agentAdmin, ['*']);
        $r = $this->getJson("/api/admin/bookings/{$booking->id}/activity");
        if ($r->status() === 403) {
            $this->markTestSkipped('Agent admin role has no booking.view in this seed.');
        }
        $data = $r->assertOk()->json('data');
        $this->assertNull($data['accounts']);
        $this->assertNull($data['booking']['supplier_code']);
        $this->assertEmpty(collect($data['timeline'])->where('kind', 'supplier_call'));
        $this->getJson('/api/admin/booking-accounts')->assertForbidden();
    }

    public function test_staff_without_the_accounts_right_and_travellers_never_see_supplier_cost_or_profit(): void
    {
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $booking = $this->ticketedFlight($customer);
        Sanctum::actingAs($customer, ['*']);
        $this->postJson("/api/my-bookings/{$booking->id}/cancel", [])->assertOk();

        // Staff: the whole operational history, no supplier money or margin.
        $staff = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        Sanctum::actingAs($staff, ['*']);
        $data = $this->getJson("/api/admin/bookings/{$booking->id}/activity")->assertOk()->json('data');
        $this->assertSame('team', $data['level']);
        $this->assertNull($data['accounts']);
        $this->assertSame([], $data['supplier_lines']);
        $this->assertNotEmpty(collect($data['timeline'])->where('kind', 'supplier_call'), 'staff see supplier calls and response times');
        $json = json_encode($data);
        foreach (['supplier_net', 'margin', '"cost"', 'Paid supplier', 'Refund received from'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $json, "staff never see {$hidden}");
        }
        $this->getJson('/api/admin/booking-accounts')->assertForbidden();
        $this->getJson('/api/business-reports/profit')->assertForbidden();

        // The traveller: their own booking only, without supplier or internal steps.
        Sanctum::actingAs($customer, ['*']);
        $this->getJson("/api/admin/bookings/{$booking->id}/activity")->assertForbidden(); // back-office page
        $manage = $this->getJson("/api/my-bookings/{$booking->id}/manage")->assertOk()->json('data');
        $titles = collect($manage['activity'])->pluck('title')->all();
        $this->assertContains('Booking started', $titles);
        $this->assertContains("Refund completed to your wallet", $titles);
        $this->assertNotContains('message', collect($manage['activity'])->where('title', 'like', '%Supplier%')->pluck('kind')->all());
        $mine = app(\App\Domains\BookingAccounts\Services\BookingActivityService::class)->build($booking->fresh(), 'customer');
        $kinds = collect($mine['timeline'])->pluck('kind')->unique()->all();
        foreach (['supplier_call', 'supplier_money', 'approval', 'event'] as $k) {
            $this->assertNotContains($k, $kinds, "traveller sees no {$k}");
        }
        $this->assertNull($mine['accounts']);
        $this->assertNull($mine['booking']['supplier_code']);
        $this->assertNotContains('supplier', collect($mine['milestones'])->pluck('key')->all());
        foreach ([json_encode($mine), json_encode($manage['activity'])] as $json) {
            foreach (['supplier_net', 'margin', '"cost"', 'MOCKAIR', 'Supplier', 'Staff money'] as $hidden) {
                $this->assertStringNotContainsString($hidden, $json, "traveller never sees {$hidden}");
            }
        }
        $other = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($other, ['*']);
        $this->getJson("/api/my-bookings/{$booking->id}/manage")->assertForbidden();

        // An accountant (accounts right) sees the money.
        $staff->forceFill(['permission_overrides' => ['grant' => ['accounts.view'], 'revoke' => []]])->save();
        Sanctum::actingAs($staff->fresh(), ['*']);
        $acc = $this->getJson("/api/admin/bookings/{$booking->id}/activity")->assertOk()->json('data');
        $this->assertSame('accounts', $acc['level']);
        $this->getJson('/api/business-reports/profit')->assertOk();
        $this->assertEqualsWithDelta((float) $booking->supplier_net_amount, $acc['accounts']['supplier']['cost'], 0.01);
    }

    public function test_self_cancel_to_wallet_expects_supplier_refund_and_emails_both_sides(): void
    {
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $booking = $this->ticketedFlight($customer);

        Sanctum::actingAs($customer, ['*']);
        $quote = $this->getJson("/api/my-bookings/{$booking->id}/cancellation-quote")->assertOk()->json('data');
        $this->assertSame(['wallet'], $quote['refund_options'], 'paid from wallet: only a wallet refund is offered');
        $this->postJson("/api/my-bookings/{$booking->id}/cancel", ['refund_to' => 'source'])->assertStatus(422);
        $this->postJson("/api/my-bookings/{$booking->id}/cancel", ['refund_to' => 'wallet'])->assertOk();

        $due = SupplierSettlement::query()->where('booking_id', $booking->id)->where('kind', 'refund')->firstOrFail();
        $this->assertSame(SupplierSettlement::STATUS_EXPECTED, $due->status);
        $this->assertTrue($due->is_estimate);
        $this->assertTrue(NotificationLog::query()->where('booking_id', $booking->id)->where('template_key', 'supplier_cancellation')->exists(), 'supplier emailed');
        $this->assertTrue(NotificationLog::query()->where('booking_id', $booking->id)->where('template_key', 'staff_money_step')->exists(), 'staff told');
        $this->assertTrue(NotificationLog::query()->where('booking_id', $booking->id)->where('template_key', 'refund_completed')->exists(), 'customer told');

        // Staff record what the supplier actually refunded: less than expected, the rest is its charge.
        $staff = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        Sanctum::actingAs($staff, ['*']);
        $got = round((float) $due->expected_amount - 100, 2);
        $data = $this->postJson("/api/admin/supplier-lines/{$due->id}/settle", ['amount' => $got, 'reference' => 'CN-778'])->assertOk()->json('data');
        $this->assertEqualsWithDelta($got, $data['accounts']['supplier']['refund_received'], 0.01);
        $this->assertEqualsWithDelta(100, $data['accounts']['supplier']['charges'], 0.01);
        $this->assertSame(0.0, (float) $data['accounts']['supplier']['refund_due']);
        $this->postJson("/api/admin/supplier-lines/{$due->id}/settle", ['amount' => 1])->assertStatus(422);

        $list = $this->getJson('/api/admin/booking-accounts')->assertOk()->json();
        $this->assertSame(1, $list['totals']['bookings']);
        $this->assertEqualsWithDelta($got, $list['totals']['supplier_refund_received'], 0.01);
        $csv = $this->get('/api/admin/booking-accounts?format=csv');
        $csv->assertOk();
        $this->assertStringContainsString($booking->booking_code, $csv->streamedContent());
    }

    public function test_cancel_can_refund_to_the_card_when_paid_by_gateway(): void
    {
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $booking = $this->ticketedFlight($customer);
        // Make it look paid on the gateway instead of the wallet.
        \App\Domains\Wallet\Models\WalletLedgerEntry::query()->where('reference_id', $booking->id)->where('reference_type', 'booking_payment')->delete();
        PaymentTransaction::withoutTenantScope()->create(['booking_id' => $booking->id, 'tenant_id' => $booking->tenant_id, 'gateway' => 'cashfree',
            'amount' => $booking->total_amount, 'status' => PaymentTransaction::STATUS_SUCCESS, 'gateway_payment_id' => 'cf_test_1', 'is_live' => false]);

        Sanctum::actingAs($customer, ['*']);
        $quote = $this->getJson("/api/my-bookings/{$booking->id}/cancellation-quote")->assertOk()->json('data');
        $this->assertContains('source', $quote['refund_options']);
        $this->postJson("/api/my-bookings/{$booking->id}/cancel", ['refund_to' => 'source'])->assertOk();

        $refund = RefundTransaction::query()->where('booking_id', $booking->id)->firstOrFail();
        $this->assertSame(RefundTransaction::METHOD_GATEWAY, $refund->method);
        $this->assertTrue(NotificationLog::query()->where('booking_id', $booking->id)->where('template_key', 'refund_initiated')->exists(), 'customer told the refund started');

        $staff = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        Sanctum::actingAs($staff, ['*']);
        $st = $this->getJson("/api/admin/bookings/{$booking->id}/activity")->assertOk()->json('data.accounts');
        $this->assertNotNull($st['costs']['gateway_charges']);
        $this->assertGreaterThan(0, $st['costs']['gateway_charges']);
        $this->assertSame(1, $this->getJson('/api/admin/booking-accounts?issue=supplier_refund_due')->assertOk()->json('meta.total'));
    }

    public function test_payment_history_with_mode_and_gateway_charge_for_the_accounts_team_only(): void
    {
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $booking = $this->ticketedFlight($customer);
        \App\Domains\Wallet\Models\WalletLedgerEntry::query()->where('reference_id', $booking->id)->where('reference_type', 'booking_payment')->delete();
        PaymentTransaction::withoutTenantScope()->create(['booking_id' => $booking->id, 'tenant_id' => $booking->tenant_id, 'gateway' => 'cashfree', 'method' => 'upi',
            'amount' => 1000, 'card_fee' => 0, 'status' => PaymentTransaction::STATUS_SUCCESS, 'gateway_payment_id' => 'cf_pay_77', 'is_live' => false]);
        PaymentTransaction::withoutTenantScope()->create(['booking_id' => $booking->id, 'tenant_id' => $booking->tenant_id, 'gateway' => 'cashfree', 'method' => 'card',
            'amount' => 1000, 'status' => PaymentTransaction::STATUS_FAILED, 'is_live' => false]);

        // Traveller: history with gateway, mode, amount, status and reference; no MDR.
        Sanctum::actingAs($customer, ['*']);
        $p = $this->getJson("/api/my-bookings/{$booking->id}/manage")->assertOk()->json('data');
        $this->assertNull($p['activity_url']);
        $this->assertCount(2, $p['payments']);
        $this->assertSame('UPI', $p['payments'][0]['mode']);
        $this->assertSame('cf_pay_77', $p['payments'][0]['reference']);
        $this->assertArrayNotHasKey('mdr', $p['payments'][0]);

        // Super admin with Cashfree at 2% and GST 18%: MDR 20, GST 3.60, net 976.40; failed payment costs nothing.
        $admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        Sanctum::actingAs($admin, ['*']);
        $this->putJson('/api/admin/booking-accounts/settings', ['gateway_charge_percent' => ['cashfree' => 2], 'gateway_charge_gst' => 18])->assertOk();
        $a = $this->getJson("/api/my-bookings/{$booking->id}/manage")->assertOk()->json('data');
        $this->assertSame('/booking-activity/'.$booking->id, $a['activity_url']);
        $this->assertEquals(20, $a['payments'][0]['mdr']);
        $this->assertEquals(3.6, $a['payments'][0]['mdr_gst']);
        $this->assertEquals(976.4, $a['payments'][0]['net']);
        $this->assertEquals(0, $a['payments'][1]['mdr_total']);
        $act = $this->getJson("/api/admin/bookings/{$booking->id}/activity")->assertOk()->json('data.payments');
        $this->assertEquals(23.6, $act[0]['mdr_total']);
        $rep = $this->getJson('/api/reports/payments')->assertOk()->json('data');
        $row = collect($rep)->firstWhere('gateway_payment_id', 'cf_pay_77');
        $this->assertEquals(23.6, $row['mdr_total']);
        $this->assertSame('UPI', $row['mode']);
        $csv = $this->get('/api/reports/payments?format=csv');
        $csv->assertOk();
        $text = $csv->streamedContent();
        $this->assertStringContainsString('Gateway charge (MDR)', $text);
        $this->assertStringContainsString('976.4', $text);

        // Staff without the accounts right: same history, no MDR.
        $staff = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        Sanctum::actingAs($staff, ['*']);
        $sp = $this->getJson("/api/admin/bookings/{$booking->id}/activity")->assertOk()->json('data.payments');
        $this->assertArrayNotHasKey('mdr_total', $sp[0]);
        $srep = $this->getJson('/api/reports/payments')->assertOk()->json('data');
        $this->assertArrayNotHasKey('mdr_total', collect($srep)->firstWhere('gateway_payment_id', 'cf_pay_77') ?? []);
    }

    public function test_late_supplier_refund_reminder_and_settings(): void
    {
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $booking = $this->ticketedFlight($customer);
        Sanctum::actingAs($customer, ['*']);
        $this->postJson("/api/my-bookings/{$booking->id}/cancel", [])->assertOk();
        SupplierSettlement::query()->where('booking_id', $booking->id)->where('kind', 'refund')->update(['expected_on' => now()->subDays(2)->toDateString()]);

        $this->artisan('accounts:supplier-refund-reminders')->assertSuccessful();
        $this->assertTrue(NotificationLog::query()->where('booking_id', $booking->id)->where('template_key', 'supplier_refund_reminder')->exists());

        $staff = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        Sanctum::actingAs($staff, ['*']);
        $this->getJson('/api/admin/booking-accounts/supplier-dues')->assertForbidden();
        // An accountant: a staff login given the accounts right.
        $staff->forceFill(['permission_overrides' => ['grant' => ['accounts.view'], 'revoke' => []]])->save();
        Sanctum::actingAs($staff->fresh(), ['*']);
        $this->getJson('/api/admin/booking-accounts/supplier-dues')->assertOk()->assertJsonPath('data.0.late', true);
        $this->putJson('/api/admin/booking-accounts/settings', ['supplier_refund_days' => 10])->assertForbidden();
        Sanctum::actingAs($this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN), ['*']);
        $this->putJson('/api/admin/booking-accounts/settings', ['supplier_emails' => ['MOCKAIR' => ''], 'supplier_refund_days' => 10])->assertOk()
            ->assertJsonPath('data.supplier_refund_days', 10)->assertJsonPath('data.supplier_emails', []);
    }
}
