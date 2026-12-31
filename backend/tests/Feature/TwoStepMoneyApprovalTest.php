<?php

namespace Tests\Feature;

use App\Domains\Approvals\Models\MoneyApproval;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\RefundTransaction;
use App\Domains\Loyalty\Services\LoyaltyService;
use App\Domains\Payments\Models\OfflinePaymentRequest;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletCreditAuditLog;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Domains\Audit\Models\AuditLog;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Two-step money approval (Saravanan, Dec 23: "staff for limited access like
 * accountant or manager then it will come to final approval to admin").
 * A staff login asks, an accountant checks, a super admin approves, and the
 * money moves only at that last step. See MoneyApprovalService.
 */
class TwoStepMoneyApprovalTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected User $owner;

    protected User $staff;

    protected User $accountant;

    protected User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->owner = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN, ['email' => 'owner@example.com']);
        $this->staff = $this->createUserForTenant($this->master, User::ROLE_STAFF, ['email' => 'ops@example.com']);
        $this->accountant = $this->createUserForTenant($this->master, User::ROLE_STAFF, ['email' => 'accounts@example.com']);
        $this->accountant->forceFill(['permission_overrides' => ['grant' => ['money.check'], 'revoke' => []]])->save();
        $wl = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL);
        $this->agent = $this->createUserForTenant($this->createChildTenant($wl, Tenant::TYPE_AGENT), User::ROLE_AGENT, ['email' => 'agent@example.com']);
        // On by default since Dec 23 (migration 000177); nothing to switch on.
        $this->assertTrue((bool) app(SettingsService::class)->value('security', 'two_step_money_approval'));
    }

    protected function as(User $user): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user->fresh(), ['*']);

        return $this;
    }

    protected function deposit(string $amount = '25000'): OfflinePaymentRequest
    {
        $wallet = $this->walletFor($this->agent);

        return OfflinePaymentRequest::withoutTenantScope()->create([
            'tenant_id' => $wallet->tenant_id, 'wallet_id' => $wallet->id, 'requested_by_user_id' => $this->agent->id,
            'payment_mode' => OfflinePaymentRequest::MODE_NEFT, 'amount' => $amount, 'transaction_date' => now()->toDateString(),
            'transaction_ref_number' => 'UTR'.uniqid(), 'status' => OfflinePaymentRequest::STATUS_PENDING,
        ]);
    }

    protected function balance(User $user): float
    {
        return (float) Wallet::withoutGlobalScopes()->where('owner_type', Wallet::OWNER_USER)->where('owner_id', $user->id)->value('balance');
    }

    /** Staff asks for a deposit approval; returns the stored request id. */
    protected function askForDeposit(OfflinePaymentRequest $deposit): int
    {
        $res = $this->as($this->staff)->postJson("/api/offline-payments/{$deposit->id}/approve")
            ->assertStatus(202)->assertJsonPath('approval_required', true)->assertJsonPath('data.status', MoneyApproval::STATUS_PENDING_CHECK);

        return (int) $res->json('data.id');
    }

    // ---- The whole route: ask, check, approve ---------------------------

    public function test_a_staff_deposit_approval_moves_money_only_after_a_check_and_a_super_admin_approval(): void
    {
        $deposit = $this->deposit();
        $id = $this->askForDeposit($deposit);
        $this->assertEquals(0, $this->balance($this->agent));
        $this->assertSame(OfflinePaymentRequest::STATUS_PENDING, $deposit->fresh()->status);

        // The person who asked cannot check it, and a plain staff login has no right to.
        $this->as($this->staff)->postJson("/api/money-approvals/{$id}/check")->assertForbidden();

        $this->as($this->accountant)->postJson("/api/money-approvals/{$id}/check", ['note' => 'UTR seen in bank statement'])
            ->assertOk()->assertJsonPath('data.status', MoneyApproval::STATUS_PENDING_FINAL);
        $this->assertEquals(0, $this->balance($this->agent));
        // The checker cannot also give the final approval.
        $this->as($this->accountant)->postJson("/api/money-approvals/{$id}/approve")->assertForbidden();

        $this->as($this->owner)->postJson("/api/money-approvals/{$id}/approve")
            ->assertOk()->assertJsonPath('data.status', MoneyApproval::STATUS_APPROVED)
            ->assertJsonPath('data.checked_by.email', 'accounts@example.com')
            ->assertJsonPath('data.approved_by.email', 'owner@example.com');

        $this->assertEquals(25000, $this->balance($this->agent));
        $this->assertSame(OfflinePaymentRequest::STATUS_APPROVED, $deposit->fresh()->status);
        $this->assertSame(1, WalletLedgerEntry::withoutGlobalScopes()->where('reference_type', WalletLedgerEntry::REF_OFFLINE_PAYMENT)->count());

        // Approving twice does nothing more.
        $this->as($this->owner)->postJson("/api/money-approvals/{$id}/approve")->assertStatus(409);
        $this->assertEquals(25000, $this->balance($this->agent));

        $events = AuditLog::query()->where('subject_type', 'Security')->pluck('action')->all();
        foreach (['money_requested', 'money_checked', 'money_approved'] as $e) {
            $this->assertContains($e, $events);
        }
    }

    public function test_one_super_admin_cannot_both_check_and_approve(): void
    {
        $id = $this->askForDeposit($this->deposit());
        $this->as($this->owner)->postJson("/api/money-approvals/{$id}/check")->assertOk();
        $this->as($this->owner)->postJson("/api/money-approvals/{$id}/approve")->assertForbidden();

        $second = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        $this->as($second)->postJson("/api/money-approvals/{$id}/approve")->assertOk();
        $this->assertEquals(25000, $this->balance($this->agent));
    }

    public function test_the_same_money_action_cannot_be_queued_twice(): void
    {
        $deposit = $this->deposit();
        $this->askForDeposit($deposit);
        $this->as($this->staff)->postJson("/api/offline-payments/{$deposit->id}/approve")->assertStatus(409);
        $this->assertSame(1, MoneyApproval::query()->count());
    }

    public function test_a_super_admins_own_action_happens_straight_away(): void
    {
        $deposit = $this->deposit();
        $this->as($this->owner)->postJson("/api/offline-payments/{$deposit->id}/approve")->assertOk();
        $this->assertEquals(25000, $this->balance($this->agent));
        $this->assertSame(0, MoneyApproval::query()->count());
    }

    public function test_with_the_setting_off_staff_work_as_before(): void
    {
        app(SettingsService::class)->put('security', ['two_step_money_approval' => false]);
        $deposit = $this->deposit();
        $this->as($this->staff)->postJson("/api/offline-payments/{$deposit->id}/approve")->assertOk();
        $this->assertEquals(25000, $this->balance($this->agent));
    }

    // ---- Turning down, and failing safely --------------------------------

    public function test_a_turned_down_request_changes_nothing_and_cannot_be_approved_later(): void
    {
        $id = $this->askForDeposit($this->deposit());
        $this->as($this->accountant)->postJson("/api/money-approvals/{$id}/reject", [])->assertStatus(422);
        $this->as($this->accountant)->postJson("/api/money-approvals/{$id}/reject", ['reason' => 'UTR not in statement'])
            ->assertOk()->assertJsonPath('data.status', MoneyApproval::STATUS_REJECTED);
        $this->as($this->owner)->postJson("/api/money-approvals/{$id}/approve")->assertStatus(409);
        $this->as($this->accountant)->postJson("/api/money-approvals/{$id}/check")->assertStatus(409);
        $this->assertEquals(0, $this->balance($this->agent));
    }

    public function test_if_the_action_can_no_longer_be_done_it_is_recorded_as_failed_and_nothing_moves(): void
    {
        $deposit = $this->deposit();
        $id = $this->askForDeposit($deposit);
        $this->as($this->accountant)->postJson("/api/money-approvals/{$id}/check")->assertOk();
        // Meanwhile the deposit was turned down on the deposits screen.
        $this->as($this->staff)->postJson("/api/offline-payments/{$deposit->id}/reject", ['reason' => 'duplicate'])->assertOk();

        $this->as($this->owner)->postJson("/api/money-approvals/{$id}/approve")->assertStatus(422);
        $this->assertSame(MoneyApproval::STATUS_FAILED, MoneyApproval::query()->find($id)->status);
        $this->assertEquals(0, $this->balance($this->agent));
        $this->assertContains('money_failed', AuditLog::query()->where('subject_type', 'Security')->pluck('action')->all());
    }

    // ---- The other money actions -----------------------------------------

    protected function checkAndApprove(int $id): void
    {
        $this->as($this->accountant)->postJson("/api/money-approvals/{$id}/check")->assertOk();
        $this->as($this->owner)->postJson("/api/money-approvals/{$id}/approve")->assertOk();
    }

    public function test_a_credit_limit_change_waits_for_both_approvals(): void
    {
        $payload = ['credit_limit' => 200000, 'credit_terms' => Wallet::CREDIT_TERMS[0], 'credit_status' => Wallet::CREDIT_STATUS_ACTIVE, 'remarks' => 'new partner'];
        $id = (int) $this->as($this->staff)->patchJson("/api/credit/{$this->agent->id}", $payload)->assertStatus(202)->json('data.id');
        $this->assertEquals(0, (float) $this->walletFor($this->agent)->fresh()->credit_limit);

        $this->checkAndApprove($id);
        $this->assertEquals(200000, (float) $this->walletFor($this->agent)->fresh()->credit_limit);
        $this->assertSame($this->owner->id, WalletCreditAuditLog::query()->latest('id')->value('changed_by_user_id'));
    }

    public function test_loyalty_points_wait_for_both_approvals(): void
    {
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $id = (int) $this->as($this->staff)->postJson('/api/admin/loyalty/adjust', ['user_id' => $customer->id, 'points' => 5000, 'note' => 'goodwill'])
            ->assertStatus(202)->json('data.id');
        $this->assertSame(0, app(LoyaltyService::class)->balance($customer));

        $this->checkAndApprove($id);
        $this->assertSame(5000, app(LoyaltyService::class)->balance($customer));
    }

    public function test_a_wallet_refund_waits_for_both_approvals_and_bank_details_are_never_listed(): void
    {
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $booking = Booking::withoutTenantScope()->create([
            'tenant_id' => $this->master->id, 'created_by_user_id' => $customer->id, 'module' => Booking::MODULE_FLIGHT, 'supplier_code' => 'MOCKAIR',
            'gross_amount' => '1000.00', 'total_amount' => '1000.00', 'supplier_net_amount' => '900.00', 'status' => Booking::STATUS_CANCELLED,
            'travel_date_start' => now()->addDays(10)->toDateString(),
        ]);
        $wallet = $this->walletFor($customer);
        app(WalletService::class)->credit($wallet, '1000.00', WalletLedgerEntry::REF_TOPUP);
        app(WalletService::class)->debit($wallet, '1000.00', WalletLedgerEntry::REF_BOOKING_PAYMENT, $booking->id, 'test payment');

        $id = (int) $this->as($this->staff)->postJson("/api/reports/bookings/{$booking->id}/refunds", ['method' => 'wallet', 'amount' => 1000])
            ->assertStatus(202)->json('data.id');
        $this->assertSame(0, RefundTransaction::withoutGlobalScopes()->count());
        $this->assertEquals(0, $this->balance($customer));

        $list = $this->as($this->accountant)->getJson('/api/money-approvals')->assertOk();
        $this->assertArrayNotHasKey('payload', $list->json('data.0'));

        $this->checkAndApprove($id);
        $this->assertSame(1, RefundTransaction::withoutGlobalScopes()->count());
        $this->assertEquals(1000, $this->balance($customer));
    }

    public function test_a_failed_booking_refund_waits_for_both_approvals(): void
    {
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $booking = Booking::withoutTenantScope()->create([
            'tenant_id' => $this->master->id, 'created_by_user_id' => $customer->id, 'module' => Booking::MODULE_FLIGHT, 'supplier_code' => 'MOCKAIR',
            'gross_amount' => '1000.00', 'total_amount' => '1000.00', 'supplier_net_amount' => '900.00', 'status' => Booking::STATUS_FAILED,
            'travel_date_start' => now()->addDays(10)->toDateString(),
        ]);
        $this->as($this->staff)->postJson("/api/admin/failed-bookings/{$booking->id}/refund", ['note' => 'not issued'])
            ->assertStatus(202)->assertJsonPath('data.kind', 'failed_booking_refund');
        $this->assertSame(0, RefundTransaction::withoutGlobalScopes()->count());
    }

    // ---- Who may see and act ----------------------------------------------

    public function test_partners_agents_and_staff_without_the_right_cannot_check(): void
    {
        $id = $this->askForDeposit($this->deposit());
        // Even a partner login that was somehow given the right is not a checker.
        $wl = Tenant::query()->where('type', Tenant::TYPE_WHITE_LABEL)->firstOrFail();
        $partner = $this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN);
        $partner->forceFill(['permission_overrides' => ['grant' => ['money.check'], 'revoke' => []]])->save();
        foreach ([$partner, $this->agent, $this->createUserForTenant($this->master, User::ROLE_STAFF)] as $who) {
            $this->as($who)->postJson("/api/money-approvals/{$id}/check")->assertForbidden();
            $this->as($who)->postJson("/api/money-approvals/{$id}/approve")->assertForbidden();
        }
        $this->as($partner)->getJson('/api/money-approvals')->assertForbidden();
        $this->as($this->agent)->getJson('/api/money-approvals')->assertForbidden();
        $this->assertSame(MoneyApproval::STATUS_PENDING_CHECK, MoneyApproval::query()->find($id)->status);
    }

    public function test_staff_without_the_right_see_only_their_own_requests(): void
    {
        $this->askForDeposit($this->deposit());
        $other = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        $this->as($other)->getJson('/api/money-approvals')->assertOk()->assertJsonCount(0, 'data');
        $this->as($this->staff)->getJson('/api/money-approvals')->assertOk()->assertJsonCount(1, 'data');
        $this->as($this->accountant)->getJson('/api/money-approvals')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.you.can_check', true)->assertJsonPath('meta.you.can_approve', false);
    }

    public function test_only_a_super_admin_can_give_the_checking_right_or_turn_the_setting_off(): void
    {
        $manager = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        $this->as($this->staff)->putJson("/api/tenants/{$this->master->id}/users/{$manager->id}/rights", ['grant' => ['money.check'], 'revoke' => []])
            ->assertForbidden();
        $this->as($this->accountant)->putJson("/api/tenants/{$this->master->id}/users/{$this->accountant->id}/rights", ['grant' => ['money.check'], 'revoke' => []])
            ->assertForbidden();
        $this->assertFalse($manager->fresh()->hasPermission('money.check'));

        $this->as($this->staff)->putJson('/api/admin/settings/security', ['two_step_money_approval' => false])->assertForbidden();
        $this->assertTrue((bool) app(SettingsService::class)->value('security', 'two_step_money_approval'));
    }

    public function test_a_super_admin_chooses_who_checks_from_the_money_approvals_page(): void
    {
        $manager = $this->createUserForTenant($this->master, User::ROLE_STAFF, ['email' => 'manager@example.com']);
        $this->as($this->staff)->getJson('/api/money-approvals/checkers')->assertForbidden();
        $this->as($this->accountant)->putJson("/api/money-approvals/checkers/{$manager->id}", ['can_check' => true])->assertForbidden();
        $this->as($this->owner)->putJson("/api/money-approvals/checkers/{$this->agent->id}", ['can_check' => true])->assertStatus(422);

        $this->as($this->owner)->putJson("/api/money-approvals/checkers/{$manager->id}", ['can_check' => true])->assertOk()->assertJsonPath('data.can_check', true);
        $this->assertTrue($manager->fresh()->hasPermission('money.check'));
        $list = collect($this->as($this->owner)->getJson('/api/money-approvals/checkers')->assertOk()->json('data'))->keyBy('email');
        $this->assertTrue($list['manager@example.com']['can_check']);
        $this->assertFalse($list['ops@example.com']['can_check']);

        $this->as($this->owner)->putJson("/api/money-approvals/checkers/{$manager->id}", ['can_check' => false])->assertOk()->assertJsonPath('data.can_check', false);
        $this->assertFalse($manager->fresh()->hasPermission('money.check'));
    }

    // ---- Limits for accountants and managers (Dec 23) ----------------------

    protected function setLimits(User $who, ?float $amount, ?int $points = null): void
    {
        $this->as($this->owner)->putJson("/api/money-approvals/checkers/{$who->id}", ['amount_limit' => $amount, 'points_limit' => $points])->assertOk();
    }

    public function test_within_their_own_limit_a_staff_login_acts_straight_away(): void
    {
        $this->setLimits($this->staff, 30000);
        $small = $this->deposit('25000');
        $this->as($this->staff)->postJson("/api/offline-payments/{$small->id}/approve")->assertOk();
        $this->assertEquals(25000, $this->balance($this->agent));
        $this->assertContains('money_within_limit', AuditLog::query()->where('subject_type', 'Security')->pluck('action')->all());

        $big = $this->deposit('30000.01');
        $this->as($this->staff)->postJson("/api/offline-payments/{$big->id}/approve")->assertStatus(202)
            ->assertJsonPath('data.status', MoneyApproval::STATUS_PENDING_CHECK);
        $this->assertEquals(25000, $this->balance($this->agent));
    }

    public function test_a_daily_total_stops_many_approvals_just_under_the_limit(): void
    {
        // ₹50,000 per action and ₹1,00,000 a day (audit SEC-7, 30 Dec 2026).
        $this->as($this->owner)->putJson("/api/money-approvals/checkers/{$this->staff->id}", ['amount_limit' => 50000, 'daily_amount_limit' => 100000])
            ->assertOk()->assertJsonPath('data.daily_amount_limit', 100000);

        foreach (['49999', '49999'] as $amt) {
            $d = $this->deposit($amt);
            $this->as($this->staff)->postJson("/api/offline-payments/{$d->id}/approve")->assertOk();
        }
        $this->assertEquals(99998, $this->balance($this->agent));

        // The third would take the day past ₹1,00,000: it waits for a check and a super admin.
        $third = $this->deposit('49999');
        $this->as($this->staff)->postJson("/api/offline-payments/{$third->id}/approve")->assertStatus(202)
            ->assertJsonPath('data.status', MoneyApproval::STATUS_PENDING_CHECK);
        $this->assertEquals(99998, $this->balance($this->agent));

        // A day later the total starts again.
        $this->travel(25)->hours();
        $next = $this->deposit('49999');
        $this->as($this->staff)->postJson("/api/offline-payments/{$next->id}/approve")->assertOk();
    }

    public function test_without_a_daily_total_only_the_per_action_limit_applies(): void
    {
        $this->setLimits($this->staff, 50000);
        foreach (['49999', '49999', '49999'] as $amt) {
            $d = $this->deposit($amt);
            $this->as($this->staff)->postJson("/api/offline-payments/{$d->id}/approve")->assertOk();
        }
        $this->assertEquals(149997, $this->balance($this->agent));
    }

    public function test_an_accountant_completes_a_request_within_their_limit_at_the_check(): void
    {
        $this->setLimits($this->accountant, 50000);
        $id = $this->askForDeposit($this->deposit('25000'));
        $this->as($this->accountant)->postJson("/api/money-approvals/{$id}/check")->assertOk()
            ->assertJsonPath('data.status', MoneyApproval::STATUS_APPROVED)
            ->assertJsonPath('data.approved_by.email', 'accounts@example.com');
        $this->assertEquals(25000, $this->balance($this->agent));
    }

    public function test_above_the_accountants_limit_a_super_admin_must_approve(): void
    {
        $this->setLimits($this->accountant, 10000);
        $id = $this->askForDeposit($this->deposit('25000'));
        $this->as($this->accountant)->postJson("/api/money-approvals/{$id}/check")->assertOk()
            ->assertJsonPath('data.status', MoneyApproval::STATUS_PENDING_FINAL);
        $this->assertEquals(0, $this->balance($this->agent));
        $this->as($this->owner)->postJson("/api/money-approvals/{$id}/approve")->assertOk();
        $this->assertEquals(25000, $this->balance($this->agent));
    }

    public function test_an_accountant_above_their_own_limit_goes_straight_to_a_super_admin(): void
    {
        $this->setLimits($this->accountant, 10000);
        $deposit = $this->deposit('25000');
        $id = (int) $this->as($this->accountant)->postJson("/api/offline-payments/{$deposit->id}/approve")->assertStatus(202)
            ->assertJsonPath('data.status', MoneyApproval::STATUS_PENDING_FINAL)->json('data.id');
        // Nobody else at their level is needed: the super admin approves.
        $this->as($this->owner)->postJson("/api/money-approvals/{$id}/approve")->assertOk();
        $this->assertEquals(25000, $this->balance($this->agent));
    }

    public function test_loyalty_points_use_the_points_limit(): void
    {
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $this->setLimits($this->staff, 100000, 500);
        $this->as($this->staff)->postJson('/api/admin/loyalty/adjust', ['user_id' => $customer->id, 'points' => 400, 'note' => 'fix'])->assertCreated();
        $this->as($this->staff)->postJson('/api/admin/loyalty/adjust', ['user_id' => $customer->id, 'points' => 600, 'note' => 'goodwill'])->assertStatus(202);
    }

    public function test_only_a_super_admin_sets_limits_and_every_change_is_logged(): void
    {
        $this->as($this->accountant)->putJson("/api/money-approvals/checkers/{$this->staff->id}", ['amount_limit' => 1000000])->assertForbidden();
        $this->as($this->staff)->putJson("/api/money-approvals/checkers/{$this->staff->id}", ['amount_limit' => 1000000])->assertForbidden();
        $this->as($this->owner)->putJson("/api/money-approvals/checkers/{$this->staff->id}", ['amount_limit' => -5])->assertStatus(422);
        $this->assertNull($this->staff->fresh()->money_limits);

        $this->setLimits($this->staff, 20000);
        $this->as($this->owner)->getJson('/api/money-approvals/checkers')->assertOk()
            ->assertJsonFragment(['email' => 'ops@example.com', 'amount_limit' => 20000, 'can_check' => false]);
        $this->setLimits($this->staff, null);
        $this->assertNull($this->staff->fresh()->money_limits);
        $this->assertSame(2, AuditLog::query()->where('action', 'money_limit_changed')->count());
    }

    public function test_with_one_super_admin_and_no_accountant_yet_the_super_admin_approves_alone(): void
    {
        $id = $this->askForDeposit($this->deposit());
        $this->as($this->owner)->postJson("/api/money-approvals/{$id}/approve")->assertOk()
            ->assertJsonPath('data.status', MoneyApproval::STATUS_APPROVED)->assertJsonPath('data.checked_by', null);
        $this->assertEquals(25000, $this->balance($this->agent));
    }

    public function test_an_impossible_refund_is_refused_before_it_waits_for_approval(): void
    {
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $booking = Booking::withoutTenantScope()->create([
            'tenant_id' => $this->master->id, 'created_by_user_id' => $customer->id, 'module' => Booking::MODULE_FLIGHT, 'supplier_code' => 'MOCKAIR',
            'gross_amount' => '1000.00', 'total_amount' => '1000.00', 'supplier_net_amount' => '900.00', 'status' => Booking::STATUS_CANCELLED,
            'travel_date_start' => now()->addDays(10)->toDateString(),
        ]);
        $this->as($this->staff)->postJson("/api/reports/bookings/{$booking->id}/refunds", ['method' => 'wallet', 'amount' => 1000])->assertStatus(422);
        $this->assertSame(0, MoneyApproval::query()->count());
    }
}
