<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\RefundTransaction;
use App\Domains\Support\Models\SupportTicket;
use App\Domains\Travellers\Models\SavedTraveller;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** Saved travellers + Manage trip (web check-in links, refund tracker, change requests). */
class ManageTripTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function customer(): User
    {
        $user = $this->createUserForTenant($this->createMasterTenant(), User::ROLE_CUSTOMER);
        Sanctum::actingAs($user, ['*']);

        return $user;
    }

    protected function flightBooking(User $user, string $status = Booking::STATUS_TICKETED, int $hoursAway = 30): Booking
    {
        $dep = now()->addHours($hoursAway);
        $b = Booking::withoutTenantScope()->create([
            'tenant_id' => $user->tenant_id, 'created_by_user_id' => $user->id, 'module' => Booking::MODULE_FLIGHT, 'supplier_code' => 'MOCKAIR', 'status' => $status,
            'gross_amount' => '5400.00', 'supplier_net_amount' => '5000.00', 'travel_date_start' => $dep->toDateString(), 'contact_email' => $user->email,
        ]);
        $b->segments()->create(['sequence' => 1, 'origin' => 'DEL', 'destination' => 'BOM', 'departure_at' => $dep, 'arrival_at' => $dep->copy()->addHours(2),
            'carrier_or_provider' => 'IndiGo', 'raw_supplier_payload' => ['flight_number' => '6E-2041']]);
        $b->passengers()->create(['title' => 'Mr', 'first_name' => 'Ravi', 'last_name' => 'Kumar', 'name' => 'Ravi Kumar', 'passenger_type' => 'adult', 'gender' => 'male', 'passport_number' => 'Z1234567']);

        return $b;
    }

    public function test_saved_traveller_crud_masking_and_limits(): void
    {
        $user = $this->customer();
        $id = $this->postJson('/api/my/travellers', ['title' => 'Mrs', 'first_name' => 'Asha', 'last_name' => 'Rao', 'gender' => 'female', 'dob' => '1990-04-02',
            'passport_number' => 'p7654321', 'passport_expiry_date' => now()->addMonths(3)->toDateString(), 'frequent_flyer' => [['airline' => '6e', 'number' => 'ABC123']], 'is_self' => true])
            ->assertCreated()->assertJsonPath('data.passport_number', 'P7654321')->assertJsonPath('data.passport_expires_soon', true)
            ->assertJsonPath('data.frequent_flyer.0.airline', '6E')->json('data.id');

        // Stored encrypted, shown masked on request.
        $this->assertStringNotContainsString('P7654321', (string) \DB::table('saved_travellers')->value('passport_number'));
        $this->getJson('/api/my/travellers?masked=1')->assertOk()->assertJsonPath('data.0.passport_number', '••••4321');

        $this->putJson("/api/my/travellers/{$id}", ['last_name' => 'Rao-Menon'])->assertOk()->assertJsonPath('data.last_name', 'Rao-Menon');
        $this->postJson('/api/my/travellers', ['first_name' => 'Bad<script>'])->assertStatus(422);

        // Another user cannot see or touch it.
        Sanctum::actingAs($this->createUserForTenant($user->tenant, User::ROLE_CUSTOMER), ['*']);
        $this->getJson('/api/my/travellers')->assertOk()->assertJsonCount(0, 'data');
        $this->putJson("/api/my/travellers/{$id}", ['last_name' => 'X'])->assertNotFound();
        $this->deleteJson("/api/my/travellers/{$id}")->assertNotFound();

        Sanctum::actingAs($user, ['*']);
        $this->deleteJson("/api/my/travellers/{$id}")->assertOk();
        $this->assertSame(0, SavedTraveller::count());
    }

    public function test_past_booking_passengers_are_suggested_and_can_be_saved_with_their_passport(): void
    {
        $user = $this->customer();
        $b = $this->flightBooking($user);
        $sug = $this->getJson('/api/my/travellers')->assertOk()->json('suggestions');
        $this->assertCount(1, $sug);
        $this->assertSame('Ravi', $sug[0]['first_name']);

        $this->postJson('/api/my/travellers', $sug[0] + ['from_booking_id' => $b->id])->assertCreated()->assertJsonPath('data.passport_number', 'Z1234567');
        $this->assertCount(0, $this->getJson('/api/my/travellers')->json('suggestions'));
    }

    public function test_manage_trip_gives_web_checkin_window_and_status_links(): void
    {
        $user = $this->customer();
        $b = $this->flightBooking($user, Booking::STATUS_TICKETED, 30);
        $f = $this->getJson("/api/my-bookings/{$b->id}/manage")->assertOk()->json('data.flights.0');
        $this->assertSame('6E', $f['airline_code']);
        $this->assertSame('open', $f['checkin_state']);
        $this->assertStringStartsWith('https://www.goindigo.in/', $f['checkin_url']);

        $later = $this->flightBooking($user, Booking::STATUS_TICKETED, 24 * 6);
        $this->assertSame('not_open', $this->getJson("/api/my-bookings/{$later->id}/manage")->json('data.flights.0.checkin_state'));

        // Admin override of an airline's link wins.
        app(\App\Domains\Settings\Services\SettingsService::class)->put('trip_tools', ['change_requests_enabled' => true, 'airlines' => ['6E' => ['checkin_url' => 'https://example.com/ci']]]);
        $this->assertSame('https://example.com/ci', $this->getJson("/api/my-bookings/{$b->id}/manage")->json('data.flights.0.checkin_url'));
    }

    public function test_refund_tracker_steps(): void
    {
        $user = $this->customer();
        $b = $this->flightBooking($user, Booking::STATUS_REFUND_PROCESSING);
        RefundTransaction::create(['booking_id' => $b->id, 'method' => RefundTransaction::METHOD_GATEWAY, 'requested_amount' => '4000.00', 'previous_booking_status' => 'ticketed', 'initiated_by_user_id' => $user->id]);
        $r = $this->getJson("/api/my-bookings/{$b->id}/manage")->assertOk()->json('data.refunds.0');
        $this->assertSame('processing', $r['status']);
        $this->assertSame([true, true, false], array_column($r['steps'], 'done'));
        $this->assertStringContainsString('working days', $r['eta']);
    }

    public function test_change_request_creates_a_ticket_for_staff(): void
    {
        $user = $this->customer();
        $b = $this->flightBooking($user, Booking::STATUS_TICKETED, 40);
        $types = array_column($this->getJson("/api/my-bookings/{$b->id}/manage")->json('data.change_types'), 'type');
        $this->assertContains('add_baggage', $types);
        $this->assertNotContains('room_request', $types);

        $this->postJson("/api/my-bookings/{$b->id}/change-requests", ['type' => 'date_change', 'details' => 'Need to fly a day later'])->assertStatus(422); // new_date missing
        $this->postJson("/api/my-bookings/{$b->id}/change-requests", ['type' => 'room_request', 'details' => 'Late check in please'])->assertStatus(422);
        $this->postJson("/api/my-bookings/{$b->id}/change-requests", ['type' => 'date_change', 'new_date' => now()->addDays(5)->toDateString(), 'details' => 'Need to fly a few days later'])
            ->assertCreated()->assertJsonPath('data.status', 'open');

        $t = SupportTicket::firstOrFail();
        $this->assertSame(SupportTicket::CATEGORY_DATE_CHANGE, $t->category);
        $this->assertSame('high', $t->priority); // departs within 2 days
        $this->assertStringContainsString('New date wanted', $t->description);
        $this->assertCount(1, $this->getJson("/api/my-bookings/{$b->id}/manage")->json('data.requests'));

        // Held or someone else's bookings cannot be changed.
        $held = $this->flightBooking($user, Booking::STATUS_HELD);
        $this->postJson("/api/my-bookings/{$held->id}/change-requests", ['type' => 'other', 'details' => 'Hello there'])->assertStatus(422);
        Sanctum::actingAs($this->createUserForTenant($user->tenant, User::ROLE_CUSTOMER), ['*']);
        $this->getJson("/api/my-bookings/{$b->id}/manage")->assertForbidden();
        $this->postJson("/api/my-bookings/{$b->id}/change-requests", ['type' => 'other', 'details' => 'Hello there'])->assertForbidden();
    }

    public function test_agency_staff_can_manage_their_customers_trips(): void
    {
        $user = $this->customer();
        $b = $this->flightBooking($user);
        Sanctum::actingAs($this->createUserForTenant($user->tenant, User::ROLE_STAFF_USER), ['*']);
        $this->getJson("/api/my-bookings/{$b->id}/manage")->assertOk();
        Sanctum::actingAs($this->createUserForTenant($this->createChildTenant($user->tenant, \App\Domains\Tenancy\Models\Tenant::TYPE_AGENT), User::ROLE_AGENT), ['*']);
        $this->getJson("/api/my-bookings/{$b->id}/manage")->assertForbidden();
    }
}
