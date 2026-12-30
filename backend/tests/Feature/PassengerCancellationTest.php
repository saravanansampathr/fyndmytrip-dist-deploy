<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingPassenger;
use App\Domains\Booking\Models\PassengerCancellation;
use App\Domains\Booking\Models\RefundTransaction;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\Wallet;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Cancelling some travellers of a booking (30 Dec 2026, owner's choice:
 * travellers and agents ask online, staff confirm the refund with the supplier).
 */
class PassengerCancellationTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected User $traveller;

    protected User $staff;

    protected Booking $booking;

    protected array $pax = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->traveller = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $this->staff = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);

        $b = Booking::create([
            'tenant_id' => $this->master->id, 'created_by_user_id' => $this->traveller->id, 'module' => Booking::MODULE_FLIGHT,
            'supplier_code' => 'MOCKAIR', 'status' => Booking::STATUS_HELD, 'passenger_count' => 3, 'currency' => 'INR',
            'gross_amount' => '9000.00', 'supplier_net_amount' => '8400.00', 'markup_amount' => '600.00',
            'travel_date_start' => now()->addDays(30)->toDateString(),
        ]);
        $b->total_amount = $b->recalculateTotal();
        $b->saveQuietly();
        foreach ([['Asha', 'adult'], ['Ravi', 'adult'], ['Meera', 'child']] as [$n, $t]) {
            $this->pax[$n] = $b->passengers()->create(['name' => "{$n} Rao", 'first_name' => $n, 'last_name' => 'Rao', 'title' => $t === 'child' ? 'Miss' : 'Mr', 'passenger_type' => $t])->id;
        }
        $w = $this->walletFor($this->traveller);
        app(WalletService::class)->credit($w, (string) $b->total_amount, WalletLedgerEntry::REF_TOPUP);
        app(WalletService::class)->debit($w, (string) $b->total_amount, WalletLedgerEntry::REF_BOOKING_PAYMENT, $b->id, 'test payment');
        $b->update(['status' => Booking::STATUS_TICKETED]);
        $this->booking = $b->fresh();
    }

    private function as(User $u): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u->fresh(), ['*']);

        return $this;
    }

    private function balance(): float
    {
        return (float) Wallet::withoutGlobalScopes()->where('owner_type', Wallet::OWNER_USER)->where('owner_id', $this->traveller->id)->value('balance');
    }

    public function test_the_traveller_sees_an_estimate_for_their_share(): void
    {
        $q = $this->as($this->traveller)->getJson("/api/my-bookings/{$this->booking->id}/travellers/cancel-quote?passenger_ids[]={$this->pax['Ravi']}")
            ->assertOk()->json('data');

        // One of three seats is a third of the booking; 30 days out the default band refunds some of it.
        $this->assertEqualsWithDelta((float) $this->booking->total_amount / 3, (float) $q['share_amount'], 0.02);
        $this->assertGreaterThan(0, (float) $q['estimate_amount']);
        $this->assertLessThanOrEqual((float) $q['share_amount'], (float) $q['estimate_amount']);
        $this->assertSame('Mr Ravi Rao', $q['passengers'][0]['name']);
    }

    public function test_ask_then_staff_confirm_refunds_only_those_travellers_and_the_booking_stays_ticketed(): void
    {
        $this->as($this->traveller)->postJson("/api/my-bookings/{$this->booking->id}/travellers/cancel", ['passenger_ids' => [$this->pax['Ravi']], 'reason' => 'Plans changed'])
            ->assertCreated()->assertJsonPath('data.status', 'requested');
        $c = PassengerCancellation::query()->firstOrFail();
        $before = $this->balance();

        // The same traveller can't be asked for twice.
        $this->as($this->traveller)->postJson("/api/my-bookings/{$this->booking->id}/travellers/cancel", ['passenger_ids' => [$this->pax['Ravi']]])->assertStatus(422);

        $this->as($this->staff)->getJson('/api/reports/traveller-cancellations')->assertOk()->assertJsonPath('data.0.passengers.0', 'Mr Ravi Rao');
        $this->as($this->staff)->postJson("/api/reports/traveller-cancellations/{$c->id}/confirm", ['refund_amount' => 2500, 'note' => 'Airline returned 2,500'])->assertOk();

        $this->assertEqualsWithDelta($before + 2500, $this->balance(), 0.01);
        $this->assertSame(Booking::STATUS_TICKETED, $this->booking->fresh()->status);
        $this->assertNotNull(BookingPassenger::query()->find($this->pax['Ravi'])->cancelled_at);
        $this->assertNull(BookingPassenger::query()->find($this->pax['Asha'])->cancelled_at);
        $refund = RefundTransaction::query()->where('passenger_cancellation_id', $c->id)->firstOrFail();
        $this->assertSame(RefundTransaction::STATUS_COMPLETED, $refund->status);

        // Confirming twice does nothing more.
        $this->as($this->staff)->postJson("/api/reports/traveller-cancellations/{$c->id}/confirm", ['refund_amount' => 2500])->assertStatus(409);
        $this->assertEqualsWithDelta($before + 2500, $this->balance(), 0.01);
    }

    public function test_a_later_full_cancellation_refunds_only_the_travellers_left(): void
    {
        $this->as($this->traveller)->postJson("/api/my-bookings/{$this->booking->id}/travellers/cancel", ['passenger_ids' => [$this->pax['Ravi']]])->assertCreated();
        $full = (float) $this->as($this->traveller)->getJson("/api/my-bookings/{$this->booking->id}/cancellation-quote")->json('data.refund_amount');
        $c = PassengerCancellation::query()->firstOrFail();
        $this->as($this->staff)->postJson("/api/reports/traveller-cancellations/{$c->id}/confirm", ['refund_amount' => 2500])->assertOk();

        $after = (float) $this->as($this->traveller)->getJson("/api/my-bookings/{$this->booking->id}/cancellation-quote")->json('data.refund_amount');
        $this->assertEqualsWithDelta($full * 2 / 3, $after, 0.05);
    }

    public function test_the_last_adult_cannot_leave_a_child_alone_and_everyone_means_a_full_cancellation(): void
    {
        $url = "/api/my-bookings/{$this->booking->id}/travellers/cancel-quote?";
        $this->as($this->traveller)->getJson($url."passenger_ids[]={$this->pax['Asha']}&passenger_ids[]={$this->pax['Ravi']}")->assertStatus(422);
        $this->as($this->traveller)->getJson($url."passenger_ids[]={$this->pax['Asha']}&passenger_ids[]={$this->pax['Ravi']}&passenger_ids[]={$this->pax['Meera']}")
            ->assertStatus(422)->assertJsonPath('message', 'To cancel everyone, cancel the whole booking instead.');
    }

    public function test_only_the_booker_asks_and_only_staff_confirm(): void
    {
        $other = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $this->as($other)->postJson("/api/my-bookings/{$this->booking->id}/travellers/cancel", ['passenger_ids' => [$this->pax['Ravi']]])->assertForbidden();

        $this->as($this->traveller)->postJson("/api/my-bookings/{$this->booking->id}/travellers/cancel", ['passenger_ids' => [$this->pax['Ravi']]])->assertCreated();
        $c = PassengerCancellation::query()->firstOrFail();
        $this->as($this->traveller)->postJson("/api/reports/traveller-cancellations/{$c->id}/confirm", ['refund_amount' => 9000])->assertForbidden();
    }

    public function test_staff_can_close_a_request_without_cancelling(): void
    {
        $this->as($this->traveller)->postJson("/api/my-bookings/{$this->booking->id}/travellers/cancel", ['passenger_ids' => [$this->pax['Ravi']]])->assertCreated();
        $c = PassengerCancellation::query()->firstOrFail();
        $this->as($this->staff)->postJson("/api/reports/traveller-cancellations/{$c->id}/reject", ['reason' => 'Airline does not allow it on this fare'])->assertOk();

        $this->assertNull(BookingPassenger::query()->find($this->pax['Ravi'])->cancellation_id);
        // Free to ask again later.
        $this->as($this->traveller)->getJson("/api/my-bookings/{$this->booking->id}/travellers/cancel-quote?passenger_ids[]={$this->pax['Ravi']}")->assertOk();
    }

    public function test_a_staff_confirmation_above_their_limit_waits_for_a_super_admin(): void
    {
        app(SettingsService::class)->put('security', ['two_step_money_approval' => true]);
        $clerk = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        $clerk->forceFill(['permission_overrides' => ['grant' => ['booking.refund'], 'revoke' => []], 'money_limits' => ['amount' => 1000]])->save();

        $this->as($this->traveller)->postJson("/api/my-bookings/{$this->booking->id}/travellers/cancel", ['passenger_ids' => [$this->pax['Ravi']]])->assertCreated();
        $c = PassengerCancellation::query()->firstOrFail();
        $before = $this->balance();
        $this->as($clerk)->postJson("/api/reports/traveller-cancellations/{$c->id}/confirm", ['refund_amount' => 2500])->assertStatus(202);
        $this->assertEqualsWithDelta($before, $this->balance(), 0.01);
        $this->assertSame('requested', $c->fresh()->status);
    }

    public function test_the_agent_gives_back_only_that_share_of_commission_and_the_rest_on_full_cancel(): void
    {
        $agent = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $aw = $this->walletFor($agent);
        $credit = app(WalletService::class)->credit($aw, '300.00', WalletLedgerEntry::REF_COMMISSION_PAYOUT, $this->booking->id, 'commission');
        \App\Domains\Commission\Models\CommissionCredit::query()->create(['booking_id' => $this->booking->id, 'wallet_ledger_entry_id' => $credit->id,
            'amount' => '300.00', 'gross_amount' => '300.00', 'tds_amount' => '0', 'tds_rate' => '0', 'financial_year' => '2026-27']);
        $this->booking->forceFill(['commission_amount' => '300.00'])->saveQuietly();

        $this->as($this->traveller)->postJson("/api/my-bookings/{$this->booking->id}/travellers/cancel", ['passenger_ids' => [$this->pax['Ravi']]])->assertCreated();
        $c = PassengerCancellation::query()->firstOrFail();
        $this->as($this->staff)->postJson("/api/reports/traveller-cancellations/{$c->id}/confirm", ['refund_amount' => 1000])->assertOk();

        $this->assertEquals(200, (float) $aw->fresh()->balance);       // a third taken back
        $this->assertEquals(200, (float) $this->booking->fresh()->commission_amount);

        app(\App\Domains\Commission\Services\CommissionService::class)->reverseCommission($this->booking->fresh(), $this->staff, 'cancelled');
        $this->assertEquals(0, (float) $aw->fresh()->balance);         // the rest, never more
    }

    public function test_staff_cannot_refund_more_than_those_travellers_share(): void
    {
        $this->as($this->traveller)->postJson("/api/my-bookings/{$this->booking->id}/travellers/cancel", ['passenger_ids' => [$this->pax['Ravi']]])->assertCreated();
        $c = PassengerCancellation::query()->firstOrFail();
        $before = $this->balance();
        $max = (float) $this->as($this->staff)->getJson('/api/reports/traveller-cancellations')->json('data.0.max_refund');
        $this->assertEqualsWithDelta((float) $this->booking->total_amount / 3, $max, 0.02);

        $this->as($this->staff)->postJson("/api/reports/traveller-cancellations/{$c->id}/confirm", ['refund_amount' => $max + 1])->assertStatus(422);
        $this->assertEqualsWithDelta($before, $this->balance(), 0.01);
        $this->as($this->staff)->postJson("/api/reports/traveller-cancellations/{$c->id}/confirm", ['refund_amount' => $max])->assertOk();
    }
}
