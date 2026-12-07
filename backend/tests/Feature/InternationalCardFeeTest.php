<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Payments\Models\CardFeeRule;
use App\Domains\Payments\Models\GatewaySettlement;
use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Payments\Models\PaymentMethodRoute;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Payments\Services\CardFeeService;
use App\Domains\Payments\Services\GatewayClient;
use App\Domains\Settings\Models\InvoiceDocument;
use App\Domains\Settings\Services\TaxService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Models\User;
use App\Support\CustomerFare;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BooksEveryService;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * International bookings paid through Stripe in the customer's currency,
 * with a separate admin-set markup when the customer pays by a card
 * issued outside India (Saravanan, 2026-12-01).
 */
class InternationalCardFeeTest extends TestCase
{
    use BooksEveryService, InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected const PAY = [
        'flight' => 'flights/bookings', 'hotel' => 'hotels/bookings', 'bus' => 'bus/bookings', 'cab' => 'cabs/bookings',
        'cruise' => 'cruises/bookings', 'activity' => 'activities/bookings', 'insurance' => 'insurance/bookings',
        'holiday' => 'holiday-bookings', 'visa' => 'visa-bookings',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        // Pricing tests: holiday GST/TCS on top are covered in Phase1LaunchTest.
        app(\App\Domains\Settings\Services\SettingsService::class)->put('tax', ['holiday_gst' => ['enabled' => false], 'tcs' => ['enabled' => false]]);
        Cache::flush();
        Mail::fake();
        config(['security.allow_simulated_payments' => true, 'booking.fx_fixed_rates' => 'USD=0.012,EUR=0.011,GBP=0.0094,SGD=0.016,AUD=0.018,NZD=0.02,CAD=0.016,AED=0.044,KWD=0.0037']);
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
    }

    protected function payUrl(Booking $b, string $step): string
    {
        return '/api/'.self::PAY[$b->module]."/{$b->id}/{$step}";
    }

    public function test_every_service_adds_the_markup_only_for_international_cards_and_keeps_totals_and_gst_right(): void
    {
        $this->seedEveryService($this->master);
        $c = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($c, ['*']);

        foreach (self::SERVICES as $service) {
            $b = $this->searchAndHold($service, $c)['booking'];
            $base = (float) $b->fresh()->recalculateTotal();
            $this->postJson($this->payUrl($b, 'confirm'), ['wallet_amount' => 0])->assertOk()->assertJsonPath('requires_payment', true);

            // Quote: UPI has no markup; an international card in USD adds the default 3.5%.
            $upi = $this->getJson("/api/payments/quote?booking_id={$b->id}&method=upi&currency=INR")->assertOk()->json('data');
            $this->assertSame('0.00', $upi['card_fee'], $service);
            $q = $this->getJson("/api/payments/quote?booking_id={$b->id}&method=international_card&currency=USD")->assertOk()->json('data');
            $fee = round($base * 0.035, 2);
            $this->assertEqualsWithDelta($fee, (float) $q['card_fee'], 0.011, $service);
            $this->assertEqualsWithDelta($base + $fee, (float) $q['booking_total'], 0.011, $service);
            $this->assertSame('USD', $q['charge_currency']);
            $this->assertEqualsWithDelta(round(($base + $fee) * 0.012, 2), (float) $q['charge_amount'], 0.011, $service);
            $this->assertTrue($q['test_mode']);
            // Quoting saves nothing.
            $this->assertEqualsWithDelta($base, (float) $b->fresh()->total_amount, 0.001, $service);

            $this->postJson($this->payUrl($b, 'pay'), ['method' => 'international_card', 'currency' => 'USD'])->assertOk();
            $paid = $b->fresh();
            $txn = PaymentTransaction::withoutTenantScope()->where('booking_id', $b->id)->firstOrFail();
            $this->assertSame(PaymentTransaction::STATUS_SUCCESS, $txn->status, $service);
            $this->assertEqualsWithDelta($fee, (float) $txn->card_fee, 0.011, $service);
            $this->assertEqualsWithDelta($base + $fee, (float) $txn->amount, 0.011, $service);
            $this->assertSame('USD', $txn->charge_currency);
            $this->assertEqualsWithDelta($base + $fee, (float) $paid->total_amount, 0.011, "{$service} total");
            $this->assertEqualsWithDelta((float) $paid->total_amount, (float) $paid->recalculateTotal(), 0.001, $service);
            if (! in_array($service, ['holiday', 'visa'], true)) { // no single-booking GET for these
                $this->assertEqualsWithDelta($fee, (float) $this->getJson('/api/'.self::PAY[$service]."/{$b->id}")->assertOk()->json('data.card_fee'), 0.011, $service);
            }

            // B2C: the markup is inside the Base Fare; lines still add up to the total.
            $rows = CustomerFare::rows($paid);
            $this->assertEqualsWithDelta((float) $paid->total_amount, array_sum(array_column($rows, 'amount')), 0.02, "{$service} rows");
            $this->assertNotContains('International card fee', array_column($rows, 'label'));

            // The invoice's GST covers our margin plus the card markup.
            $inv = app(TaxService::class)->invoiceFor($paid);
            $rate = app(TaxService::class)->gstRate($service);
            $margin = (float) $paid->markup_amount + $fee;
            $this->assertEqualsWithDelta(round($margin - $margin / (1 + $rate / 100), 2), (float) $inv->tax_amount, 0.011, "{$service} gst");
            $this->assertEqualsWithDelta((float) $paid->total_amount, (float) $inv->amount, 0.011);
        }
    }

