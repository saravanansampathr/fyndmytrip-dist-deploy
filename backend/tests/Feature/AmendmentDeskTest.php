<?php

namespace Tests\Feature;

use App\Domains\Amendments\Models\Amendment;
use App\Domains\Amendments\Services\AmendmentService;
use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingPassenger;
use App\Domains\Booking\Models\PassengerCancellation;
use App\Domains\Settings\Models\InvoiceDocument;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Suppliers\Adapters\MockFlightSupplierAdapter;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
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
 * The amendment desk (31 Dec 2026): travellers and partners ask for any
 * change, the supplier is asked at once (API where it has one), the
 * customer accepts or declines its charges, staff complete it and the
 * money is settled through the existing refund, wallet and GST paths.
 */
class AmendmentDeskTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected User $traveller;

    protected User $admin;

    protected User $staff;

    protected Booking $booking;

    protected array $pax = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->traveller = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $this->admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        $this->staff = $this->createUserForTenant($this->master, User::ROLE_STAFF);

        $supplier = Supplier::query()->firstOrCreate(['code' => 'MOCKAIR'], ['name' => 'Mock air', 'supported_modules' => ['flight'], 'adapter_class' => MockFlightSupplierAdapter::class]);
        TenantSupplierConfig::create(['tenant_id' => $this->master->id, 'supplier_id' => $supplier->id, 'credentials_encrypted' => ['api_key' => 'k'], 'is_active' => true, 'priority_order' => 1]);

        $b = Booking::create([
            'tenant_id' => $this->master->id, 'created_by_user_id' => $this->traveller->id, 'module' => Booking::MODULE_FLIGHT,
            'supplier_code' => 'MOCKAIR', 'supplier_booking_ref' => 'MOCK-PNR-1', 'status' => Booking::STATUS_HELD, 'passenger_count' => 3, 'currency' => 'INR',
            'gross_amount' => '9000.00', 'supplier_net_amount' => '8400.00', 'markup_amount' => '600.00',
            'travel_date_start' => now()->addDays(30)->toDateString(),
        ]);
        $b->total_amount = $b->recalculateTotal();
        $b->saveQuietly();
        $b->segments()->create(['sequence' => 1, 'origin' => 'MAA', 'destination' => 'DEL', 'departure_at' => now()->addDays(30)->setTime(6, 0), 'arrival_at' => now()->addDays(30)->setTime(9, 0), 'carrier_or_provider' => '6E']);
        foreach ([['Asha', 'adult'], ['Ravi', 'adult'], ['Meera', 'child']] as [$n, $t]) {
            $this->pax[$n] = $b->passengers()->create(['name' => "{$n} Rao", 'first_name' => $n, 'last_name' => 'Rao', 'title' => 'Mr', 'passenger_type' => $t])->id;
        }
        $w = $this->walletFor($this->traveller);
        app(WalletService::class)->credit($w, '50000.00', WalletLedgerEntry::REF_TOPUP);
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

    public function test_the_traveller_sees_what_can_be_changed(): void
    {
        $data = $this->as($this->traveller)->getJson("/api/my-bookings/{$this->booking->id}/amendments")->assertOk()->json('data');
        $types = array_column($data['options']['types'], 'type');
        $this->assertContains('cancellation', $types);
        $this->assertContains('date_change', $types);
        $this->assertContains('add_baggage', $types);
        $this->assertNotContains('void', $types, 'Void is for staff only.');
        $this->assertCount(3, $data['options']['travellers']);
        $this->assertSame('MAA to DEL', substr($data['options']['journeys'][0]['label'], 0, 10));
    }

    public function test_another_traveller_cannot_see_or_change_the_booking(): void
    {
        $other = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $this->as($other)->getJson("/api/my-bookings/{$this->booking->id}/amendments")->assertForbidden();
        $this->as($other)->postJson("/api/my-bookings/{$this->booking->id}/amendments", ['type' => 'date_change', 'details' => ['new_date' => now()->addDays(40)->toDateString()]])->assertForbidden();
    }

    public function test_cancel_through_the_supplier_api_quote_accept_and_complete(): void
    {
        $before = $this->balance();
        $res = $this->as($this->traveller)->postJson("/api/my-bookings/{$this->booking->id}/amendments", ['type' => 'cancellation', 'reason' => 'Trip off'])->assertCreated();
        $ref = $res->json('data.reference');
        $this->assertMatchesRegularExpression('/^AMD\d{11}$/', $ref);

        // The mock airline charges 1,500 a traveller-journey; the quote goes to the traveller by itself.
        $a = Amendment::query()->where('reference', $ref)->firstOrFail();
        $this->assertSame(Amendment::STATUS_AWAITING_CUSTOMER, $a->status);
        $this->assertSame(Amendment::CHANNEL_API, $a->supplier_channel);
        $this->assertSame('1500.00', (string) $a->supplier_charges);
        $expected = round((float) $this->booking->total_amount - 1500, 2);
        $this->assertEqualsWithDelta($expected, (float) $a->customer_refund, 0.01);
        $this->assertSame($this->staff->id, $a->assigned_to_user_id, 'Assigned to the only desk staff member.');

        // The customer view shows the quote but not the internal notes.
        $view = $this->as($this->traveller)->getJson("/api/amendments/{$ref}")->assertOk()->json('data');
        $this->assertTrue($view['can_decide']);
        $this->assertArrayNotHasKey('notes', $view);
        foreach ($view['messages'] as $m) {
            $this->assertNotSame('internal', $m['kind']);
        }

        $this->as($this->traveller)->postJson("/api/amendments/{$ref}/decide", ['accept' => true])->assertOk();
        $a->refresh();
        $this->assertSame(Amendment::STATUS_PROCESSING, $a->status);
        $this->assertStringStartsWith('MOCKAMD-', $a->supplier_ref);

        // Nothing moves until staff complete it.
        $this->assertEqualsWithDelta($before, $this->balance(), 0.01);
        $this->as($this->admin)->postJson("/api/admin/amendments/{$a->id}/complete", ['refund_to' => 'wallet'])->assertOk();

        $this->assertEqualsWithDelta($before + $expected, $this->balance(), 0.01);
        $this->assertContains($this->booking->fresh()->status, [Booking::STATUS_REFUND_PROCESSING, Booking::STATUS_REFUNDED, Booking::STATUS_CANCELLED]);
        $this->assertSame(Amendment::STATUS_COMPLETED, $a->fresh()->status);

        // Completing twice does nothing more.
        $this->as($this->admin)->postJson("/api/admin/amendments/{$a->id}/complete", [])->assertStatus(409);
        $this->assertEqualsWithDelta($before + $expected, $this->balance(), 0.01);
    }

    public function test_some_travellers_use_the_traveller_cancellation_record(): void
    {
        $this->as($this->traveller)->postJson("/api/my-bookings/{$this->booking->id}/amendments", ['type' => 'cancellation', 'passenger_ids' => [$this->pax['Ravi']]])->assertCreated();
        $a = Amendment::query()->firstOrFail();
        $c = PassengerCancellation::query()->findOrFail($a->passenger_cancellation_id);
        $this->assertSame([$this->pax['Ravi']], $c->passenger_ids);
        $this->assertSame(1, PassengerCancellation::query()->count());
        $this->assertSame(1, Amendment::query()->count(), 'No second amendment from the traveller-cancellation hook.');

        $this->as($this->traveller)->postJson("/api/amendments/{$a->reference}/decide", ['accept' => true])->assertOk();
        $this->as($this->admin)->postJson("/api/admin/amendments/{$a->id}/complete", ['refund_to' => 'wallet'])->assertOk();

        $this->assertSame(PassengerCancellation::STATUS_CONFIRMED, $c->fresh()->status);
        $this->assertNotNull(BookingPassenger::query()->find($this->pax['Ravi'])->cancelled_at);
        $this->assertNull(BookingPassenger::query()->find($this->pax['Asha'])->cancelled_at);
        $this->assertSame(Booking::STATUS_TICKETED, $this->booking->fresh()->status);
    }

    public function test_the_old_traveller_cancellation_screen_also_reaches_the_desk(): void
    {
        $this->as($this->traveller)->postJson("/api/my-bookings/{$this->booking->id}/travellers/cancel", ['passenger_ids' => [$this->pax['Ravi']]])->assertCreated();
        $a = Amendment::query()->firstOrFail();
        $this->assertSame(Amendment::SOURCE_TRAVELLER_CANCELLATION, $a->source);

        $c = PassengerCancellation::query()->firstOrFail();
        $this->as($this->admin)->postJson("/api/reports/traveller-cancellations/{$c->id}/confirm", ['refund_amount' => 1000])->assertOk();
        $this->assertSame(Amendment::STATUS_COMPLETED, $a->fresh()->status);
        $this->assertSame('1000.00', (string) $a->fresh()->customer_refund);
    }

    public function test_date_change_by_email_quote_charge_and_debit_note(): void
    {
        app(SettingsService::class)->put('amendments', ['supplier_emails' => ['MOCKAIR' => 'changes@supplier.test'], 'fees' => ['b2c' => ['date_change' => 500], 'b2b' => []]]);
        $new = now()->addDays(35)->toDateString();
        $this->as($this->traveller)->postJson("/api/my-bookings/{$this->booking->id}/amendments", ['type' => 'date_change', 'details' => ['new_date' => $new]])->assertCreated();
        $a = Amendment::query()->firstOrFail();
        $this->assertSame(Amendment::CHANNEL_EMAIL, $a->supplier_channel);
        $this->assertSame(Amendment::STATUS_WITH_SUPPLIER, $a->status);

        // Staff type in the airline's reply and send it.
        $this->as($this->staff)->postJson("/api/admin/amendments/{$a->id}/quote", ['supplier_charges' => 2000, 'send' => true])->assertOk()
            ->assertJsonPath('data.money.customer_pays', '2590.00'); // 2,000 + our 500 + 18% GST on 500
        $this->as($this->traveller)->postJson("/api/amendments/{$a->reference}/decide", ['accept' => true])->assertOk();

        $before = $this->balance();
        $this->as($this->admin)->postJson("/api/admin/amendments/{$a->id}/complete", ['charge_method' => 'wallet', 'new_pnr' => 'NEWPNR'])->assertOk();
        $this->assertEqualsWithDelta($before - 2590, $this->balance(), 0.01);
        $b = $this->booking->fresh();
        $this->assertSame($new, $b->travel_date_start->toDateString());
        $this->assertSame('NEWPNR', $b->metadata['pnr']);
        $note = InvoiceDocument::query()->where('type', InvoiceDocument::TYPE_DEBIT_NOTE)->firstOrFail();
        $this->assertEqualsWithDelta(590, (float) $note->amount, 0.01);
        $this->assertEqualsWithDelta(90, (float) $note->tax_amount, 0.01);
        $this->assertStringStartsWith('FDN', $note->number);
    }

    public function test_charges_need_the_customers_yes_unless_staff_record_it(): void
    {
        $this->as($this->traveller)->postJson("/api/my-bookings/{$this->booking->id}/amendments", ['type' => 'add_baggage', 'details' => ['add_on' => '15 kg extra']])->assertCreated();
        $a = Amendment::query()->firstOrFail();
        $this->as($this->staff)->postJson("/api/admin/amendments/{$a->id}/quote", ['supplier_charges' => 1800])->assertOk();
        $this->as($this->admin)->postJson("/api/admin/amendments/{$a->id}/complete", ['charge_method' => 'wallet'])->assertStatus(422);
        $this->as($this->admin)->postJson("/api/admin/amendments/{$a->id}/complete", ['charge_method' => 'collected', 'charge_reference' => 'UPI-123', 'customer_agreed' => true])->assertOk();
        $this->assertSame('collected', $a->fresh()->charge_method);
    }

    public function test_decline_withdraw_and_reject_close_it_without_money(): void
    {
        $before = $this->balance();
        $this->as($this->traveller)->postJson("/api/my-bookings/{$this->booking->id}/amendments", ['type' => 'cancellation'])->assertCreated();
        $a = Amendment::query()->firstOrFail();
        $this->as($this->traveller)->postJson("/api/amendments/{$a->reference}/decide", ['accept' => false])->assertOk();
        $this->assertSame(Amendment::STATUS_DECLINED, $a->fresh()->status);
        $this->assertSame(Booking::STATUS_TICKETED, $this->booking->fresh()->status);

        $this->as($this->traveller)->postJson("/api/my-bookings/{$this->booking->id}/amendments", ['type' => 'name_correction', 'details' => ['corrected_names' => [['passenger_id' => $this->pax['Asha'], 'first_name' => 'Aasha', 'last_name' => 'Rao']]]])->assertCreated();
        $n = Amendment::query()->where('type', 'name_correction')->firstOrFail();
        $this->as($this->traveller)->postJson("/api/amendments/{$n->reference}/withdraw")->assertOk();
        $this->assertSame(Amendment::STATUS_WITHDRAWN, $n->fresh()->status);

        $this->as($this->traveller)->postJson("/api/my-bookings/{$this->booking->id}/amendments", ['type' => 'other', 'reason' => 'Upgrade to business'])->assertCreated();
        $o = Amendment::query()->where('type', 'other')->firstOrFail();
        $this->as($this->staff)->postJson("/api/admin/amendments/{$o->id}/reject", ['reason' => 'Fare class not open'])->assertOk();
        $this->assertSame(Amendment::STATUS_REJECTED, $o->fresh()->status);
        $this->assertEqualsWithDelta($before, $this->balance(), 0.01);
    }

    public function test_a_hold_can_be_released_by_the_booker(): void
    {
        $this->booking->update(['status' => Booking::STATUS_HELD]);
        $types = array_column($this->as($this->traveller)->getJson("/api/my-bookings/{$this->booking->id}/amendments")->json('data.options.types'), 'type');
        $this->assertContains('release_hold', $types);
        $this->assertNotContains('cancellation', $types);
        $this->as($this->traveller)->postJson("/api/my-bookings/{$this->booking->id}/amendments", ['type' => 'release_hold'])->assertCreated()->assertJsonPath('data.status', 'completed');
        $this->assertSame(Booking::STATUS_CANCELLED, $this->booking->fresh()->status);
    }

    public function test_follow_ups_chase_email_suppliers_and_escalate(): void
    {
        app(SettingsService::class)->put('amendments', ['supplier_emails' => ['MOCKAIR' => 'changes@supplier.test']]);
        $this->as($this->traveller)->postJson("/api/my-bookings/{$this->booking->id}/amendments", ['type' => 'add_meal', 'details' => ['add_on' => 'Vegetarian']])->assertCreated();
        $a = Amendment::query()->firstOrFail();
        $a->forceFill(['supplier_sent_at' => now()->subHours(3), 'created_at' => now()->subHours(7)])->save();

        $out = app(AmendmentService::class)->followUps();
        $this->assertSame(1, $out['chased']);
        $this->assertSame(1, $out['escalated']);
        $a->refresh();
        $this->assertSame(1, (int) $a->supplier_chase_count);
        $this->assertNotNull($a->escalated_at);
        $this->artisan('amendments:follow-up')->assertExitCode(0);
    }

    public function test_the_desk_is_for_staff_and_settings_for_super_admins(): void
    {
        $this->as($this->traveller)->getJson('/api/admin/amendments')->assertForbidden();
        $this->as($this->staff)->getJson('/api/admin/amendments')->assertOk();
        $this->as($this->staff)->putJson('/api/admin/amendment-settings', ['chase_every_hours' => 3])->assertForbidden();
        $this->as($this->admin)->putJson('/api/admin/amendment-settings', ['chase_every_hours' => 3, 'supplier_emails' => ['tripjack' => 'Amend@Example.test']])->assertOk()
            ->assertJsonPath('data.chase_every_hours', 3)->assertJsonPath('data.supplier_emails.TRIPJACK', 'amend@example.test');
    }

    public function test_a_refund_cannot_go_above_what_is_left(): void
    {
        $this->as($this->traveller)->postJson("/api/my-bookings/{$this->booking->id}/amendments", ['type' => 'cancellation'])->assertCreated();
        $a = Amendment::query()->firstOrFail();
        $this->as($this->admin)->postJson("/api/admin/amendments/{$a->id}/quote", ['supplier_charges' => 0, 'customer_refund' => 999999])->assertStatus(422);
    }
}
