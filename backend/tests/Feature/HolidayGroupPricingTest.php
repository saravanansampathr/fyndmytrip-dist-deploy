<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Holiday\Models\HolidayPackagePriceChange;
use App\Domains\Pricing\Models\GroupPriceSlab;
use App\Domains\Suppliers\Models\MarkupRule;
use App\Domains\Suppliers\Services\MarkupService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Database\Seeders\HolidaySamplePackageSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Holiday multi-pricing (fixed, month-wise, seasonal, fixed departures,
 * price history, price adjustments) and group pricing slabs on every
 * service, plus group requests for services other than flights.
 */
class HolidayGroupPricingTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected User $admin;

    protected HolidayPackage $package;

    protected function setUp(): void
    {
        parent::setUp();
        // Pricing tests: holiday GST/TCS on top are covered in Phase1LaunchTest.
        app(\App\Domains\Settings\Services\SettingsService::class)->put('tax', ['holiday_gst' => ['enabled' => false], 'tcs' => ['enabled' => false]]);
        $this->master = $this->createMasterTenant();
        $this->seed(RolePermissionSeeder::class);
        $this->seed(HolidaySamplePackageSeeder::class);
        $this->admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        $this->package = HolidayPackage::query()->where('slug', 'goa-beach-escape-north-south-goa')->firstOrFail();
    }

    protected function day(int $offset): string
    {
        return now()->addDays($offset)->toDateString();
    }

    /** Saves rates through the admin API like the screen does. */
    protected function saveRates(array $rates, string $mode = 'seasonal'): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($this->admin, ['*']);
        $p = $this->package->fresh();

        return $this->putJson("/api/holiday-packages/{$p->id}", [
            'name' => $p->name, 'package_type' => $p->package_type, 'booking_scope' => $p->booking_scope,
            'duration_nights' => $p->duration_nights, 'duration_days' => $p->duration_days,
            'net_price' => (string) $p->net_price, 'markup_percent' => (string) $p->markup_percent,
            'pricing_mode' => $mode, 'rates' => $rates,
        ]);
    }

    protected function quote(string $date, int $adults = 2, ?User $as = null): array
    {
        $as ? Sanctum::actingAs($as, ['*']) : null;

        return $this->postJson("/api/packages/{$this->package->slug}/quote", [
            'travel_date' => $date,
            'travelers' => array_fill(0, $adults, ['occupancy_type' => 'adult_sharing']),
        ])->assertOk()->json('data');
    }

    public function test_month_season_and_departure_rates_price_by_travel_date(): void
    {
        $base = (float) $this->package->sell_price;
        $seasonDay = now()->addDays(40);
        $departure = now()->addDays(45)->toDateString();
        $month = now()->addMonthsNoOverflow(3)->startOfMonth()->addDays(9);

        $this->saveRates([
            ['rate_type' => 'month', 'month' => $month->month, 'adult_sharing_net' => '20000'],
            ['rate_type' => 'season', 'label' => 'Peak', 'start_date' => $seasonDay->copy()->subDays(2)->toDateString(), 'end_date' => $seasonDay->copy()->addDays(10)->toDateString(), 'adult_sharing_net' => '25000', 'markup_percent' => '12'],
            ['rate_type' => 'departure', 'label' => 'Special', 'start_date' => $departure, 'adult_sharing_net' => '22000', 'seats' => 20],
        ])->assertOk()->assertJsonCount(3, 'data.rates');

        // No rate covers the date: the base (fixed) price.
        $this->assertEqualsWithDelta($base * 2, (float) $this->quote($this->day(10))['total_amount'], 0.01);
        // Season (with its own 12% markup).
        $q = $this->quote($seasonDay->toDateString());
        $this->assertEqualsWithDelta(25000 * 1.12 * 2, (float) $q['total_amount'], 0.01);
        $this->assertStringContainsString('Peak', $q['rate']['label']);
        // A departure inside the season beats the season.
        $this->assertEqualsWithDelta(22000 * 1.10 * 2, (float) $this->quote($departure)['total_amount'], 0.01);
        // Month-wise.
        $this->assertEqualsWithDelta(20000 * 1.10 * 2, (float) $this->quote($month->toDateString())['total_amount'], 0.01);

        // Children fall back to the adult rate times the usual factor.
        $child = $this->postJson("/api/packages/{$this->package->slug}/quote", [
            'travel_date' => $month->toDateString(), 'travelers' => [['occupancy_type' => 'child_without_bed']],
        ])->json('data.total_amount');
        $this->assertEqualsWithDelta(20000 * 1.10 * 0.5, (float) $child, 0.01);

        // The booking is charged exactly the quote and records the rate.
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($customer, ['*']);
        $hold = $this->postJson("/api/packages/{$this->package->slug}/bookings", [
            'travel_date' => $seasonDay->toDateString(),
            'travelers' => [['name' => 'A', 'occupancy_type' => 'adult_sharing'], ['name' => 'B', 'occupancy_type' => 'adult_sharing']],
        ])->assertCreated();
        $this->assertEqualsWithDelta(25000 * 1.12 * 2, (float) $hold->json('data.total_amount'), 0.01);
        $this->assertStringContainsString('Peak', $hold->json('data.metadata.rate.label'));
        $booking = Booking::query()->find($hold->json('data.id'));
        $this->assertSame('50000.00', (string) $booking->supplier_net_amount);

        // Package page: date price, month calendar, departures; no net prices.
        $show = $this->getJson("/api/packages/{$this->package->slug}?travel_date={$departure}")->assertOk()
            ->assertJsonMissingPath('data.rates')->assertJsonMissingPath('data.net_price');
        $this->assertEqualsWithDelta(22000 * 1.10, (float) $show->json('data.sell_price'), 0.01);
        $this->assertCount(12, $show->json('data.price_calendar'));
        $this->assertSame($departure, $show->json('data.departures.0.date'));
        $this->assertSame(20, $show->json('data.departures.0.seats_left'));
        // The calendar does not change with the chosen date (it once used the
        // date price as the base for every month).
        $plain = $this->getJson("/api/packages/{$this->package->slug}")->assertOk();
        $this->assertSame($plain->json('data.price_calendar'), $show->json('data.price_calendar'));
        $this->assertSame($plain->json('data.from_price'), $show->json('data.from_price'));
        $this->assertEqualsWithDelta($base, (float) $show->json('data.price_calendar.8.from_price'), 0.01);

        // Search with a date shows that date's price (results == checkout).
        $list = collect($this->getJson("/api/packages?travel_date={$seasonDay->toDateString()}&per_page=50")->json('data'))->firstWhere('slug', $this->package->slug);
        $this->assertEqualsWithDelta(25000 * 1.12, (float) $list['sell_price'], 0.01);
    }

    public function test_brochure_email_and_pdf_show_dated_prices_not_only_the_base(): void
    {
        $dep = $this->day(30);
        $this->saveRates([
            ['rate_type' => 'departure', 'label' => 'Diwali', 'start_date' => $dep, 'adult_sharing_net' => '30000', 'seats' => 12],
        ], 'departures')->assertOk();
        $from = (float) $this->getJson("/api/packages/{$this->package->slug}")->json('data.from_price');
        $this->assertEqualsWithDelta(30000 * 1.10, $from, 0.01); // only the departure is sold

        config(['mail.default' => 'array']);
        $this->postJson("/api/packages/{$this->package->slug}/enquire", ['name' => 'Asha', 'email' => 'asha@example.com'])->assertSuccessful();
        $sent = app('mailer')->getSymfonyTransport()->messages();
        $this->assertNotEmpty($sent);
        $body = $sent->last()->getOriginalMessage()->getTextBody();
        $this->assertStringContainsString('Starts from INR '.number_format($from, 2), $body);
        $this->assertStringContainsString('Departure dates:', $body);
        $this->assertStringContainsString('(12 seats left)', $body);

        $pdf = $this->get("/api/packages/{$this->package->slug}/itinerary.pdf")->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_departures_only_packages_seats_and_stop_sale(): void
    {
        $dep = $this->day(30);
        $closed = $this->day(60);
        $this->saveRates([
            ['rate_type' => 'departure', 'start_date' => $dep, 'adult_sharing_net' => '20000', 'seats' => 3],
            ['rate_type' => 'departure', 'start_date' => $closed, 'adult_sharing_net' => '20000', 'stop_sale' => true],
        ], 'departures')->assertOk();

        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($customer, ['*']);
        $book = fn (string $date, int $n) => $this->postJson("/api/packages/{$this->package->slug}/bookings", [
            'travel_date' => $date, 'travelers' => array_map(fn ($i) => ['name' => "T{$i}", 'occupancy_type' => 'adult_sharing'], range(1, $n)),
        ]);

        $book($this->day(31), 1)->assertStatus(422)->assertJsonValidationErrors('travel_date');
        $book($closed, 1)->assertStatus(422);
        $book($dep, 4)->assertStatus(422)->assertJsonFragment(['Only 3 seats are left on this departure.']);
        $book($dep, 2)->assertCreated();
        $book($dep, 2)->assertStatus(422);
        $book($dep, 1)->assertCreated();
        $q = $this->quote($dep, 1);
        $this->assertFalse($q['available']);
        $this->assertStringContainsString('sold out', $q['unavailable_reason']);
    }

    public function test_price_changes_are_kept_in_history_and_can_be_adjusted(): void
    {
        $this->saveRates([['rate_type' => 'season', 'label' => 'Winter', 'start_date' => $this->day(20), 'end_date' => $this->day(50), 'adult_sharing_net' => '20000']])->assertOk();
        $rate = $this->package->rates()->first();
        $this->saveRates([['id' => $rate->id, 'rate_type' => 'season', 'label' => 'Winter', 'start_date' => $this->day(20), 'end_date' => $this->day(50), 'adult_sharing_net' => '21000']])->assertOk();
        $this->assertSame('21000.00', (string) $rate->fresh()->adult_sharing_net);

        $baseNet = (float) $this->package->fresh()->net_price;
        $this->postJson("/api/holiday-packages/{$this->package->id}/adjust-prices", ['mode' => 'percent', 'value' => 10, 'apply_to' => 'all'])->assertOk();
        $this->assertSame('23100.00', (string) $rate->fresh()->adult_sharing_net);
        $this->assertEqualsWithDelta($baseNet * 1.1, (float) $this->package->fresh()->net_price, 0.01);

        $history = $this->getJson("/api/holiday-packages/{$this->package->id}/price-history")->assertOk()->json('data');
        $labels = array_column($history, 'label');
        $this->assertTrue(collect($labels)->contains(fn ($l) => str_starts_with($l, 'Rate added: Winter')));
        $this->assertTrue(collect($labels)->contains(fn ($l) => str_starts_with($l, 'Rate changed: Winter')));
        $this->assertTrue(collect($labels)->contains(fn ($l) => str_contains($l, 'rates adjusted +10%')));
        $changed = HolidayPackagePriceChange::query()->where('label', 'like', 'Rate changed%')->firstOrFail();
        $this->assertSame('20000.00', $changed->old_values['adult_sharing_net']);
        $this->assertSame('21000.00', $changed->new_values['adult_sharing_net']);
        $this->assertSame($this->admin->id, $changed->user_id);

        // Others cannot read a platform package's history.
        Sanctum::actingAs($this->createUserForTenant($this->createChildTenant($this->master, Tenant::TYPE_AGENT), User::ROLE_AGENT), ['*']);
        $this->getJson("/api/holiday-packages/{$this->package->id}/price-history")->assertForbidden();
    }

    public function test_group_slabs_price_holidays_never_below_cost(): void
    {
        Sanctum::actingAs($this->admin, ['*']);
        $this->postJson('/api/group-pricing', ['name' => 'Group 10+', 'module' => 'holiday', 'min_pax' => 10, 'max_pax' => 19, 'price_type' => 'percent', 'value' => 5])->assertCreated();
        $this->postJson('/api/group-pricing', ['name' => 'Big group', 'module' => 'holiday', 'product_id' => $this->package->id, 'min_pax' => 20, 'price_type' => 'fixed_per_pax', 'value' => 1000])->assertCreated();
        // A set price is refused for supplier-priced services.
        $this->postJson('/api/group-pricing', ['name' => 'x', 'module' => 'flight', 'min_pax' => 10, 'price_type' => 'fixed_per_pax', 'value' => 1000])->assertStatus(422);

        $sell = (float) $this->package->sell_price;
        $net = (float) $this->package->net_price;
        $this->assertEqualsWithDelta($sell * 9, (float) $this->quote($this->day(20), 9)['total_amount'], 0.01);
        $q = $this->quote($this->day(20), 12);
        $this->assertEqualsWithDelta($sell * 12 * 0.95, (float) $q['total_amount'], 0.01);
        $this->assertSame('Group 10+', $q['group_pricing']['name']);
        // ₹1000 per person is far below cost: capped at the supplier net.
        $big = $this->quote($this->day(20), 20);
        $this->assertEqualsWithDelta($net * 20, (float) $big['total_amount'], 0.01);

        // Offers are public and show on the package page.
        $this->getJson("/api/group-pricing/offers?module=holiday&product_id={$this->package->id}")->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/packages/{$this->package->slug}")->assertJsonPath('data.group_offers.0.size_label', '10–19 travellers');

        // Booking: catalogue margin goes down, commission/GST read the booking.
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        app(WalletService::class)->credit($this->walletFor($customer), '900000.00', WalletLedgerEntry::REF_TOPUP);
        Sanctum::actingAs($customer, ['*']);
        $hold = $this->postJson("/api/packages/{$this->package->slug}/bookings", [
            'travel_date' => $this->day(20),
            'travelers' => array_map(fn ($i) => ['name' => "T{$i}", 'occupancy_type' => 'adult_sharing'], range(1, 12)),
        ])->assertCreated();
        $this->assertEqualsWithDelta($sell * 12 * 0.95, (float) $hold->json('data.total_amount'), 0.01);
        $this->assertSame('5% off', $hold->json('data.metadata.group_pricing.offer'));
        $b = Booking::query()->find($hold->json('data.id'));
        $this->assertEqualsWithDelta((float) $b->gross_amount - (float) $b->supplier_net_amount, (float) $b->markup_amount, 0.01);
        $this->confirmViaWallet('/api/holiday-bookings/'.$b->id.'/confirm', $b->id)->assertOk();
        $this->get("/api/bookings/{$b->id}/invoice.pdf")->assertOk();
        $this->getJson('/api/my-bookings')->assertOk()->assertJsonPath('data.0.id', $b->id);
    }

    public function test_group_slabs_on_supplier_services_come_out_of_the_margin(): void
    {
        MarkupRule::withoutTenantScope()->create([
            'tenant_id' => $this->master->id, 'module' => 'all', 'rule_type' => MarkupRule::TYPE_PERCENTAGE,
            'config' => ['percentage' => '10'], 'applies_to_role' => MarkupRule::ROLE_ALL,
        ]);
        GroupPriceSlab::query()->create(['tenant_id' => $this->master->id, 'name' => 'Bus group', 'module' => 'bus', 'min_pax' => 10, 'price_type' => 'flat_per_pax', 'value' => 50]);
        GroupPriceSlab::query()->create(['tenant_id' => $this->master->id, 'name' => 'Any group', 'module' => 'all', 'min_pax' => 15, 'price_type' => 'percent', 'value' => 50]);
        $svc = app(MarkupService::class);

        $small = $svc->applyMarkup($this->master, 'bus', 'b2c', '9000.00', ['passenger_count' => 9, 'user' => null]);
        $this->assertSame('900.00', $small['markup_amount']);
        $this->assertArrayNotHasKey('group_pricing', $small);

        $group = $svc->applyMarkup($this->master, 'bus', 'b2c', '10000.00', ['passenger_count' => 10, 'user' => null]);
        $this->assertSame('500.00', $group['markup_amount']); // 1000 margin - 10 x 50
        $this->assertSame('10500.00', $group['gross_amount']);
        $this->assertSame('500.00', $group['group_pricing']['saving']);

        // 50% off a flight is capped at the margin: never below the airline fare.
        $flight = $svc->applyMarkup($this->master, 'flight', 'b2c', '15000.00', ['passenger_count' => 15, 'user' => null]);
        $this->assertSame('0.00', $flight['markup_amount']);
        $this->assertSame('15000.00', $flight['gross_amount']);

        // Per-person result price for a party of 15 adds up to the booking price.
        $perAdult = $svc->applyMarkup($this->master, 'flight', 'b2c', '1000.00', ['passenger_count' => 1, 'share_booking_fee_over' => 15, 'user' => null]);
        $this->assertSame('1000.00', $perAdult['gross_amount']);

        // A partner's own slab beats the master's.
        $wl = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL);
        GroupPriceSlab::query()->create(['tenant_id' => $wl->id, 'name' => 'WL', 'module' => 'bus', 'min_pax' => 10, 'price_type' => 'percent', 'value' => 1]);
        $wlPrice = $svc->applyMarkup($wl, 'bus', 'b2c', '10000.00', ['passenger_count' => 10, 'user' => null]);
        $this->assertSame('WL', $wlPrice['group_pricing']['name']);
    }

    public function test_visa_group_price_and_group_requests_for_other_services(): void
    {
        $this->seed(\Database\Seeders\VisaSampleProductSeeder::class);
        GroupPriceSlab::query()->create(['tenant_id' => $this->master->id, 'name' => 'Visa group', 'module' => 'visa', 'min_pax' => 10, 'price_type' => 'flat_per_pax', 'value' => 100]);
        $agentTenant = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        $agent = $this->createUserForTenant($agentTenant, User::ROLE_AGENT);
        Sanctum::actingAs($agent, ['*']);

        $product = $this->getJson('/api/visa?q=Thailand')->json('data.0');
        $this->assertSame('Visa group', $product['group_offers'][0]['name']);
        $hold = $this->postJson("/api/visa/{$product['id']}/applications", [
            'travel_date' => $this->day(30),
            'applicants' => array_map(fn ($i) => ['name' => "A{$i}", 'passport_number' => "Z{$i}000000", 'passport_expiry_date' => now()->addYears(5)->toDateString()], range(1, 10)),
        ])->assertCreated();
        $this->assertSame('1000.00', $hold->json('data.metadata.group_pricing.saving'));

        // Group request for a holiday package: the team gets a suggested quote.
        $req = $this->postJson('/api/group-bookings', [
            'module' => 'holiday', 'trip_type' => 'round_trip', 'product_ref' => $this->package->slug,
            'origin' => 'Chennai', 'destination' => 'Goa', 'depart_date' => $this->day(30), 'return_date' => $this->day(34),
            'passenger_count' => 25, 'contact_name' => 'Agent', 'contact_email' => 'a@example.test', 'contact_phone' => '9999999999',
        ])->assertCreated()->assertJsonPath('data.module', 'holiday')->assertJsonPath('data.product_name', $this->package->name);
        $this->assertNotNull($req->json('data.suggested_quote.total'));
        $this->assertStringStartsWith('Holiday package: ', $req->json('data.summary'));

        // Bus groups take a place name, not an airport code.
        $this->postJson('/api/group-bookings', [
            'module' => 'bus', 'trip_type' => 'one_way', 'origin' => 'Chennai', 'destination' => 'Bengaluru', 'depart_date' => $this->day(10),
            'passenger_count' => 40, 'contact_name' => 'Agent', 'contact_email' => 'a@example.test', 'contact_phone' => '9999999999',
        ])->assertCreated();

        // Staff quote with price lines (adults, children, single rooms).
        Sanctum::actingAs($this->admin, ['*']);
        $id = $req->json('data.id');
        $quoted = $this->postJson("/api/group-bookings/{$id}/quote", [
            'quote_lines' => [['label' => 'Adult twin sharing', 'quantity' => 20, 'unit_price' => 21000], ['label' => 'Child with bed', 'quantity' => 5, 'unit_price' => 15000]],
            'deposit_amount' => 100000, 'fare_hold_expires_at' => $this->day(5), 'name_list_deadline' => $this->day(15),
        ])->assertOk();
        $this->assertSame('495000.00', $quoted->json('data.quoted_total_fare'));
        $this->assertSame('19800.00', $quoted->json('data.quoted_fare_per_pax'));
        $this->assertSame('total', $quoted->json('data.pricing_basis'));
        $this->assertCount(2, $quoted->json('data.quote_lines'));
        $this->getJson('/api/group-bookings?module=bus')->assertJsonCount(1, 'data');
    }

    public function test_only_margin_managers_change_group_prices(): void
    {
        $agentTenant = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        Sanctum::actingAs($this->createUserForTenant($this->master, User::ROLE_CUSTOMER), ['*']);
        $this->getJson('/api/group-pricing')->assertForbidden();
        $this->postJson('/api/group-pricing', ['name' => 'x', 'module' => 'bus', 'min_pax' => 10, 'price_type' => 'percent', 'value' => 5])->assertForbidden();

        $agent = $this->createUserForTenant($agentTenant, User::ROLE_AGENT);
        Sanctum::actingAs($agent, ['*']);
        $own = $this->postJson('/api/group-pricing', ['name' => 'Mine', 'module' => 'bus', 'min_pax' => 10, 'price_type' => 'percent', 'value' => 5, 'tenant_id' => $this->master->id])
            ->assertCreated()->json('data');
        $this->assertSame($agentTenant->id, $own['tenant_id']);
        $masterSlab = GroupPriceSlab::query()->create(['tenant_id' => $this->master->id, 'name' => 'M', 'module' => 'bus', 'min_pax' => 10, 'price_type' => 'percent', 'value' => 5]);
        $this->putJson("/api/group-pricing/{$masterSlab->id}", ['name' => 'hack', 'module' => 'bus', 'min_pax' => 10, 'price_type' => 'percent', 'value' => 50])->assertForbidden();
        $this->assertCount(1, $this->getJson('/api/group-pricing')->json('data'));
        $preview = $this->postJson('/api/group-pricing/preview', ['module' => 'bus', 'group_size' => 12, 'price_per_person' => 1000, 'cost_per_person' => 900])->assertOk();
        $this->assertSame('600.00', $preview->json('data.saving'));
    }
}