    public function test_switching_away_from_international_card_or_reconfirming_takes_the_markup_off(): void
    {
        $this->seedEveryService($this->master);
        $c = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($c, ['*']);
        $b = $this->searchAndHold('flight', $c)['booking'];
        $base = (float) $b->fresh()->recalculateTotal();
        $this->postJson($this->payUrl($b, 'confirm'), ['wallet_amount' => 0])->assertOk();

        // Opening the payment page with an international card adds it...
        $open = $this->postJson('/api/payments/checkout', ['booking_id' => $b->id, 'method' => 'international_card', 'currency' => 'EUR'])->assertOk()->json('data');
        $this->assertSame('simulated', $open['mode']);
        $fee = round($base * 0.035, 2);
        $this->assertEqualsWithDelta($fee, (float) $open['card_fee'], 0.011);
        $this->assertEqualsWithDelta($base + $fee, (float) $b->fresh()->total_amount, 0.011);
        // ...opening it twice does not add it twice...
        $this->postJson('/api/payments/checkout', ['booking_id' => $b->id, 'method' => 'international_card', 'currency' => 'EUR'])->assertOk();
        $this->assertEqualsWithDelta($base + $fee, (float) $b->fresh()->total_amount, 0.011);
        // ...and going back to confirm (e.g. after changing the wallet amount) clears it.
        $this->postJson($this->payUrl($b, 'confirm'), ['wallet_amount' => 0])->assertOk()->assertJsonPath('payment.amount', number_format($base, 2, '.', ''));
        $this->assertEqualsWithDelta($base, (float) $b->fresh()->total_amount, 0.001);

        $this->postJson('/api/payments/checkout', ['booking_id' => $b->id, 'method' => 'international_card', 'currency' => 'EUR'])->assertOk();
        // Paying by UPI instead: no markup.
        $this->postJson($this->payUrl($b, 'pay'), ['method' => 'upi'])->assertOk();
        $txn = PaymentTransaction::withoutTenantScope()->where('booking_id', $b->id)->firstOrFail();
        $this->assertSame('0.00', (string) $txn->card_fee);
        $this->assertEqualsWithDelta($base, (float) $txn->amount, 0.001);
        $this->assertEqualsWithDelta($base, (float) $b->fresh()->total_amount, 0.001);
        $this->assertArrayNotHasKey('card_fee', $b->fresh()->metadata ?? []);
    }

