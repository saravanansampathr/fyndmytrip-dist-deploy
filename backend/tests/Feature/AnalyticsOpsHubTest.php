<?php

namespace Tests\Feature;

use App\Domains\Automation\Services\InsightMath;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\GroupBookingRequest;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Analytics & operations hub: the analytics overview (filters, date
 * presets, KPIs vs previous period, funnel, flow, insights), global search
 * and the Group desk over group requests for every service, all scoped to
 * what each login may see. Holiday pricing and automations are covered by
 * HolidayGroupPricingTest and AiAutomationTest.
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

    public function test_group_desk_lists_group_requests_for_every_service_with_stages_and_scope(): void
    {
        $agent = $this->createUserForTenant($this->partner, User::ROLE_AGENT);
        $mk = fn (Tenant $t, User $u, array $over) => GroupBookingRequest::withoutTenantScope()->create(array_merge([
            'tenant_id' => $t->id, 'requested_by_user_id' => $u->id, 'module' => 'flight', 'trip_type' => 'one_way', 'origin' => 'MAA', 'destination' => 'DEL',
            'depart_date' => now()->addDays(30)->toDateString(), 'passenger_count' => 12, 'contact_name' => 'Kiran', 'contact_email' => 'kiran@sun.test', 'contact_phone' => '9800000000',
        ], $over));
        $visa = $mk($this->partner, $agent, ['module' => 'visa', 'origin' => null, 'destination' => 'Dubai', 'product_name' => 'UAE 30-day tourist visa', 'passenger_count' => 20]);
        $bus = $mk($this->partner, $agent, ['module' => 'bus', 'origin' => 'Chennai', 'destination' => 'Madurai', 'contact_name' => 'Meena']);
        $bus->forceFill(['status' => GroupBookingRequest::STATUS_QUOTED, 'quoted_total_fare' => '36000.00'])->save();
        $mk($this->partner, $agent, ['status' => GroupBookingRequest::STATUS_FINALIZED]);
        $mk($this->other, $this->otherAdmin, ['module' => 'cab', 'origin' => 'Delhi', 'destination' => 'Agra']);

        Sanctum::actingAs($this->partnerAdmin, ['*']);
        $desk = $this->getJson('/api/group-desk?range=last_30&per_page=25')->assertOk()->json();
        $this->assertSame(3, $desk['meta']['total'], 'another partner\'s request stays hidden');
        $this->assertEquals(['new' => 1, 'quoted' => 1, 'confirmed' => 1], $desk['meta_extra']['stages']);
        $row = collect($desk['data'])->firstWhere('id', $visa->id);
        $this->assertSame('visa', $row['module']);
        $this->assertSame('Sun Travels', $row['account']);
        $this->assertSame('/group-bookings?open='.$visa->id, $row['link']);
        $this->assertStringContainsString('UAE 30-day tourist visa', $row['title']);
        $this->assertSame(1, $this->getJson('/api/group-desk?module=bus')->json('meta.total'));
        $this->assertSame(1, $this->getJson('/api/group-desk?status=quoted')->json('meta.total'));
        $this->assertSame(1, $this->getJson('/api/group-desk?q=meena')->json('meta.total'));
        $this->assertSame(0, $this->getJson('/api/group-desk?module=hotel')->json('meta.total'));

        // An agent sees only the requests they made.
        $mk($this->partner, $this->partnerAdmin, ['module' => 'holiday', 'destination' => 'Bali']);
        Sanctum::actingAs($agent, ['*']);
        $this->assertSame(3, $this->getJson('/api/group-desk')->json('meta.total'));

        // Global search finds a group request by its place, in scope.
        Sanctum::actingAs($this->partnerAdmin, ['*']);
        $g = collect($this->getJson('/api/admin/search?q=Madurai')->json('data.groups'))->firstWhere('type', 'groups');
        $this->assertSame('/group-bookings?open='.$bus->id, $g['items'][0]['link']);
        $this->assertNull(collect($this->getJson('/api/admin/search?q=Agra')->json('data.groups'))->firstWhere('type', 'groups'));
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
