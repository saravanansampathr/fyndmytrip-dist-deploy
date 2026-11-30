<?php

namespace Tests\Feature;

use App\Domains\Automation\Models\AutomationRule;
use App\Domains\Automation\Models\AutomationRun;
use App\Domains\Automation\Services\InsightMath;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\GroupEnquiry;
use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Reporting\Models\FraudFlag;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Database\Seeders\HolidaySamplePackageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Analytics & operations hub: the analytics overview (filters, date
 * presets, KPIs vs previous period, funnel, flow, insights), global search,
 * holiday seasonal pricing, group requests for every service with the
 * Group desk, and booking automations (AI risk flag, auto-cancel, once
 * per booking), all scoped to what each login may see.
 */
class AnalyticsOpsHubTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected Tenant $partner;

    protected Tenant $other;

    protected User $staff;

    protected User $partnerAdmin;

    protected User $otherAdmin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->partner = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Sun Travels', 'subdomain' => 'sun']);
        $this->other = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Moon Trips', 'subdomain' => 'moon']);
        $this->staff = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        $this->partnerAdmin = $this->createUserForTenant($this->partner, User::ROLE_PARTNER_ADMIN);
        $this->otherAdmin = $this->createUserForTenant($this->other, User::ROLE_PARTNER_ADMIN);
    }

    protected function booking(Tenant $tenant, array $over = []): Booking
    {
        $b = Booking::withoutTenantScope()->create(array_merge([
            'tenant_id' => $tenant->id, 'created_by_user_id' => $this->staff->id, 'module' => 'flight', 'status' => Booking::STATUS_TICKETED,
            'channel' => Booking::CHANNEL_DIRECT, 'supplier_code' => 'MOCKAIR', 'gross_amount' => '5000.00', 'supplier_net_amount' => '4500.00',
            'markup_amount' => '300.00', 'commission_amount' => '0.00', 'discount_amount' => '0.00', 'currency' => 'INR', 'total_amount' => '5000.00', 'passenger_count' => 1,
            'contact_email' => 'traveller@example.com', 'travel_date_start' => now()->addDays(20)->toDateString(),
        ], array_diff_key($over, ['created_at' => 1])));
        if (isset($over['created_at'])) {
            $b->forceFill(['created_at' => $over['created_at'], 'updated_at' => $over['created_at']])->saveQuietly();
        }

        return $b;
    }

    public function test_overview_counts_paid_sales_compares_previous_period_and_filters(): void
    {
        $this->booking($this->partner);
        $this->booking($this->partner, ['module' => 'hotel', 'total_amount' => '8000.00', 'supplier_code' => 'MOCKHOTEL']);
        $this->booking($this->partner, ['status' => Booking::STATUS_HELD, 'total_amount' => '9999.00']);
        $this->booking($this->partner, ['status' => Booking::STATUS_FAILED, 'supplier_code' => 'BADAIR']);
        $this->booking($this->other, ['total_amount' => '7000.00']);
        $this->booking($this->partner, ['created_at' => now()->subDays(40)]); // previous period

        Sanctum::actingAs($this->staff, ['*']);
        $d = $this->getJson('/api/analytics/overview?range=last_30')->assertOk()->json('data');
        $kpi = collect($d['kpis'])->keyBy('key');
        $this->assertEquals(20000, $kpi['sales']['value'], 'held and failed do not count as sales');
        $this->assertEquals(3, $kpi['bookings']['value']);
        $this->assertEquals(5000, $kpi['sales']['prev']);
        $this->assertEquals(300, $kpi['sales']['change_pct']);
        $this->assertSame('day', $d['range']['grain']);
        $this->assertCount(30, $d['series']);
        $this->assertCount(14, $d['forecast']['sales']);
        $this->assertSame(5, collect($d['funnel'])->firstWhere('step', 'Bookings started')['count']);
        $this->assertSame(3, collect($d['funnel'])->firstWhere('step', 'Paid')['count']);
        $this->assertNotEmpty($d['flow']);
        $this->assertSame(1, collect($d['by_status'])->firstWhere('status', 'held')['count']);
        $this->assertSame(1, collect($d['by_supplier'])->firstWhere('key', 'BADAIR')['failed']);
        $this->assertCount(7, $d['heatmap']);
        $this->assertNotEmpty($d['insights']);

        // Per-service view and supplier/channel filters.
        $h = $this->getJson('/api/analytics/overview?range=last_30&module=hotel')->json('data');
        $this->assertEquals(8000, collect($h['kpis'])->firstWhere('key', 'sales')['value']);
        $s = $this->getJson('/api/analytics/overview?range=last_90&supplier=MOCKAIR')->json('data');
        $this->assertEquals(17000, collect($s['kpis'])->firstWhere('key', 'sales')['value']);
        $this->assertSame('week', $this->getJson('/api/analytics/overview?range=last_180')->json('data.range.grain'));
        $this->assertSame('month', $this->getJson('/api/analytics/overview?range=last_365')->json('data.range.grain'));
        $c = $this->getJson('/api/analytics/overview?range=custom&from='.now()->subDays(45)->toDateString().'&to='.now()->subDays(35)->toDateString())->json('data');
        $this->assertEquals(5000, collect($c['kpis'])->firstWhere('key', 'sales')['value']);

        // A partner sees only its own accounts and cannot pick another.
        Sanctum::actingAs($this->partnerAdmin, ['*']);
        $p = $this->getJson('/api/analytics/overview?range=last_30')->assertOk()->json('data');
        $this->assertEquals(13000, collect($p['kpis'])->firstWhere('key', 'sales')['value']);
        $this->getJson('/api/analytics/overview?tenant_id='.$this->other->id)->assertForbidden();
    }

    public function test_global_search_finds_bookings_people_and_stays_in_scope(): void
    {
        $mine = $this->booking($this->partner, ['contact_email' => 'priya@sun.test']);
        $theirs = $this->booking($this->other, ['contact_email' => 'priya@moon.test']);

        Sanctum::actingAs($this->partnerAdmin, ['*']);
        $groups = collect($this->getJson('/api/admin/search?q=priya')->assertOk()->json('data.groups'))->keyBy('type');
        $ids = collect($groups['bookings']['items'])->pluck('id');
        $this->assertTrue($ids->contains($mine->id));
        $this->assertFalse($ids->contains($theirs->id));
        $this->assertSame([], $this->getJson('/api/admin/search?q=p')->json('data.groups'));

        Sanctum::actingAs($this->staff, ['*']);
        $groups = collect($this->getJson('/api/admin/search?q='.$theirs->booking_code)->json('data.groups'))->keyBy('type');
        $this->assertSame($theirs->id, $groups['bookings']['items'][0]['id']);
        $this->assertNotEmpty(collect($this->getJson('/api/admin/search?q=Sun Travels')->json('data.groups'))->firstWhere('type', 'accounts'));
    }

    public function test_holiday_package_month_and_date_prices_drive_quote_and_booking(): void
    {
        $this->seed(HolidaySamplePackageSeeder::class);
        $pkg = HolidayPackage::query()->where('slug', 'goa-beach-escape-north-south-goa')->firstOrFail();
        $base = (float) $pkg->priceForOccupancy('adult_sharing')['sell_price'];
        $peakMonth = now()->addMonths(2);
        $festival = now()->addMonths(4)->startOfMonth()->addDays(9);

        Sanctum::actingAs($this->partnerAdmin, ['*']);
        $this->putJson("/api/holiday-packages/{$pkg->id}/rates", ['pricing_mode' => 'seasonal', 'rates' => []])->assertForbidden();

        Sanctum::actingAs($this->staff, ['*']);
        $this->putJson("/api/holiday-packages/{$pkg->id}/rates", ['pricing_mode' => 'seasonal', 'rates' => [
            ['label' => 'Bad', 'rate_type' => 'dates', 'date_from' => '2027-01-10', 'date_to' => '2027-01-01', 'adjustment' => 'percent', 'adjustment_value' => 5],
        ]])->assertStatus(422);
        $res = $this->putJson("/api/holiday-packages/{$pkg->id}/rates", ['pricing_mode' => 'seasonal', 'rates' => [
            ['label' => 'Peak', 'rate_type' => 'month', 'months' => [$peakMonth->month], 'adjustment' => 'percent', 'adjustment_value' => 20],
            ['label' => 'Monsoon offer', 'rate_type' => 'month', 'months' => [now()->addMonths(4)->month], 'adjustment' => 'amount', 'adjustment_value' => -1000],
            ['label' => 'Festival week', 'rate_type' => 'dates', 'date_from' => $festival->toDateString(), 'date_to' => $festival->copy()->addDays(6)->toDateString(),
                'adjustment' => 'price', 'prices' => ['adult_sharing' => 30000]],
        ]])->assertOk()->json('data');
        $this->assertSame('seasonal', $res['pricing_mode']);
        $this->assertCount(3, $res['rates']);
        $this->assertCount(12, $res['calendar']['months']);
        $this->assertCount(1, $res['calendar']['ranges']);

        $pkg->refresh();
        $peak = (float) $pkg->priceForOccupancy('adult_sharing', $peakMonth->copy()->day(15)->toDateString())['sell_price'];
        $this->assertEqualsWithDelta($base * 1.2, $peak, 0.02, 'month rate +20%');
        $fest = $pkg->priceForOccupancy('adult_sharing', $festival->copy()->addDay()->toDateString());
        $this->assertSame('Festival week', $fest['season']['label'], 'a date range beats its month');
        $this->assertSame('30000.00', $fest['net_price']);
        $child = $pkg->priceForOccupancy('child_without_bed', $festival->copy()->addDay()->toDateString());
        $this->assertSame('15000.00', $child['net_price'], 'child derived from the season adult price');
        $offMonth = $festival->copy()->addDays(10)->toDateString();
        $this->assertEqualsWithDelta($base - 1000, (float) $pkg->priceForOccupancy('adult_sharing', $offMonth)['sell_price'], 0.02);

        // Quote and the booking both use the travel date's price.
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($customer, ['*']);
        $q1 = (float) $this->postJson("/api/packages/{$pkg->slug}/quote", ['travelers' => [['occupancy_type' => 'adult_sharing']]])->json('data.total_amount');
        $q2 = $this->postJson("/api/packages/{$pkg->slug}/quote", ['travel_date' => $peakMonth->copy()->day(15)->toDateString(), 'travelers' => [['occupancy_type' => 'adult_sharing']]])->json('data');
        $this->assertGreaterThan($q1, (float) $q2['total_amount']);
        $this->assertSame('Peak', $q2['season']);
        $hold = $this->postJson("/api/packages/{$pkg->slug}/bookings", ['travel_date' => $peakMonth->copy()->day(15)->toDateString(),
            'travelers' => [['name' => 'Asha Rao', 'occupancy_type' => 'adult_sharing']]])->assertCreated();
        $this->assertEqualsWithDelta((float) $q2['total_amount'], (float) $hold->json('data.total_amount'), 0.01);

        $cal = $this->getJson("/api/packages/{$pkg->slug}/price-calendar")->assertOk()->json('data');
        $this->assertCount(12, $cal['months']);
        $this->assertNotNull($cal['cheapest_month']);

        // Back to one fixed price: seasons are ignored.
        Sanctum::actingAs($this->staff, ['*']);
        $this->putJson("/api/holiday-packages/{$pkg->id}/rates", ['pricing_mode' => 'fixed', 'rates' => $res['rates']])->assertOk();
        $this->assertEqualsWithDelta($base, (float) $pkg->fresh()->priceForOccupancy('adult_sharing', $peakMonth->copy()->day(15)->toDateString())['sell_price'], 0.01);
    }

    public function test_group_request_for_any_service_runs_request_quote_accept_confirm_on_the_desk(): void
    {
        $agent = $this->createUserForTenant($this->partner, User::ROLE_AGENT);
        Sanctum::actingAs($agent, ['*']);
        $this->postJson('/api/group-enquiries', ['module' => 'bus', 'travel_date' => now()->addDays(10)->toDateString(), 'adults' => 1, 'contact_name' => 'Solo'])->assertStatus(422);
        $id = $this->postJson('/api/group-enquiries', [
            'module' => 'visa', 'destination' => 'Dubai', 'travel_date' => now()->addDays(30)->toDateString(),
            'adults' => 18, 'children' => 2, 'contact_name' => 'Kiran', 'contact_email' => 'kiran@sun.test',
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/group-enquiries/{$id}/quote", ['quoted_per_person' => 5000, 'quote_valid_until' => now()->addDays(5)->toDateString()])->assertForbidden();

        Sanctum::actingAs($this->otherAdmin, ['*']);
        $this->getJson("/api/group-enquiries/{$id}")->assertForbidden();

        Sanctum::actingAs($this->partnerAdmin, ['*']);
        $q = $this->postJson("/api/group-enquiries/{$id}/quote", ['quoted_per_person' => 5000, 'quote_valid_until' => now()->addDays(5)->toDateString()])->assertOk()->json('data');
        $this->assertEquals(100000, $q['quoted_total']);

        Sanctum::actingAs($agent, ['*']);
        $this->postJson("/api/group-enquiries/{$id}/accept")->assertOk()->assertJsonPath('data.status', 'accepted');

        Sanctum::actingAs($this->staff, ['*']);
        $this->postJson("/api/group-enquiries/{$id}/confirm", ['booking_reference' => 'VISA-GRP-1'])->assertOk()->assertJsonPath('data.status', 'confirmed');
        $this->assertCount(4, GroupEnquiry::find($id)->history);

        $desk = $this->getJson('/api/group-desk?range=last_30&per_page=25')->assertOk()->json();
        $this->assertSame(1, $desk['meta']['total']);
        $this->assertSame('confirmed', $desk['data'][0]['stage']);
        $this->assertSame('Sun Travels', $desk['data'][0]['account']);
        $this->assertSame(0, $this->getJson('/api/group-desk?module=flight')->json('meta.total'));
        $this->assertSame(1, $this->getJson('/api/group-desk?q=kiran')->json('meta.total'));
    }

    public function test_automations_flag_risky_bookings_cancel_holds_once_and_stay_scoped(): void
    {
        $risky = $this->booking($this->partner, ['status' => Booking::STATUS_CONFIRMED, 'contact_email' => 'x@mailinator.com',
            'travel_date_start' => now()->toDateString(), 'is_international' => true, 'passenger_count' => 8]);
        $safe = $this->booking($this->partner);
        $hold = $this->booking($this->partner, ['status' => Booking::STATUS_HELD, 'module' => 'bus', 'created_at' => now()->subHours(3)]);

        Sanctum::actingAs($this->partnerAdmin, ['*']);
        $tpl = $this->getJson('/api/automations')->assertOk()->json('data');
        $this->assertNotEmpty($tpl['templates']);
        $this->assertNotEmpty($tpl['system']);
        $this->postJson('/api/automations', ['name' => 'x', 'trigger' => 'booking_failed', 'action' => 'auto_cancel_hold'])->assertStatus(422);
        $flag = $this->postJson('/api/automations', ['name' => 'Risk', 'trigger' => 'high_risk', 'conditions' => ['threshold' => 50], 'action' => 'flag_review'])->assertCreated()->json('data.id');
        $cancel = $this->postJson('/api/automations', ['name' => 'Release', 'trigger' => 'hold_expiring', 'conditions' => ['minutes' => 60], 'action' => 'auto_cancel_hold'])->assertCreated()->json('data.id');

        $preview = $this->postJson("/api/automations/{$flag}/preview")->assertOk()->json('data');
        $this->assertSame(1, $preview['count']);
        $this->assertSame($risky->id, $preview['matches'][0]['id']);
        $this->assertSame(0, AutomationRun::count(), 'preview changes nothing');

        $this->postJson('/api/automations/run')->assertOk()->assertJsonPath('data.actions', 2);
        $this->assertTrue(FraudFlag::query()->where('subject_id', $risky->id)->exists());
        $this->assertFalse(FraudFlag::query()->where('subject_id', $safe->id)->exists());
        $this->assertSame(Booking::STATUS_CANCELLED, $hold->fresh()->status);
        $this->postJson('/api/automations/run')->assertOk()->assertJsonPath('data.actions', 0);
        $this->assertSame(2, $this->getJson('/api/automations/runs')->json('total'));

        Sanctum::actingAs($this->otherAdmin, ['*']);
        $this->putJson("/api/automations/{$flag}", ['is_active' => false])->assertForbidden();
        $this->assertSame(0, $this->getJson('/api/automations/runs')->json('total'));
        $customer = $this->createUserForTenant($this->partner, User::ROLE_CUSTOMER);
        Sanctum::actingAs($customer, ['*']);
        $this->getJson('/api/automations')->assertForbidden();
        $this->assertTrue(AutomationRule::find($cancel)->is_active);
    }

    public function test_forecast_and_anomaly_maths(): void
    {
        $f = InsightMath::forecast([10, 12, 14, 16, 18, 20, 22], 3);
        $this->assertEqualsWithDelta(24, $f[0], 0.01);
        $this->assertEqualsWithDelta(28, $f[2], 0.01);
        $this->assertGreaterThan(2, InsightMath::zLast([5, 6, 5, 4, 5, 6, 5, 5, 30]));
        $this->assertNull(InsightMath::zLast([1, 2]));
        $this->assertSame(50.0, InsightMath::pctChange(150, 100));
    }
}