    public function test_wallet_part_carries_no_markup_only_the_card_part_does(): void
    {
        $this->seedEveryService($this->master);
        $c = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $this->fund($c);
        Sanctum::actingAs($c, ['*']);
        $b = $this->searchAndHold('flight', $c)['booking'];
        $base = (float) $b->fresh()->recalculateTotal();
        $this->postJson($this->payUrl($b, 'confirm'), ['wallet_amount' => 1000])->assertOk();
        $q = $this->getJson("/api/payments/quote?booking_id={$b->id}&method=international_card&currency=GBP")->assertOk()->json('data');
        $fee = round(($base - 1000) * 0.035, 2);
        $this->assertEqualsWithDelta($fee, (float) $q['card_fee'], 0.011);
        $this->assertSame('1000.00', $q['wallet_amount']);
        $this->postJson($this->payUrl($b, 'pay'), ['method' => 'international_card', 'currency' => 'GBP'])->assertOk();
        $this->assertEqualsWithDelta($base + $fee, (float) $b->fresh()->total_amount, 0.011);
        $wallet = Wallet::query()->where('owner_type', Wallet::OWNER_USER)->where('owner_id', $c->id)->firstOrFail();
        $this->assertEqualsWithDelta(5000000 - 1000, (float) $wallet->balance, 0.001);
    }

    public function test_most_specific_rule_wins_with_min_max_and_audience(): void
    {
        CardFeeRule::query()->delete();
        $svc = app(CardFeeService::class);
        CardFeeRule::query()->create(['module' => null, 'currency' => null, 'percent' => 3]);
        CardFeeRule::query()->create(['module' => null, 'currency' => 'AED', 'percent' => 2.5]);
        CardFeeRule::query()->create(['module' => 'flight', 'currency' => null, 'percent' => 4, 'fixed_amount' => 50]);
        CardFeeRule::query()->create(['module' => 'flight', 'currency' => 'USD', 'percent' => 5, 'min_fee' => 300, 'max_fee' => 2000]);
        CardFeeRule::query()->create(['module' => 'hotel', 'currency' => null, 'audience' => 'b2b', 'percent' => 1]);
        CardFeeRule::query()->create(['module' => 'bus', 'currency' => null, 'percent' => 9, 'is_active' => false]);
        $b2c = fn (string $m) => new Booking(['module' => $m, 'channel' => Booking::CHANNEL_DIRECT]);
        $b2b = fn (string $m) => new Booking(['module' => $m, 'channel' => 'agent']);
        $m = CardFeeService::METHOD;

        $this->assertSame('500.00', $svc->quote($b2c('flight'), $m, 'USD', '10000.00')['fee']);   // flight+USD 5%
        $this->assertSame('300.00', $svc->quote($b2c('flight'), $m, 'USD', '1000.00')['fee']);    // min 300
        $this->assertSame('2000.00', $svc->quote($b2c('flight'), $m, 'USD', '100000.00')['fee']); // max 2000
        $this->assertSame('450.00', $svc->quote($b2c('flight'), $m, 'EUR', '10000.00')['fee']);   // flight 4% + 50
        $this->assertSame('250.00', $svc->quote($b2c('hotel'), $m, 'AED', '10000.00')['fee']);    // AED 2.5%
        $this->assertSame('300.00', $svc->quote($b2c('hotel'), $m, 'EUR', '10000.00')['fee']);    // all 3%
        $this->assertSame('100.00', $svc->quote($b2b('hotel'), $m, 'EUR', '10000.00')['fee']);    // hotel b2b 1%
        $this->assertSame('300.00', $svc->quote($b2c('bus'), $m, 'EUR', '10000.00')['fee']);      // inactive skipped
        $this->assertSame('0.00', $svc->quote($b2c('bus'), 'upi', 'EUR', '10000.00')['fee']);
        $this->assertSame('0.00', $svc->quote($b2c('bus'), 'credit_card', 'USD', '10000.00')['fee']);
        $this->assertSame('0.00', $svc->quote($b2c('flight'), $m, 'USD', '10000.00', ownGateway: true)['fee']);
        CardFeeRule::query()->delete();
        $this->assertSame('0.00', $svc->quote($b2c('flight'), $m, 'USD', '10000.00')['fee']);
    }

