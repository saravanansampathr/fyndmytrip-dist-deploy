<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Suppliers\Models\MarkupRule;
use App\Domains\Suppliers\Services\MarkupService;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * TripJack comparison, release gaps-4 (Dec 31 2026): ready-made staff roles, own-bookings
 * scope and a daily booking limit per login, a code to confirm a new login, GSTIN / PAN /
 * legal name locked after verification, and per-traveller margin by traveller type.
 */
class PartnerStaffControlsTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected Tenant $agency;

    protected User $owner;

    protected User $admin;

    protected User $counter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->owner = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        $this->agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        $this->admin = $this->createUserForTenant($this->agency, User::ROLE_AGENT, ['email' => 'boss@agency.test']);
        $this->counter = $this->createUserForTenant($this->agency, User::ROLE_STAFF_USER, ['email' => 'desk@agency.test']);
    }

    protected function as(User $user): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user->fresh(), ['*']);

        return $this;
    }

    protected function booking(User $by, string $gross = '5000.00', string $status = Booking::STATUS_HELD): Booking
    {
        return Booking::create(['tenant_id' => $this->agency->id, 'created_by_user_id' => $by->id, 'module' => Booking::MODULE_FLIGHT,
            'supplier_code' => 'MOCKAIR', 'gross_amount' => $gross, 'supplier_net_amount' => $gross, 'status' => $status,
            'travel_date_start' => now()->addDays(5)->toDateString()]);
    }

    public function test_sub_role_sets_rights_and_own_bookings_scope(): void
    {
        $this->as($this->admin)->getJson('/api/partner-staff')->assertOk()->assertJsonPath('meta.roles.0.key', 'accounts');
        $this->as($this->admin)->putJson("/api/partner-staff/{$this->admin->id}", ['sub_role' => 'accounts'])->assertForbidden();
        $this->as($this->admin)->putJson("/api/partner-staff/{$this->counter->id}", ['sub_role' => 'counter_own'])->assertOk()
            ->assertJsonPath('data.bookings_scope', 'own');
        $this->assertSame('own', $this->counter->fresh()->bookings_scope);

        $this->booking($this->admin);
        $this->booking($this->counter);
        $this->as($this->counter)->getJson('/api/my-bookings')->assertOk()->assertJsonCount(1, 'data');
        $this->as($this->counter)->getJson('/api/booking-finder')->assertOk()->assertJsonCount(1, 'data');
        $this->as($this->admin)->getJson('/api/my-bookings')->assertOk()->assertJsonCount(2, 'data');

        $this->as($this->admin)->putJson("/api/partner-staff/{$this->counter->id}", ['sub_role' => 'counter_quotes'])->assertOk();
        $this->assertFalse($this->counter->fresh()->hasPermission('booking.create'));

        $stranger = $this->createUserForTenant($this->createChildTenant($this->master, Tenant::TYPE_AGENT), User::ROLE_AGENT);
        $this->as($stranger)->putJson("/api/partner-staff/{$this->counter->id}", ['sub_role' => 'accounts'])->assertForbidden();
    }

    public function test_daily_booking_limit_stops_the_booking_that_goes_over(): void
    {
        $this->as($this->admin)->putJson("/api/partner-staff/{$this->counter->id}", ['daily_booking_limit' => 8000])->assertOk();
        $this->booking($this->counter, '5000.00');
        $this->booking($this->counter, '9000.00', Booking::STATUS_CART); // a cart doesn't count
        try {
            $this->booking($this->counter, '4000.00');
            $this->fail('The limit did not stop the booking.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertStringContainsString('₹8,000.00 a day', $e->getMessage());
        }
        $this->booking($this->counter, '3000.00'); // exactly up to the limit is fine
        $this->booking($this->admin, '50000.00'); // the admin has no limit
        $this->as($this->admin)->getJson('/api/partner-staff')->assertOk()->assertJsonFragment(['booked_today' => '8000.00']);
    }

    public function test_partner_admin_adds_a_login_only_with_the_emailed_code(): void
    {
        Mail::fake();
        $body = ['name' => 'New Desk', 'email' => 'new@agency.test', 'role' => User::ROLE_STAFF_USER];
        $this->as($this->admin)->postJson("/api/tenants/{$this->agency->id}/users", $body)->assertStatus(422)->assertJsonPath('verification_code_required', true);
        $this->as($this->admin)->postJson("/api/tenants/{$this->agency->id}/users", $body + ['verification_code' => '000000'])->assertStatus(422);
        $this->assertFalse(User::query()->where('email', 'new@agency.test')->exists());

        // The real code is only in the email; stand in a known one the way the server stores it.
        \Illuminate\Support\Facades\Cache::put('add-user-code:'.$this->admin->id, ['hash' => hash('sha256', '123456|'.$this->admin->id), 'tries' => 1], now()->addMinutes(10));
        $this->as($this->admin)->postJson("/api/tenants/{$this->agency->id}/users", $body + ['verification_code' => '123456'])->assertCreated();

        // FyndMyTrip staff are not asked.
        $this->as($this->owner)->postJson("/api/tenants/{$this->agency->id}/users", ['name' => 'Other', 'email' => 'other@agency.test', 'role' => User::ROLE_STAFF_USER])->assertCreated();
    }

    public function test_gstin_must_be_real_carry_the_pan_and_locks_after_verification(): void
    {
        // A white-label admin saves its own details on Website & branding.
        $wl = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL);
        $wlAdmin = $this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN);
        $wl->forceFill(['pan' => 'ABCDE1234F', 'business_registration_no' => null])->save();
        $url = "/api/tenants/{$wl->id}/whitelabel";
        $this->as($wlAdmin)->putJson($url, ['business_registration_no' => '12345'])->assertStatus(422);
        $this->as($wlAdmin)->putJson($url, ['business_registration_no' => '33ZZZZZ9999Z1Z5'])->assertStatus(422); // another PAN
        $this->as($wlAdmin)->putJson($url, ['business_registration_no' => '33abcde1234f1z5'])->assertOk();
        $this->assertSame('33ABCDE1234F1Z5', $wl->fresh()->business_registration_no);
        // Now set: locked for the partner, still changeable by FyndMyTrip staff.
        $this->as($wlAdmin)->putJson($url, ['business_registration_no' => '29ABCDE1234F1Z9'])->assertStatus(422);
        $this->as($wlAdmin)->putJson($url, ['pan' => 'ZZZZZ9999Z'])->assertStatus(422);
        $this->as($wlAdmin)->putJson($url, ['business_registration_no' => '33ABCDE1234F1Z5', 'support_phone' => '9876543210'])->assertOk(); // same value: fine
        $this->as($this->owner)->putJson("/api/admin/profiles/accounts/{$wl->id}", ['business_registration_no' => '29ABCDE1234F1Z9'])->assertOk();
        $this->assertSame('29ABCDE1234F1Z9', $wl->fresh()->business_registration_no);
    }

    public function test_per_traveller_margin_by_traveller_type(): void
    {
        $rule = MarkupRule::withoutTenantScope()->create(['tenant_id' => $this->master->id, 'name' => 'Per pax', 'module' => 'flight',
            'rule_type' => MarkupRule::TYPE_FLAT_PER_PAX, 'applies_to_role' => MarkupRule::ROLE_B2C, 'config' => ['amount' => '300.00'], 'is_active' => true]);
        $this->as($this->owner)->putJson("/api/markup-rules/{$rule->id}/traveller-types", ['child_amount' => 200, 'infant_amount' => 0])->assertOk();

        $svc = app(MarkupService::class);
        $party = $svc->applyMarkup($this->master, 'flight', MarkupRule::ROLE_B2C, '10000.00', ['passenger_count' => 4, 'user' => null,
            'pax_types' => ['adult' => 2, 'child' => 1, 'infant' => 1]]);
        $this->assertSame('800.00', number_format((float) $party['markup_amount'], 2, '.', '')); // 2 x 300 + 200 + 0
        $one = $svc->applyMarkup($this->master, 'flight', MarkupRule::ROLE_B2C, '10000.00', ['passenger_count' => 1, 'user' => null]);
        $this->assertSame('300.00', number_format((float) $one['markup_amount'], 2, '.', '')); // results: one adult
        $this->as($this->owner)->putJson("/api/markup-rules/{$rule->id}/traveller-types", [])->assertOk();
        $this->assertArrayNotHasKey('child_amount', $rule->fresh()->config);
    }
}
