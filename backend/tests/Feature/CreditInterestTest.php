<?php

namespace Tests\Feature;

use App\Domains\Approvals\Models\MoneyApproval;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\CreditInterestAccrual;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Partner terms (Dec 29 2026): credit not paid by its due date carries interest at
 * 18% a year from the due date until it is paid. It builds up daily; staff charge or
 * waive it, through money approvals.
 */
class CreditInterestTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected User $owner;

    protected User $staff;

    protected User $accountant;

    protected User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $master = $this->createMasterTenant();
        $this->owner = $this->createUserForTenant($master, User::ROLE_SUPER_ADMIN, ['email' => 'owner@example.com']);
        $this->staff = $this->createUserForTenant($master, User::ROLE_STAFF, ['email' => 'ops@example.com']);
        $this->accountant = $this->createUserForTenant($master, User::ROLE_STAFF, ['email' => 'accounts@example.com']);
        $this->accountant->forceFill(['permission_overrides' => ['grant' => ['money.check'], 'revoke' => []]])->save();
        $this->agent = $this->createUserForTenant($this->createChildTenant($master, Tenant::TYPE_AGENT), User::ROLE_AGENT, ['email' => 'agent@example.com']);
    }

    protected function as(User $user): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user->fresh(), ['*']);

        return $this;
    }

    /** Agent with ₹1,00,000 credit, ₹36,500 drawn, due on 1 Jan 2027. */
    protected function overdueWallet(string $limit = '100000'): Wallet
    {
        $w = $this->walletFor($this->agent);
        $w->forceFill(['credit_limit' => $limit, 'credit_next_due_at' => '2027-01-01'])->save();
        app(WalletService::class)->debit($w->fresh(), '36500.00', WalletLedgerEntry::REF_BOOKING_PAYMENT, null, 'test booking');

        return $w->fresh();
    }

    public function test_interest_starts_the_day_after_the_due_date_at_18_percent_a_year(): void
    {
        $w = $this->overdueWallet();

        $this->artisan('credit:accrue-interest', ['--date' => '2027-01-01'])->assertSuccessful();
        $this->assertSame(0, CreditInterestAccrual::query()->count()); // paying on the due date costs nothing

        $this->artisan('credit:accrue-interest', ['--date' => '2027-01-02'])->assertSuccessful();
        $this->artisan('credit:accrue-interest', ['--date' => '2027-01-02'])->assertSuccessful(); // again: no second row
        $this->artisan('credit:accrue-interest', ['--date' => '2027-01-03'])->assertSuccessful();

        $rows = CreditInterestAccrual::query()->orderBy('accrued_on')->get();
        $this->assertCount(2, $rows);
        $this->assertSame('18.00', (string) $rows[0]->rate_percent);
        $this->assertSame('18.00', (string) $rows[0]->amount); // 36,500 x 18% / 365
        $this->assertSame('36500.00', (string) $rows[0]->overdue_amount);

        $summary = $this->as($this->agent)->getJson('/api/wallet')->assertOk()->json('data.overdue_interest');
        $this->assertSame(['amount' => '36.00', 'days' => 2, 'from' => '2027-01-02', 'to' => '2027-01-03', 'rate_percent' => 18], array_merge($summary, ['rate_percent' => (int) $summary['rate_percent']]));
    }

    public function test_no_interest_once_paid_or_before_the_due_date(): void
    {
        $w = $this->overdueWallet();
        $this->artisan('credit:accrue-interest', ['--date' => '2026-12-31']);
        app(WalletService::class)->credit($w, '36500.00', WalletLedgerEntry::REF_TOPUP);
        $this->artisan('credit:accrue-interest', ['--date' => '2027-01-05']);

        $this->assertSame(0, CreditInterestAccrual::query()->count());
    }

    public function test_staff_charge_waits_for_both_approvals_then_debits_the_wallet_once(): void
    {
        $this->overdueWallet();
        $this->artisan('credit:accrue-interest', ['--date' => '2027-01-02']);
        $this->artisan('credit:accrue-interest', ['--date' => '2027-01-03']);

        $id = (int) $this->as($this->staff)->postJson("/api/credit/{$this->agent->id}/interest/charge")
            ->assertStatus(202)->assertJsonPath('data.kind', 'credit_interest')->json('data.id');
        $this->assertSame('-36500.00', (string) $this->walletFor($this->agent)->fresh()->balance);

        $this->as($this->accountant)->postJson("/api/money-approvals/{$id}/check")->assertOk();
        $this->as($this->owner)->postJson("/api/money-approvals/{$id}/approve")->assertOk();

        $this->assertSame('-36536.00', (string) $this->walletFor($this->agent)->fresh()->balance);
        $entry = WalletLedgerEntry::query()->latest('id')->first();
        $this->assertSame(WalletLedgerEntry::REF_CREDIT_INTEREST, $entry->reference_type);
        $this->assertStringContainsString('2 days at 18% a year', $entry->remarks);
        $this->assertSame(0, CreditInterestAccrual::query()->open()->count());

        $this->as($this->owner)->postJson("/api/credit/{$this->agent->id}/interest/charge")->assertStatus(422); // nothing left
        $this->assertSame(MoneyApproval::STATUS_APPROVED, MoneyApproval::query()->find($id)->status);
    }

    public function test_a_super_admin_can_waive_with_a_reason_and_no_money_moves(): void
    {
        $this->overdueWallet();
        $this->artisan('credit:accrue-interest', ['--date' => '2027-01-02']);

        $this->as($this->owner)->postJson("/api/credit/{$this->agent->id}/interest/waive")->assertStatus(422); // reason needed
        $this->as($this->owner)->postJson("/api/credit/{$this->agent->id}/interest/waive", ['reason' => 'Paid late because of a bank holiday'])
            ->assertOk()->assertJsonPath('message', 'Interest of ₹18.00 waived.')->assertJsonPath('data.overdue_interest.amount', '0.00');
        $this->assertSame('-36500.00', (string) $this->walletFor($this->agent)->fresh()->balance);
        $this->assertNotNull(CreditInterestAccrual::query()->first()->waived_at);
    }

    public function test_a_charge_that_does_not_fit_the_credit_room_changes_nothing(): void
    {
        $this->overdueWallet('36500');
        $this->artisan('credit:accrue-interest', ['--date' => '2027-01-02']);

        $this->as($this->owner)->postJson("/api/credit/{$this->agent->id}/interest/charge")->assertStatus(422)
            ->assertJsonFragment(['message' => 'The interest is more than the credit room left on this wallet, so nothing was charged. Charge it after the partner pays in, or raise the limit first.']);
        $this->assertSame(1, CreditInterestAccrual::query()->open()->count());
        $this->assertSame('-36500.00', (string) $this->walletFor($this->agent)->fresh()->balance);
    }

    public function test_the_nightly_job_is_scheduled(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->map(fn ($e) => $e->command.' '.$e->expression);
        $this->assertTrue($events->contains(fn ($c) => str_contains($c, 'credit:accrue-interest') && str_contains($c, '20 0 * * *')));
    }
}