    public function test_only_platform_admins_manage_rules_and_preview_them(): void
    {
        $admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        $agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        foreach ([$this->createUserForTenant($this->master, User::ROLE_CUSTOMER), $this->createUserForTenant($agency, User::ROLE_AGENT)] as $u) {
            Sanctum::actingAs($u, ['*']);
            $this->getJson('/api/admin/card-fee-rules')->assertForbidden();
            $this->postJson('/api/admin/card-fee-rules', ['percent' => 1])->assertForbidden();
        }
        Sanctum::actingAs($admin, ['*']);
        $list = $this->getJson('/api/admin/card-fee-rules')->assertOk();
        $this->assertCount(1, $list->json('data'));
        $this->assertEquals(3.5, $list->json('data.0.percent'));
        $this->assertContains('NZD', $list->json('options.currencies'));
        $this->assertContains('visa', $list->json('options.modules'));

        $this->postJson('/api/admin/card-fee-rules', ['module' => 'boat', 'percent' => 1])->assertStatus(422);
        $this->postJson('/api/admin/card-fee-rules', ['percent' => 40])->assertStatus(422);
        $id = $this->postJson('/api/admin/card-fee-rules', ['module' => 'flight', 'currency' => 'usd', 'percent' => 4.25, 'fixed_amount' => 99])->assertCreated()->json('data.id');
        $this->assertSame('USD', CardFeeRule::query()->find($id)->currency);
        $this->postJson('/api/admin/card-fee-rules/preview', ['module' => 'flight', 'currency' => 'USD', 'amount' => 20000])->assertOk()
            ->assertJsonPath('data.fee', '949.00')->assertJsonPath('data.total', '20949.00');
        $this->putJson("/api/admin/card-fee-rules/{$id}", ['module' => 'flight', 'currency' => 'USD', 'percent' => 5])->assertOk()->assertJsonPath('data.percent', 5);
        $this->postJson('/api/admin/card-fee-rules/preview', ['module' => 'flight', 'currency' => 'USD', 'amount' => 20000])->assertJsonPath('data.fee', '1000.00');
        $this->postJson('/api/admin/card-fee-rules/preview', ['module' => 'hotel', 'currency' => 'USD', 'amount' => 20000])->assertJsonPath('data.fee', '700.00');
        $this->deleteJson("/api/admin/card-fee-rules/{$id}")->assertNoContent();
    }

