<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingPassenger;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Profile pages (Dec 28 2026): clicking a traveller's, login's or account's name opens its
 * profile with edit, services and delete. Money and history are never lost: anything with
 * bookings or money can only be suspended or deactivated.
 */
class ProfilePagesTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
    }

    protected function booking(Tenant $tenant, User $user, string $status): Booking
    {
        return Booking::withoutTenantScope()->create([
            'tenant_id' => $tenant->id, 'channel' => Booking::CHANNEL_AGENT, 'created_by_user_id' => $user->id, 'module' => Booking::MODULE_FLIGHT,
            'supplier_code' => 'MOCKAIR', 'supplier_booking_ref' => 'MOCK-'.uniqid(), 'status' => $status,
            'supplier_net_amount' => '5000.00', 'markup_amount' => '0.00', 'gross_amount' => '5000.00', 'total_amount' => '5000.00',
            'passenger_count' => 1, 'currency' => 'INR', 'travel_date_start' => now()->addDays(10)->toDateString(),
            'contact_email' => 'traveller@example.test', 'contact_phone' => '9000000000',
        ]);
    }

    protected function pax(Booking $b, array $extra = []): BookingPassenger
    {
        return BookingPassenger::create($extra + ['booking_id' => $b->id, 'first_name' => 'Asha', 'last_name' => 'Rao', 'name' => 'Asha Rao',
            'passenger_type' => 'adult', 'dob' => '1990-04-02', 'gender' => 'female', 'passport_number' => 'Z1234567']);
    }

    public function test_account_profile_shows_details_money_services_users_and_bookings(): void
    {
        $agent = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'Sky Travels', 'support_email' => 'desk@sky.test']);
        $login = $this->createUserForTenant($agent, User::ROLE_AGENT);
        Wallet::withoutTenantScope()->create(['tenant_id' => $agent->id, 'owner_type' => Wallet::OWNER_USER, 'owner_id' => $login->id, 'balance' => '-2000.00', 'credit_limit' => '10000.00']);
        $this->booking($agent, $login, Booking::STATUS_TICKETED);

        Sanctum::actingAs($this->admin);
        $this->getJson("/api/admin/profiles/accounts/{$agent->id}")->assertOk()
            ->assertJsonPath('data.name', 'Sky Travels')
            ->assertJsonPath('data.details.support_email', 'desk@sky.test')
            ->assertJsonPath('data.money.credit_limit', 10000)
            ->assertJsonPath('data.money.credit_used', 2000)
            ->assertJsonPath('data.bookings.count', 1)
            ->assertJsonPath('data.users.0.id', $login->id)
            ->assertJsonPath('data.can.edit', true)
            ->assertJsonPath('data.can.delete', true);
    }

    public function test_admin_edits_account_details_and_bad_values_are_refused(): void
    {
        $agent = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'Sky Travels']);
        Sanctum::actingAs($this->admin);

        $this->putJson("/api/admin/profiles/accounts/{$agent->id}", ['name' => 'Sky Travels Pvt', 'support_phone' => '+91 98400 00000', 'pan' => 'abcde1234f'])
            ->assertOk()->assertJsonPath('data.name', 'Sky Travels Pvt')->assertJsonPath('data.details.pan', 'ABCDE1234F');
        $this->putJson("/api/admin/profiles/accounts/{$agent->id}", ['pan' => 'BAD'])->assertStatus(422);
        $this->putJson("/api/admin/profiles/accounts/{$agent->id}", ['name' => '<script>'])->assertStatus(422);
    }

    public function test_an_agent_cannot_open_or_edit_another_account(): void
    {
        $a = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'A']);
        $b = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'B']);
        Sanctum::actingAs($this->createUserForTenant($a, User::ROLE_AGENT));

        $this->getJson("/api/admin/profiles/accounts/{$b->id}")->assertForbidden();
        $this->putJson("/api/admin/profiles/accounts/{$b->id}", ['name' => 'Taken'])->assertForbidden();
        $this->deleteJson("/api/admin/profiles/accounts/{$b->id}", ['confirm_name' => 'B'])->assertForbidden();
    }

    public function test_a_partner_admin_sees_accounts_below_it_but_not_beside_it(): void
    {
        $wl = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'WL']);
        $own = $this->createChildTenant($wl, Tenant::TYPE_AGENT, ['name' => 'Below']);
        $other = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'Beside']);
        Sanctum::actingAs($this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN));

        $this->getJson("/api/admin/profiles/accounts/{$own->id}")->assertOk()->assertJsonPath('data.can.delete', false);
        $this->getJson("/api/admin/profiles/accounts/{$other->id}")->assertForbidden();
    }

    public function test_an_account_with_bookings_or_money_is_not_deleted(): void
    {
        $agent = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'Busy']);
        $login = $this->createUserForTenant($agent, User::ROLE_AGENT);
        $this->booking($agent, $login, Booking::STATUS_CONFIRMED);
        Sanctum::actingAs($this->admin);

        $this->deleteJson("/api/admin/profiles/accounts/{$agent->id}", ['confirm_name' => 'Busy'])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'has bookings') && str_contains($m, 'Suspend it instead'));
        $this->assertNotSoftDeleted($agent);

        $rich = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'Rich']);
        $u = $this->createUserForTenant($rich, User::ROLE_AGENT);
        Wallet::withoutTenantScope()->create(['tenant_id' => $rich->id, 'owner_type' => Wallet::OWNER_USER, 'owner_id' => $u->id, 'balance' => '500.00']);
        $this->deleteJson("/api/admin/profiles/accounts/{$rich->id}", ['confirm_name' => 'Rich'])->assertStatus(422);
    }

    public function test_an_empty_account_is_deleted_only_with_its_exact_name(): void
    {
        $agent = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'Empty Co']);
        $login = $this->createUserForTenant($agent, User::ROLE_AGENT);
        Sanctum::actingAs($this->admin);

        $this->deleteJson("/api/admin/profiles/accounts/{$agent->id}", ['confirm_name' => 'empty co'])->assertStatus(422);
        $this->deleteJson("/api/admin/profiles/accounts/{$agent->id}", ['confirm_name' => 'Empty Co'])->assertOk();
        $this->assertSoftDeleted($agent);
        $this->assertSoftDeleted($login);
    }

    public function test_user_profile_and_delete_rules(): void
    {
        $agent = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'Sky']);
        $booker = $this->createUserForTenant($agent, User::ROLE_AGENT, ['name' => 'Ravi']);
        $idle = $this->createUserForTenant($agent, User::ROLE_STAFF_USER, ['name' => 'Idle']);
        $this->booking($agent, $booker, Booking::STATUS_TICKETED);
        Sanctum::actingAs($this->admin);

        $this->getJson("/api/admin/profiles/users/{$booker->id}")->assertOk()
            ->assertJsonPath('data.name', 'Ravi')->assertJsonPath('data.account.id', $agent->id)
            ->assertJsonPath('data.bookings.count', 1)->assertJsonPath('data.can.edit', true);

        $this->deleteJson("/api/admin/profiles/users/{$booker->id}")->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Deactivated'));
        $this->deleteJson("/api/admin/profiles/users/{$idle->id}")->assertOk();
        $this->assertSoftDeleted($idle);
        $this->deleteJson("/api/admin/profiles/users/{$this->admin->id}")->assertForbidden();
    }

    public function test_an_agent_cannot_open_a_login_in_another_account(): void
    {
        $a = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'A']);
        $b = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'B']);
        $other = $this->createUserForTenant($b, User::ROLE_AGENT);
        Sanctum::actingAs($this->createUserForTenant($a, User::ROLE_AGENT));

        $this->getJson("/api/admin/profiles/users/{$other->id}")->assertForbidden();
        $this->deleteJson("/api/admin/profiles/users/{$other->id}")->assertForbidden();
    }

    public function test_traveller_profile_masks_the_passport_and_lists_other_trips(): void
    {
        $agent = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'Sky']);
        $booker = $this->createUserForTenant($agent, User::ROLE_AGENT, ['name' => 'Ravi']);
        $first = $this->pax($this->booking($agent, $booker, Booking::STATUS_TICKETED));
        $this->pax($this->booking($agent, $booker, Booking::STATUS_CONFIRMED));
        Sanctum::actingAs($this->admin);

        $this->getJson("/api/admin/profiles/travellers/{$first->id}")->assertOk()
            ->assertJsonPath('data.name', 'Asha Rao')
            ->assertJsonPath('data.details.passport_number', '••••4567')
            ->assertJsonPath('data.booked_by.id', $booker->id)
            ->assertJsonCount(1, 'data.other_trips')
            ->assertJsonPath('data.can.edit', false);
    }

    public function test_a_traveller_is_edited_only_before_the_ticket_is_issued(): void
    {
        $agent = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'Sky']);
        $booker = $this->createUserForTenant($agent, User::ROLE_AGENT);
        $held = $this->pax($this->booking($agent, $booker, Booking::STATUS_HELD));
        $issued = $this->pax($this->booking($agent, $booker, Booking::STATUS_TICKETED));
        Sanctum::actingAs($booker);

        $this->putJson("/api/admin/profiles/travellers/{$held->id}", ['first_name' => 'Asha M', 'passport_number' => 'Y7654321'])
            ->assertOk()->assertJsonPath('data.name', 'Asha M Rao')->assertJsonPath('data.details.passport_number', '••••4321');
        $this->putJson("/api/admin/profiles/travellers/{$issued->id}", ['first_name' => 'Other'])->assertStatus(422);
        $this->assertSame('Asha', $issued->fresh()->first_name);
    }

    public function test_a_traveller_on_another_accounts_booking_stays_private(): void
    {
        $a = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'A']);
        $b = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'B']);
        $pax = $this->pax($this->booking($b, $this->createUserForTenant($b, User::ROLE_AGENT), Booking::STATUS_HELD));
        Sanctum::actingAs($this->createUserForTenant($a, User::ROLE_AGENT));

        $this->getJson("/api/admin/profiles/travellers/{$pax->id}")->assertForbidden();
        $this->putJson("/api/admin/profiles/travellers/{$pax->id}", ['first_name' => 'X'])->assertForbidden();
    }

    public function test_bookings_list_rows_carry_the_lead_traveller_id(): void
    {
        $agent = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'Sky']);
        $booker = $this->createUserForTenant($agent, User::ROLE_AGENT);
        $pax = $this->pax($this->booking($agent, $booker, Booking::STATUS_TICKETED));
        Sanctum::actingAs($booker);

        $this->getJson('/api/my-bookings')->assertOk()->assertJsonPath('data.0.lead_passenger_id', $pax->id);
    }

    public function test_website_travellers_do_not_get_profile_pages(): void
    {
        // Customers keep "My travellers" on the website; profile pages are for the portal.
        $me = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $mine = $this->pax($this->booking($this->master, $me, Booking::STATUS_HELD));
        Sanctum::actingAs($me);

        $this->getJson("/api/admin/profiles/travellers/{$mine->id}")->assertForbidden();
        $this->putJson("/api/admin/profiles/travellers/{$mine->id}", ['first_name' => 'X'])->assertForbidden();
        $this->getJson("/api/admin/profiles/users/{$me->id}")->assertForbidden();
        $this->getJson("/api/admin/profiles/accounts/{$this->master->id}")->assertForbidden();
    }

    public function test_account_profile_lists_the_roles_a_new_login_can_have(): void
    {
        $agent = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'Sky']);
        Sanctum::actingAs($this->admin);
        $this->getJson("/api/admin/profiles/accounts/{$agent->id}")->assertOk()->assertJsonPath('data.roles', [User::ROLE_AGENT, User::ROLE_STAFF_USER]);
    }

    public function test_staff_can_look_at_fyndmytrip_itself_but_not_change_or_delete_it(): void
    {
        Sanctum::actingAs($this->admin);
        $this->getJson("/api/admin/profiles/accounts/{$this->master->id}")->assertOk()
            ->assertJsonPath('data.can.edit', false)->assertJsonPath('data.can.delete', false);
        $this->putJson("/api/admin/profiles/accounts/{$this->master->id}", ['name' => 'X'])->assertForbidden();
        $this->deleteJson("/api/admin/profiles/accounts/{$this->master->id}", ['confirm_name' => $this->master->name])->assertForbidden();

        $agent = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'A']);
        Sanctum::actingAs($this->createUserForTenant($agent, User::ROLE_AGENT));
        $this->getJson("/api/admin/profiles/accounts/{$this->master->id}")->assertNotFound();
    }
}
