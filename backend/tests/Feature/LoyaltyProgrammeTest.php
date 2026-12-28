<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Services\BookingStatusService;
use App\Domains\Loyalty\Models\LoyaltyPoint;
use App\Domains\Loyalty\Services\LoyaltyService;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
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
 * Loyalty points, admin-driven per service: earn % back after the trip,
 * use up to a % of a booking at checkout, campaigns, white-label partner
 * programmes, and points coming back whenever a booking does not go ahead.
 */
class LoyaltyProgrammeTest extends TestCase
{
    use BooksEveryService, InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected LoyaltyService $loyalty;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Mail::fake();
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->loyalty = app(LoyaltyService::class);
        app(SettingsService::class)->put('loyalty', ['enabled' => true]);
    }

    protected function give(User $u, int $points): void
    {
        LoyaltyPoint::query()->create(['user_id' => $u->id, 'tenant_id' => $u->tenant_id, 'points' => $points, 'reason' => 'adjust', 'note' => 'test', 'expires_at' => now()->addYear()]);
    }

    protected function booking(User $by, string $module = 'flight', string $amount = '10000.00', array $extra = []): Booking
    {
        return Booking::withoutTenantScope()->create(array_merge([
            'tenant_id' => $by->tenant_id, 'created_by_user_id' => $by->id, 'module' => $module, 'status' => Booking::STATUS_HELD,
            'channel' => Booking::CHANNEL_DIRECT, 'supplier_code' => 'MOCKAIR', 'gross_amount' => $amount, 'supplier_net_amount' => '9000.00',
            'markup_amount' => '500.00', 'commission_amount' => '0.00', 'currency' => 'INR', 'total_amount' => $amount, 'passenger_count' => 1,
            'contact_email' => 'a@example.com', 'travel_date_start' => now()->addDays(20)->toDateString(),
        ], $extra));
    }

    protected function ticket(Booking $b): Booking
    {
        $svc = app(BookingStatusService::class);
        $svc->transition($b, Booking::STATUS_CONFIRMED);
        if (! in_array($b->module, ['holiday', 'visa'], true)) {
            $svc->transition($b->fresh(), Booking::STATUS_TICKETED);
        }

        return $b->fresh();
    }

    public function test_every_service_uses_points_at_checkout_and_charges_only_the_rest(): void
    {
        // Test suppliers sell at cost (no margin); these tests are about the points
        // rules, so let promotions go below cost (see AdminAccessHardeningTest).
        app(\App\Domains\Settings\Services\SettingsService::class)->put('security', ['promotions_below_cost' => true]);
        $this->seedEveryService($this->master);
        $c = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $this->fund($c);
        $this->give($c, 1000000);
        $wallet = Wallet::query()->where('owner_type', Wallet::OWNER_USER)->where('owner_id', $c->id)->firstOrFail();

        foreach (self::SERVICES as $service) {
            $b = $this->searchAndHold($service, $c)['booking'];
            $before = (float) $b->recalculateTotal();
            $o = $this->getJson("/api/loyalty/bookings/{$b->id}")->assertOk()->json('data');
            $this->assertTrue($o['available'], "{$service}: ".json_encode($o));
            $cap = (int) floor(LoyaltyService::redeemBase($b) * 0.20 / 0.25 + 1e-9);
            $this->assertSame($cap, $o['max_points'], $service);
            $this->assertNotNull($o['earn'], $service);

            $this->putJson("/api/loyalty/bookings/{$b->id}", ['points' => $cap + 1])->assertStatus(422);
            $r = $this->putJson("/api/loyalty/bookings/{$b->id}", ['points' => $cap])->assertOk();
            $off = round($cap * 0.25, 2);
            $this->assertEqualsWithDelta($before - $off, (float) $r->json('data.total_amount'), 0.001, $service);
            $this->assertSame($cap, $r->json('data.loyalty_points_used'));

            $walletBefore = (float) $wallet->fresh()->balance;
            if ($service === 'flight') {
                // Part wallet, rest by card: the gateway is asked for the total after points.
                $pay = $this->postJson("/api/flights/bookings/{$b->id}/confirm", ['wallet_amount' => 100])->assertOk();
                $this->assertTrue($pay->json('requires_payment'));
                $this->assertEqualsWithDelta($before - $off - 100, (float) $pay->json('payment.amount'), 0.001);
                $this->postJson("/api/flights/bookings/{$b->id}/pay", ['method' => 'upi'])->assertOk();
                $paid = $b->fresh();
                $this->assertEqualsWithDelta($before - $off - 100, (float) PaymentTransaction::query()->where('booking_id', $b->id)->value('amount'), 0.001);
                $this->assertEqualsWithDelta(100, $walletBefore - (float) $wallet->fresh()->balance, 0.001);
            } else {
                $paid = $this->payInFull($b);
                $this->assertEqualsWithDelta($before - $off, $walletBefore - (float) $wallet->fresh()->balance, 0.001, "{$service} wallet charged");
            }
            $this->assertContains($paid->status, [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED], $service);
            $this->assertEqualsWithDelta($before - $off, (float) $paid->total_amount, 0.001, $service);
            $this->assertSame($cap, (int) $paid->loyalty_points_used);
            // Points paid for nothing; the booking earns on what was actually paid.
            $this->assertSame(-$cap, (int) LoyaltyPoint::query()->where('booking_id', $b->id)->sum('points'));
            $q = $this->loyalty->quote($paid);
            $pct = in_array($service, ['hotel', 'holiday'], true) ? 0.5 : 0.25;
            $this->assertSame((int) floor(LoyaltyService::earnBase($paid) * $pct / 100 / 0.25 + 1e-9), $q['points'], $service);
        }
    }

    public function test_points_arrive_after_the_trip_at_each_services_rate_with_campaigns(): void
    {
        app(SettingsService::class)->put('loyalty', [
            'services' => ['bus' => ['enabled' => false], 'cab' => ['earn_percent' => 1]],
            'campaigns' => [['name' => 'Holiday sale', 'multiplier' => 2, 'services' => ['holiday'], 'starts_on' => now()->subDay()->toDateString(), 'ends_on' => now()->addDay()->toDateString()],
                ['name' => 'Old sale', 'multiplier' => 5, 'services' => [], 'starts_on' => now()->subMonth()->toDateString(), 'ends_on' => now()->subWeek()->toDateString()]],
        ]);
        $c = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $agentTenant = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        $agent = $this->createUserForTenant($agentTenant, User::ROLE_AGENT);
        $guest = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $guest->forceFill(['is_guest' => true])->save();

        $f = $this->ticket($this->booking($c, 'flight'));
        $h = $this->ticket($this->booking($c, 'hotel'));
        $hd = $this->ticket($this->booking($c, 'holiday'));
        $bus = $this->ticket($this->booking($c, 'bus'));
        $cab = $this->ticket($this->booking($c, 'cab', '2000.00'));
        $ag = $this->ticket($this->booking($agent, 'flight'));
        $gu = $this->ticket($this->booking($guest, 'flight'));

        // Nothing at booking time: points come after the trip.
        $this->assertSame(0, $this->loyalty->balance($c));
        Sanctum::actingAs($c);
        $show = $this->getJson('/api/loyalty')->assertOk()->json('data');
        $this->assertSame(100 + 200 + 400 + 80, $show['pending']['points']);
        $this->assertSame(1.0, (float) collect($show['services'])->firstWhere('service', 'flight')['points_per_100']);
        $this->assertNull(collect($show['services'])->firstWhere('service', 'bus'));
        $this->assertSame(100, $this->getJson('/api/flights/bookings/'.$f->id)->json('data.loyalty_earn.points'));

        $this->artisan('loyalty:credit-trips')->expectsOutput('Points credited for 0 bookings.');

        // Trips ended two days ago (delay is one day).
        Booking::withoutTenantScope()->update(['travel_date_start' => now()->subDays(2)->toDateString()]);
        $this->artisan('loyalty:credit-trips')->expectsOutput('Points credited for 4 bookings.');
        $this->assertSame(100, (int) LoyaltyPoint::query()->where('booking_id', $f->id)->value('points'));
        $this->assertSame(200, (int) LoyaltyPoint::query()->where('booking_id', $h->id)->value('points'));
        $this->assertSame(400, (int) LoyaltyPoint::query()->where('booking_id', $hd->id)->value('points'));
        $this->assertStringContainsString('Holiday sale', LoyaltyPoint::query()->where('booking_id', $hd->id)->value('note'));
        $this->assertSame(80, (int) LoyaltyPoint::query()->where('booking_id', $cab->id)->value('points'));
        $this->assertFalse(LoyaltyPoint::query()->whereIn('booking_id', [$bus->id, $ag->id, $gu->id])->exists());
        $this->assertSame(780, $this->loyalty->balance($c));
        // Running again changes nothing.
        $this->artisan('loyalty:credit-trips')->expectsOutput('Points credited for 0 bookings.');
        $this->assertSame(780, $this->loyalty->balance($c));

        // A trip that ended yesterday waits for the delay; a very old one never pays out.
        $late = $this->ticket($this->booking($c, 'flight', '4000.00', ['travel_date_start' => now()->toDateString()]));
        $old = $this->ticket($this->booking($c, 'flight', '4000.00'));
        $old->forceFill(['travel_date_start' => now()->subDays(200)->toDateString()])->saveQuietly();
        $this->artisan('loyalty:credit-trips')->expectsOutput('Points credited for 0 bookings.');
        $this->travel(2)->days();
        $this->artisan('loyalty:credit-trips')->expectsOutput('Points credited for 1 bookings.');
        $this->assertSame(40, (int) LoyaltyPoint::query()->where('booking_id', $late->id)->value('points'));
        $this->assertFalse(LoyaltyPoint::query()->where('booking_id', $old->id)->exists());

        // Cancelling a completed trip takes its points back.
        app(BookingStatusService::class)->transition($f->fresh(), Booking::STATUS_CANCELLED);
        $this->assertSame(780 + 40 - 100, $this->loyalty->balance($c));
    }

    public function test_earn_on_confirmation_when_admin_chooses_it(): void
    {
        app(SettingsService::class)->put('loyalty', ['earn_when' => 'booking_confirmed']);
        $c = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $b = $this->ticket($this->booking($c, 'hotel'));
        $this->assertSame(200, $this->loyalty->balance($c));
        $this->artisan('loyalty:credit-trips');
        $this->assertSame(200, $this->loyalty->balance($c));
        // Holidays and visas are done at "confirmed".
        $this->ticket($this->booking($c, 'visa', '4000.00'));
        $this->assertSame(240, $this->loyalty->balance($c));
        app(BookingStatusService::class)->transition($b, Booking::STATUS_CANCELLED);
        $this->assertSame(40, $this->loyalty->balance($c));
    }

    public function test_points_come_back_when_a_booking_does_not_go_ahead(): void
    {
        $c = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $this->give($c, 2000);
        Sanctum::actingAs($c);
        $svc = app(BookingStatusService::class);

        // Unpaid hold released.
        $b = $this->booking($c);
        $this->putJson("/api/loyalty/bookings/{$b->id}", ['points' => 400])->assertOk()->assertJsonPath('data.total_amount', '9900.00');
        $this->assertSame(1600, $this->loyalty->balance($c));
        // Changing the amount swaps, never double-counts.
        $this->putJson("/api/loyalty/bookings/{$b->id}", ['points' => 300])->assertOk()->assertJsonPath('data.total_amount', '9925.00');
        $this->assertSame(1700, $this->loyalty->balance($c));
        $svc->transition($b->fresh(), Booking::STATUS_CANCELLED, null, 'Not paid in time');
        $this->assertSame(2000, $this->loyalty->balance($c));

        // Removed at checkout.
        $b2 = $this->booking($c);
        $this->putJson("/api/loyalty/bookings/{$b2->id}", ['points' => 500])->assertOk();
        $this->deleteJson("/api/loyalty/bookings/{$b2->id}")->assertOk()->assertJsonPath('data.total_amount', '10000.00')->assertJsonPath('data.loyalty_points_used', 0);
        $this->assertSame(2000, $this->loyalty->balance($c));

        // Paid, then the supplier fails it: points back; staff issue it by hand: points taken again.
        $b3 = $this->booking($c);
        $this->putJson("/api/loyalty/bookings/{$b3->id}", ['points' => 400])->assertOk();
        $svc->transition($b3->fresh(), Booking::STATUS_CONFIRMED);
        $svc->transition($b3->fresh(), Booking::STATUS_FAILED);
        $this->assertSame(2000, $this->loyalty->balance($c));
        $this->assertSame(400, (int) $b3->fresh()->loyalty_points_used, 'a paid booking keeps its record');
        $svc->transition($b3->fresh(), Booking::STATUS_TICKETED);
        $this->assertSame(1600, $this->loyalty->balance($c));

        // Ticketed, cancelled, refunded: points back once.
        $svc->transition($b3->fresh(), Booking::STATUS_CANCELLED);
        $this->assertSame(2000, $this->loyalty->balance($c));
        $svc->transition($b3->fresh(), Booking::STATUS_REFUND_PROCESSING);
        $svc->transition($b3->fresh(), Booking::STATUS_REFUNDED);
        $this->assertSame(2000, $this->loyalty->balance($c));
        $this->assertSame(800, (int) LoyaltyPoint::query()->where('booking_id', $b3->id)->where('reason', 'return')->sum('points'));
        $this->assertSame(0, (int) LoyaltyPoint::query()->where('booking_id', $b3->id)->sum('points'));

        // Points that came back count for expiry like new points; nothing below zero.
        $this->loyalty->expire();
        $this->assertSame(2000, $this->loyalty->balance($c));
    }

    public function test_checkout_rules(): void
    {
        // Test suppliers sell at cost (no margin); these tests are about the points
        // rules, so let promotions go below cost (see AdminAccessHardeningTest).
        app(\App\Domains\Settings\Services\SettingsService::class)->put('security', ['promotions_below_cost' => true]);
        $c = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $other = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $this->give($c, 150);
        Sanctum::actingAs($c);
        $b = $this->booking($c);

        // Below the minimum balance.
        $o = $this->getJson("/api/loyalty/bookings/{$b->id}")->assertOk()->json('data');
        $this->assertFalse($o['available']);
        $this->assertStringContainsString('200', $o['reason']);
        $this->putJson("/api/loyalty/bookings/{$b->id}", ['points' => 150])->assertStatus(422);

        $this->give($c, 20000);
        $this->putJson("/api/loyalty/bookings/{$b->id}", ['points' => 199])->assertStatus(422);
        // 20 % of 10,000 at 0.25 = 8,000 points.
        $this->assertSame(8000, $this->getJson("/api/loyalty/bookings/{$b->id}")->json('data.max_points'));
        $this->putJson("/api/loyalty/bookings/{$b->id}", ['points' => 8001])->assertStatus(422);

        // Someone else's booking, a booking that is not waiting for payment.
        Sanctum::actingAs($other);
        $this->getJson("/api/loyalty/bookings/{$b->id}")->assertForbidden();
        $this->putJson("/api/loyalty/bookings/{$b->id}", ['points' => 200])->assertForbidden();
        $this->getJson('/api/loyalty/bookings/999999')->assertNotFound();
        Sanctum::actingAs($c);
        $paid = $this->booking($c, 'flight', '10000.00', ['status' => Booking::STATUS_TICKETED]);
        $this->putJson("/api/loyalty/bookings/{$paid->id}", ['points' => 200])->assertStatus(409);
        // A card payment already opened at the gateway: points can't change under it, until it goes stale.
        $open = $this->booking($c);
        $txn = new \App\Domains\Payments\Models\PaymentTransaction();
        $txn->forceFill(['booking_id' => $open->id, 'tenant_id' => $open->tenant_id, 'gateway' => 'razorpay', 'gateway_order_id' => 'order_e2e', 'amount' => '10000.00', 'currency' => 'INR', 'status' => 'initiated'])->save();
        $this->putJson("/api/loyalty/bookings/{$open->id}", ['points' => 200])->assertStatus(409)->assertJsonFragment(['message' => 'A payment for this booking has already started. Finish it, or try again in 30 minutes.']);
        \App\Domains\Payments\Models\PaymentTransaction::withoutTenantScope()->whereKey($txn->id)->update(['updated_at' => now()->subMinutes(31)]);
        $this->putJson("/api/loyalty/bookings/{$open->id}", ['points' => 200])->assertOk();
        $this->deleteJson("/api/loyalty/bookings/{$open->id}")->assertOk();

        // A smaller cap for a service; a service switched off.
        app(SettingsService::class)->put('loyalty', ['services' => ['hotel' => ['max_redeem_percent' => 5], 'cab' => ['enabled' => false]]]);
        $h = $this->booking($c, 'hotel');
        $this->assertSame(2000, $this->getJson("/api/loyalty/bookings/{$h->id}")->json('data.max_points'));
        $cab = $this->booking($c, 'cab');
        $this->assertFalse($this->getJson("/api/loyalty/bookings/{$cab->id}")->json('data.available'));

        // A coupon after points keeps the points inside the cap.
        $b->forceFill(['discount_amount' => '5000.00'])->save();
        $this->putJson("/api/loyalty/bookings/{$b->id}", ['points' => 4000])->assertOk();
        $b->forceFill(['discount_amount' => '8000.00'])->save();
        $fresh = $this->loyalty->refit($b->fresh());
        $this->assertSame(1600, (int) $fresh->loyalty_points_used);
        $this->assertSame('1600.00', (string) $fresh->total_amount);

        // Agents and guests never use or earn points.
        $agent = $this->createUserForTenant($this->createChildTenant($this->master, Tenant::TYPE_AGENT), User::ROLE_AGENT);
        Sanctum::actingAs($agent);
        $ab = $this->booking($agent);
        $this->assertFalse($this->getJson("/api/loyalty/bookings/{$ab->id}")->json('data.available'));
        $this->assertFalse($this->getJson('/api/loyalty')->json('data.enabled'));

        // Programme off: nothing available.
        app(SettingsService::class)->put('loyalty', ['enabled' => false]);
        Sanctum::actingAs($c);
        $this->assertFalse($this->getJson("/api/loyalty/bookings/{$h->id}")->json('data.available'));
        $this->putJson("/api/loyalty/bookings/{$h->id}", ['points' => 200])->assertStatus(422);
    }

    public function test_wallet_transfer_only_when_switched_on(): void
    {
        $c = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $this->give($c, 1000);
        Sanctum::actingAs($c);
        $this->postJson('/api/loyalty/redeem', ['points' => 400])->assertStatus(422);
        app(SettingsService::class)->put('loyalty', ['wallet_transfer' => true]);
        $this->postJson('/api/loyalty/redeem', ['points' => 400])->assertOk()->assertJsonPath('data.credited', '100.00');
        $this->assertSame(600, $this->loyalty->balance($c));
        $this->assertSame('100.00', (string) Wallet::query()->where('owner_type', Wallet::OWNER_USER)->where('owner_id', $c->id)->value('balance'));
        $this->assertTrue(WalletLedgerEntry::query()->where('reference_type', LoyaltyService::REF_LOYALTY)->exists());
    }

    public function test_white_label_partner_uses_ours_runs_its_own_or_switches_off(): void
    {
        $wl = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL);
        $agency = $this->createChildTenant($wl, Tenant::TYPE_AGENT);
        $admin = $this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN);
        $cust = $this->createUserForTenant($wl, User::ROLE_CUSTOMER);
        $agentCust = $this->createUserForTenant($agency, User::ROLE_CUSTOMER);
        $this->give($cust, 5000);

        // Default: our programme.
        $this->assertSame('master', $this->loyalty->programmeFor($wl)['owner']);
        $this->assertSame($wl->id, $this->loyalty->programmeFor($agency)['partner_id']);
        $this->assertSame(100, $this->loyalty->quote($this->booking($cust))['points']);

        // The partner runs its own: 1 % back on flights, ₹1 a point, no cap above 10 %.
        Sanctum::actingAs($admin);
        $this->getJson('/api/loyalty/programme')->assertOk()->assertJsonPath('data.mode', 'master')->assertJsonPath('data.may_run_own', true);
        $this->putJson('/api/loyalty/programme', ['mode' => 'own', 'point_value' => 1, 'min_redeem_points' => 50, 'services' => ['flight' => ['earn_percent' => 1, 'max_redeem_percent' => 10]]])
            ->assertOk()->assertJsonPath('data.effective', 'partner');
        $wl->refresh();
        $this->assertSame(100, $this->loyalty->quote($this->booking($cust))['points']); // 10,000 × 1 % / ₹1
        $this->assertSame(50, $this->loyalty->quote($this->booking($cust, 'hotel'))['points']); // default 0.5 %
        $this->assertSame(100, $this->loyalty->quote($this->booking($agentCust))['points']);
        Sanctum::actingAs($cust);
        $b = $this->booking($cust);
        $this->assertSame(1000, $this->getJson("/api/loyalty/bookings/{$b->id}")->json('data.max_points'));
        $this->putJson("/api/loyalty/bookings/{$b->id}", ['points' => 1000])->assertOk()->assertJsonPath('data.total_amount', '9000.00');
        $this->assertSame('partner', $this->getJson('/api/loyalty')->json('data.programme'));

        // Master stops partners running their own: back to ours.
        app(SettingsService::class)->put('loyalty', ['partners_may_run_own' => false]);
        $this->assertSame('master', $this->loyalty->programmeFor($wl->fresh())['owner']);
        Sanctum::actingAs($admin);
        $this->putJson('/api/loyalty/programme', ['mode' => 'own'])->assertStatus(422);

        // The partner switches points off for its site.
        $this->putJson('/api/loyalty/programme', ['mode' => 'off'])->assertOk();
        $this->assertNull($this->loyalty->programmeForUser($cust->fresh()));
        $this->assertNull($this->loyalty->quote($this->booking($cust)));

        // Only the partner's own admin; validation.
        Sanctum::actingAs($this->createUserForTenant($agency, User::ROLE_AGENT));
        $this->getJson('/api/loyalty/programme')->assertForbidden();
        Sanctum::actingAs($admin);
        $this->putJson('/api/loyalty/programme', ['mode' => 'own', 'services' => ['flight' => ['earn_percent' => 50]]])->assertStatus(422);
        $this->putJson('/api/loyalty/programme', ['mode' => 'nonsense'])->assertStatus(422);
    }

    public function test_admin_settings_overview_and_adjustments(): void
    {
        $admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        $c = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'pointsy@example.test', 'name' => 'Points Person']);
        Sanctum::actingAs($admin);

        $r = $this->putJson('/api/admin/settings/loyalty', [
            'point_value' => 0.5, 'expiry_months' => 6, 'earn_delay_days' => 2,
            'services' => ['flight' => ['earn_percent' => 0.3, 'max_redeem_percent' => 15], 'spaceship' => ['earn_percent' => 9]],
            'campaigns' => [['name' => 'Diwali 2x', 'multiplier' => 2, 'services' => ['hotel', 'holiday'], 'starts_on' => '2026-11-01', 'ends_on' => '2026-11-15']],
        ])->assertOk()->json('data');
        $this->assertSame(0.3, (float) $r['services']['flight']['earn_percent']);
        $this->assertSame(15.0, (float) $r['services']['flight']['max_redeem_percent']);
        $this->assertTrue($r['services']['flight']['enabled']);
        $this->assertArrayNotHasKey('spaceship', $r['services']);
        $this->assertSame(0.5, (float) $r['services']['hotel']['earn_percent']);
        $this->assertSame('Diwali 2x', $r['campaigns'][0]['name']);
        // Saving campaigns again replaces the list.
        $this->putJson('/api/admin/settings/loyalty', ['campaigns' => []])->assertOk()->assertJsonPath('data.campaigns', []);

        $this->putJson('/api/admin/settings/loyalty', ['services' => ['flight' => ['earn_percent' => 30]]])->assertStatus(422);
        $this->putJson('/api/admin/settings/loyalty', ['campaigns' => [['name' => 'Bad', 'multiplier' => 2, 'starts_on' => '2026-12-10', 'ends_on' => '2026-12-01']]])->assertStatus(422);
        $this->putJson('/api/admin/settings/loyalty', ['campaigns' => [['name' => 'Huge', 'multiplier' => 50]]])->assertStatus(422);
        $this->putJson('/api/admin/settings/loyalty', ['earn_when' => 'whenever'])->assertStatus(422);

        $this->getJson('/api/admin/loyalty/customers?q=pointsy')->assertOk()->assertJsonPath('data.0.points', 0);
        $this->postJson('/api/admin/loyalty/adjust', ['user_id' => $c->id, 'points' => 500, 'note' => 'Sorry for the delay'])->assertCreated()->assertJsonPath('data.points', 500);
        $this->postJson('/api/admin/loyalty/adjust', ['user_id' => $c->id, 'points' => -600, 'note' => 'Too many'])->assertStatus(422);
        $this->postJson('/api/admin/loyalty/adjust', ['user_id' => $admin->id, 'points' => 10, 'note' => 'Staff'])->assertStatus(422);
        $ov = $this->getJson('/api/admin/loyalty')->assertOk()->json('data');
        $this->assertSame(500, $ov['stats']['outstanding']);
        $this->assertSame(250.0, (float) $ov['stats']['liability']);
        $this->assertSame('pointsy@example.test', $ov['recent'][0]['customer']);

        Sanctum::actingAs($c);
        $this->getJson('/api/admin/loyalty')->assertForbidden();
        $this->postJson('/api/admin/loyalty/adjust', ['user_id' => $c->id, 'points' => 500, 'note' => 'Me'])->assertForbidden();
    }

    public function test_points_used_show_on_reports_and_the_fare_breakdown(): void
    {
        $c = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $this->give($c, 5000);
        $b = $this->loyalty->applyToBooking($this->booking($c), $c, 2000);
        $this->ticket($b);
        $rows = \App\Support\CustomerFare::extraRows($b->fresh());
        $this->assertSame(['label' => 'Loyalty points (2,000)', 'amount' => -500.0], $rows[0]);
    }
}