    public function test_real_stripe_test_mode_charges_the_customer_currency_including_the_markup(): void
    {
        $this->seedEveryService($this->master);
        PaymentGatewayConfig::create(['tenant_id' => null, 'gateway' => 'razorpay', 'is_active' => true, 'priority' => 1,
            'credentials_encrypted' => ['key_id' => 'rzp_test_PLATFORM', 'key_secret' => 'platform-secret', 'webhook_secret' => 'wh']]);
        PaymentGatewayConfig::create(['tenant_id' => null, 'gateway' => 'stripe', 'is_active' => true, 'priority' => 2,
            'credentials_encrypted' => ['publishable_key' => 'pk_test_1', 'secret_key' => 'sk_test_PLATFORM', 'webhook_secret' => 'whsec_1']]);
        PaymentMethodRoute::query()->create(['tenant_id' => null, 'payment_method' => 'international_card', 'gateway' => 'stripe', 'is_active' => true]);
        $c = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($c, ['*']);
        $b = $this->searchAndHold('hotel', $c)['booking'];
        $base = (float) $b->fresh()->recalculateTotal();
        $this->postJson($this->payUrl($b, 'confirm'), ['wallet_amount' => 0])->assertOk();
        $fee = round($base * 0.035, 2);
        $usd = round(($base + $fee) * 0.012, 2);
        Http::fake([
            'api.stripe.com/v1/checkout/sessions' => Http::response(['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1'], 200),
            'api.stripe.com/v1/checkout/sessions/cs_test_1' => Http::response(['id' => 'cs_test_1', 'payment_status' => 'paid', 'amount_total' => (int) round($usd * 100), 'currency' => 'usd', 'payment_intent' => 'pi_1'], 200),
        ]);

        $q = $this->getJson("/api/payments/quote?booking_id={$b->id}&method=international_card&currency=USD")->json('data');
        $this->assertSame('stripe', $q['gateway']);
        $this->assertTrue($q['test_mode']);
        $open = $this->postJson('/api/payments/checkout', ['booking_id' => $b->id, 'method' => 'international_card', 'currency' => 'USD'])->assertOk()->json('data');
        $this->assertSame('stripe', $open['mode']);
        $this->assertFalse($open['live']);
        $this->assertSame((int) round($usd * 100), $open['amount']);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api.stripe.com/v1/checkout/sessions'
            && $r['line_items'][0]['price_data']['currency'] === 'usd'
            && (int) $r['line_items'][0]['price_data']['unit_amount'] === (int) round($usd * 100)
            && $r->hasHeader('Authorization', 'Bearer sk_test_PLATFORM'));
        $this->assertTrue($this->getJson("/api/payments/checkout/{$open['transaction_id']}/status")->json('data.paid'));

        $this->postJson($this->payUrl($b, 'pay'), ['method' => 'international_card', 'currency' => 'USD'])->assertOk();
        $txn = PaymentTransaction::withoutTenantScope()->where('booking_id', $b->id)->firstOrFail();
        $this->assertSame('stripe', $txn->gateway);
        $this->assertSame('pi_1', $txn->gateway_payment_id);
        $this->assertFalse((bool) $txn->is_live);
        $this->assertEqualsWithDelta($base + $fee, (float) $b->fresh()->total_amount, 0.011);
        $this->assertContains($b->fresh()->status, [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED]);

