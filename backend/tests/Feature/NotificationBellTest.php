<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Notifications\Models\UserNotification;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Support\Models\SupportTicket;
use App\Domains\Support\Models\SupportTicketReply;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * The bell in the portal header (Dec 31 2026, gaps-2): Saravanan said nobody saw any
 * notification there. Each login gets its own lines for the events that matter to it.
 */
class NotificationBellTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected Tenant $agency;

    protected User $owner;

    protected User $staff;

    protected User $agent;

    protected User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->owner = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        $this->staff = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        $this->agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        $this->agent = $this->createUserForTenant($this->agency, User::ROLE_AGENT);
        $this->customer = $this->createUserForTenant($this->agency, User::ROLE_CUSTOMER);
    }

    protected function as(User $user): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user->fresh(), ['*']);

        return $this;
    }

    protected function booking(User $by): Booking
    {
        return Booking::create(['tenant_id' => $this->agency->id, 'created_by_user_id' => $by->id, 'module' => Booking::MODULE_FLIGHT,
            'supplier_code' => 'MOCKAIR', 'gross_amount' => '5000.00', 'supplier_net_amount' => '4500.00', 'status' => Booking::STATUS_CONFIRMED,
            'travel_date_start' => now()->addDays(5)->toDateString()]);
    }

    public function test_booking_confirmed_reaches_the_booker_and_the_agency_admin_but_no_one_else(): void
    {
        $b = $this->booking($this->customer);
        app(NotificationService::class)->sendForBooking('booking_confirmed', $b);
        app(NotificationService::class)->sendForBooking('booking_confirmed', $b); // twice in a row: one line

        $this->as($this->customer)->getJson('/api/notifications')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.link', '/my-bookings')->assertJsonPath('meta.unread', 1);
        $this->as($this->agent)->getJson('/api/notifications')->assertOk()->assertJsonPath('data.0.link', '/booking-activity/'.$b->id);
        $this->as($this->staff)->getJson('/api/notifications/count')->assertOk()->assertJsonPath('data.unread', 0);
        $other = $this->createUserForTenant($this->createChildTenant($this->master, Tenant::TYPE_AGENT), User::ROLE_AGENT);
        $this->as($other)->getJson('/api/notifications')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_staff_alerts_and_deposits_reach_staff_and_read_marks_work(): void
    {
        app(NotificationService::class)->alertStaff('staff_alert', ['booking_code' => 'BACKUP', 'reason' => 'The daily backup failed']);
        $this->as($this->agent)->postJson('/api/offline-payments', ['payment_mode' => 'neft', 'amount' => 1000, 'transaction_date' => now()->toDateString(),
            'transaction_ref_number' => 'UTR123'])->assertCreated();

        $res = $this->as($this->owner)->getJson("/api/notifications")->assertOk();
        $this->assertSame(2, $res->json('meta.unread'));
        $this->assertContains('deposit_new', collect($res->json('data'))->pluck('type')->all());
        $id = $res->json('data.0.id');
        $this->as($this->owner)->postJson("/api/notifications/{$id}/read")->assertOk()->assertJsonPath('data.unread', 1);
        $this->as($this->agent)->postJson("/api/notifications/{$id}/read")->assertOk(); // not theirs: nothing changes
        $this->as($this->owner)->postJson("/api/notifications/read-all")->assertOk()->assertJsonPath('data.unread', 0);
        $this->as($this->owner)->getJson("/api/notifications?unread=1")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_wallet_credit_and_credit_limit_reach_the_wallet_owner(): void
    {
        app(WalletService::class)->credit($this->walletFor($this->agent), '2500.00', WalletLedgerEntry::REF_REFUND, null, 'refund for X');
        $this->as($this->owner)->patchJson("/api/credit/{$this->agent->id}", ['credit_limit' => 50000, 'credit_terms' => 'monthly', 'credit_status' => 'active'])->assertSuccessful();

        $types = UserNotification::query()->where('user_id', $this->agent->id)->pluck('type')->all();
        $this->assertContains('wallet_credit', $types);
        $this->assertContains('credit_limit', $types);
    }

    public function test_tickets_tell_the_team_and_replies_tell_the_other_side(): void
    {
        $b = $this->booking($this->agent);
        $t = SupportTicket::create(['tenant_id' => $this->agency->id, 'booking_id' => $b->id, 'category' => SupportTicket::CATEGORIES[0],
            'subject' => 'Name change', 'description' => 'Spelling', 'priority' => 'normal', 'status' => SupportTicket::STATUS_OPEN, 'raised_by_user_id' => $this->agent->id]);
        $this->assertTrue(UserNotification::query()->where('user_id', $this->staff->id)->where('type', 'ticket_new')->exists());

        SupportTicketReply::create(['ticket_id' => $t->id, 'user_id' => $this->staff->id, 'message' => 'Done', 'created_at' => now()]);
        $this->assertTrue(UserNotification::query()->where('user_id', $this->agent->id)->where('type', 'ticket_reply')->exists());
        $this->assertFalse(UserNotification::query()->where('user_id', $this->staff->id)->where('type', 'ticket_reply')->exists());
    }

    public function test_money_request_waits_on_the_checker_and_super_admin_then_tells_the_requester(): void
    {
        $pay = $this->as($this->agent)->postJson('/api/offline-payments', ['payment_mode' => 'neft', 'amount' => 900, 'transaction_date' => now()->toDateString(),
            'transaction_ref_number' => 'UTR999'])->json('data.id');
        $this->as($this->staff)->postJson("/api/offline-payments/{$pay}/approve")->assertStatus(202);
        $this->assertTrue(UserNotification::query()->where('user_id', $this->owner->id)->where('type', 'money_approval')->exists());

        $a = \App\Domains\Approvals\Models\MoneyApproval::query()->sole();
        $this->as($this->owner)->postJson("/api/money-approvals/{$a->id}/approve")->assertOk();
        $this->assertTrue(UserNotification::query()->where('user_id', $this->staff->id)->where('type', 'money_approved')->exists());
        $this->assertTrue(UserNotification::query()->where('user_id', $this->agent->id)->where('type', 'wallet_credit')->exists());
    }

    public function test_links_are_only_portal_paths_and_old_read_lines_are_pruned(): void
    {
        UserNotification::query()->create(['user_id' => $this->agent->id, 'type' => 'x', 'title' => 't', 'link' => 'https://evil.example/']);
        UserNotification::query()->create(['user_id' => $this->agent->id, 'type' => 'x', 'title' => 'old', 'read_at' => now()->subDays(100)]);
        $this->as($this->agent)->getJson('/api/notifications')->assertOk()->assertJsonPath('data.1.link', null);
        $this->artisan('notifications:prune')->assertSuccessful();
        $this->assertSame(1, UserNotification::query()->where('user_id', $this->agent->id)->count());
    }
}