        // UPI on the same site still goes to Razorpay with no markup.
        $this->assertSame('razorpay', $this->getJson("/api/payments/quote?booking_id={$b->id}&method=upi")->json('data.gateway'));
    }

    public function test_three_decimal_currencies_are_sent_to_stripe_in_fils(): void
    {
        $this->assertSame(37000, GatewayClient::minorUnits(37.0, 'KWD'));
        $this->assertSame(12350, GatewayClient::minorUnits(12.345, 'BHD'));
        $this->assertSame(1234, GatewayClient::minorUnits(12.34, 'USD'));
        $this->assertSame(1500, GatewayClient::minorUnits(1500, 'JPY'));
    }

    public function test_partner_b2b_booking_shows_the_markup_inside_the_convenience_fee_with_gst(): void
    {
        $b = Booking::withoutTenantScope()->create([
            'tenant_id' => $this->master->id, 'created_by_user_id' => $this->createUserForTenant($this->master, User::ROLE_CUSTOMER)->id,
            'module' => 'flight', 'status' => Booking::STATUS_CONFIRMED, 'channel' => 'agent',
            'supplier_code' => 'MOCKAIR', 'gross_amount' => '10000.00', 'supplier_net_amount' => '9000.00', 'markup_amount' => '1000.00',
            'commission_amount' => '0', 'currency' => 'INR', 'total_amount' => '10350.00', 'passenger_count' => 1, 'travel_date_start' => now()->addDays(9)->toDateString(),
            'metadata' => ['card_fee' => '350.00'],
        ]);
        $rows = collect(CustomerFare::rows($b));
        $this->assertEqualsWithDelta(10350, $rows->sum('amount'), 0.02);
        $this->assertEqualsWithDelta(9000, $rows->firstWhere('label', 'Base Fare')['amount'], 0.001);
        [$fee, $gst] = CustomerFare::splitFee($b);
        $this->assertEqualsWithDelta(1350, $fee + $gst, 0.001);
        $this->assertEqualsWithDelta(round(1350 / 1.18, 2), $rows->firstWhere('label', 'Convenience fee')['amount'], 0.001);
        $b2c = $b->replicate(['channel']);
        $b2c->channel = Booking::CHANNEL_DIRECT;
        $this->assertEqualsWithDelta(10350, collect(CustomerFare::rows($b2c))->firstWhere('label', 'Base Fare')['amount'], 0.001);
    }

    public function test_partner_own_gateway_has_no_markup_and_our_gateway_settlement_excludes_it(): void
    {
        $partner = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Sun Travels', 'subdomain' => 'sun']);
        $padmin = $this->createUserForTenant($partner, User::ROLE_PARTNER_ADMIN);
        Http::fake(['api.stripe.com/v1/balance' => Http::response(['available' => []], 200)]);
        Sanctum::actingAs($padmin, ['*']);
        $this->postJson('/api/my/gateways/payment', ['gateway' => 'stripe', 'credentials' => ['publishable_key' => 'pk_test_P', 'secret_key' => 'sk_test_PARTNER', 'webhook_secret' => 'whsec_P']])->assertCreated();
        $this->putJson('/api/my/gateways/settings', ['payment' => ['mode' => 'own']])->assertOk();
        $wallet = Wallet::withoutTenantScope()->firstOrCreate(['tenant_id' => $partner->id, 'owner_type' => Wallet::OWNER_TENANT, 'owner_id' => $partner->id]);
        app(\App\Domains\Wallet\Services\WalletService::class)->credit($wallet, '500000.00', \App\Domains\Wallet\Models\WalletLedgerEntry::REF_TOPUP);

        $this->seed(\Database\Seeders\HolidaySamplePackageSeeder::class);
        $customer = $this->createUserForTenant($partner, User::ROLE_CUSTOMER);
        Sanctum::actingAs($customer, ['*']);
        $id = $this->postJson('/api/packages/goa-beach-escape-north-south-goa/bookings', [
            'travel_date' => now()->addDays(40)->toDateString(), 'travelers' => [['name' => 'Asha Rao', 'occupancy_type' => 'adult_sharing']],
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/holiday-bookings/{$id}/confirm", ['wallet_amount' => 0])->assertOk();
        $q = $this->getJson("/api/payments/quote?booking_id={$id}&method=international_card&currency=USD")->json('data');
        $this->assertSame('0.00', $q['card_fee'], 'partner\'s own Stripe: partner\'s own pricing');

        // Partner wallet too low: our gateway takes it, the markup applies,
        // and the partner's collection fee is worked out without it.
        $low = $this->postJson('/api/packages/goa-beach-escape-north-south-goa/bookings', [
            'travel_date' => now()->addDays(41)->toDateString(), 'travelers' => array_fill(0, 2, ['name' => 'Ravi Rao', 'occupancy_type' => 'adult_sharing']),
        ])->assertCreated()->json('data.id');
        app(\App\Domains\Wallet\Services\WalletService::class)->debit($wallet->fresh(), (string) ((float) $wallet->fresh()->balance - 10), \App\Domains\Wallet\Models\WalletLedgerEntry::REF_ADJUSTMENT);
        $this->postJson("/api/holiday-bookings/{$low}/confirm", ['wallet_amount' => 0])->assertOk();
        $base = (float) Booking::withoutTenantScope()->find($low)->total_amount;
        $q2 = $this->getJson("/api/payments/quote?booking_id={$low}&method=international_card&currency=USD")->json('data');
        $this->assertEqualsWithDelta(round($base * 0.035, 2), (float) $q2['card_fee'], 0.011);
        $this->postJson("/api/holiday-bookings/{$low}/pay", ['method' => 'international_card', 'currency' => 'USD'])->assertOk();
        $row = GatewaySettlement::query()->where('booking_id', $low)->firstOrFail();
        $this->assertSame('platform', $row->collected_by);
        $this->assertEqualsWithDelta($base, (float) $row->gross_amount, 0.011);
    }
}
