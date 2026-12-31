<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingPassenger;
use App\Domains\Booking\Models\BookingSegment;
use App\Domains\Reporting\Models\ReportDownload;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * TripJack comparison, release gaps-3 (Dec 31 2026): Manage bookings with tabs, more
 * filters, saved filters and a travel-date calendar; the download centre; ticket
 * number, PAN and EMD numbers per traveller.
 */
class BookingFinderTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected Tenant $agency;

    protected User $owner;

    protected User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->owner = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        $this->agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        $this->agent = $this->createUserForTenant($this->agency, User::ROLE_AGENT);
    }

    protected function as(User $user): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user->fresh(), ['*']);

        return $this;
    }

    protected function booking(string $status, string $travel, array $attrs = [], ?string $pax = 'Meera', ?string $airline = 'IndiGo'): Booking
    {
        $b = Booking::create(array_merge(['tenant_id' => $this->agency->id, 'created_by_user_id' => $this->agent->id, 'module' => Booking::MODULE_FLIGHT,
            'supplier_code' => 'MOCKAIR', 'gross_amount' => '5000.00', 'supplier_net_amount' => '4500.00', 'status' => $status,
            'travel_date_start' => $travel, 'supplier_booking_ref' => 'PNR'.strtoupper(substr(md5($travel.$status), 0, 4))], $attrs));
        if ($pax) {
            BookingPassenger::query()->create(['booking_id' => $b->id, 'name' => $pax.' Iyer', 'first_name' => $pax, 'last_name' => 'Iyer', 'passenger_type' => 'adult']);
        }
        if ($airline) {
            BookingSegment::query()->create(['booking_id' => $b->id, 'sequence' => 1, 'origin' => 'MAA', 'destination' => 'DEL',
                'departure_at' => $travel.' 10:00:00', 'arrival_at' => $travel.' 12:30:00', 'carrier_or_provider' => $airline]);
        }

        return $b;
    }

    public function test_tabs_filters_and_scope(): void
    {
        $this->booking(Booking::STATUS_HELD, now()->addDays(3)->toDateString());
        $this->booking(Booking::STATUS_TICKETED, now()->addDays(9)->toDateString(), [], 'Ravi', 'Air India');
        $this->booking(Booking::STATUS_TICKETED, now()->subDays(9)->toDateString());
        $this->booking(Booking::STATUS_CANCELLED, now()->addDays(4)->toDateString());
        $other = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        $this->booking(Booking::STATUS_TICKETED, now()->addDays(9)->toDateString(), ['tenant_id' => $other->id, 'created_by_user_id' => $this->owner->id]);

        $counts = $this->as($this->agent)->getJson('/api/booking-finder/counts')->assertOk()->json('data');
        $this->assertSame(4, $counts['all']);
        $this->assertSame(1, $counts['on_hold']);
        $this->assertSame(1, $counts['upcoming']);
        $this->assertSame(1, $counts['completed']);
        $this->assertSame(1, $counts['cancelled']);

        $this->as($this->agent)->getJson('/api/booking-finder?tab=on_hold')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'held')->assertJsonPath('data.0.hold_expires_at', fn ($v) => $v !== null);
        $this->as($this->agent)->getJson('/api/booking-finder?traveller=ravi')->assertOk()->assertJsonCount(1, 'data');
        $this->as($this->agent)->getJson('/api/booking-finder?airline=air%20india')->assertOk()->assertJsonCount(1, 'data');
        $this->as($this->agent)->getJson('/api/booking-finder?exclude_status=cancelled,held')->assertOk()->assertJsonCount(2, 'data');
        $this->as($this->agent)->getJson('/api/booking-finder?travel_from='.now()->toDateString())->assertOk()->assertJsonCount(3, 'data');
        $this->as($this->owner)->getJson('/api/booking-finder/counts')->assertOk()->assertJsonPath('data.all', 5);

        $cal = $this->as($this->agent)->getJson('/api/booking-finder?view=calendar&month='.now()->addDays(9)->format('Y-m'))->assertOk()->json('data');
        $this->assertNotEmpty($cal);
        $this->assertArrayHasKey('bookings', $cal[0]);
    }

    public function test_saved_filters_are_each_logins_own(): void
    {
        $id = $this->as($this->agent)->postJson('/api/saved-filters', ['screen' => 'booking-finder', 'name' => 'Holds this week', 'filters' => ['tab' => 'on_hold', 'module' => 'flight']])
            ->assertCreated()->json('data.id');
        $this->as($this->agent)->getJson('/api/saved-filters?screen=booking-finder')->assertOk()->assertJsonPath('data.0.filters.tab', 'on_hold');
        $this->as($this->owner)->getJson('/api/saved-filters?screen=booking-finder')->assertOk()->assertJsonCount(0, 'data');
        $this->as($this->owner)->deleteJson("/api/saved-filters/{$id}")->assertOk();
        $this->as($this->agent)->getJson('/api/saved-filters?screen=booking-finder')->assertOk()->assertJsonCount(1, 'data');
        $this->as($this->agent)->postJson('/api/saved-filters', ['screen' => 'nope', 'name' => 'x', 'filters' => ['a' => 'b']])->assertStatus(422);
    }

    public function test_download_centre_keeps_history_and_files_per_login(): void
    {
        $this->booking(Booking::STATUS_TICKETED, now()->addDays(9)->toDateString());
        $res = $this->as($this->agent)->postJson('/api/downloads', ['kind' => 'bookings', 'params' => ['tab' => 'upcoming']])->assertCreated();
        $this->assertStringStartsWith('DL', $res->json('data.reference'));
        $this->assertSame(1, $res->json('data.rows'));
        $id = $res->json('data.id');
        $this->assertStringContainsString('Booking', $this->as($this->agent)->get("/api/downloads/{$id}/file")->assertOk()->streamedContent());
        $this->as($this->owner)->get("/api/downloads/{$id}/file")->assertNotFound();

        // A staff-only report is refused for a partner (nothing is added to its history).
        $this->as($this->agent)->postJson('/api/downloads', ['kind' => 'gstr1'])->assertForbidden();
        $this->as($this->agent)->getJson('/api/downloads/kinds')->assertOk()->assertJsonMissing(['kind' => 'gstr1']);
        $this->as($this->agent)->getJson('/api/downloads')->assertOk()->assertJsonCount(1, 'data');

        ReportDownload::query()->update(['created_at' => now()->subDays(31)]);
        $this->artisan('downloads:prune')->assertSuccessful();
        $this->assertSame(0, ReportDownload::query()->count());
    }

    public function test_ticket_pan_and_emd_per_traveller(): void
    {
        $b = $this->booking(Booking::STATUS_TICKETED, now()->addDays(9)->toDateString());
        $p = $b->passengers()->first();
        $payload = ['ticket_number' => '098-1234567890', 'pan' => 'abcde1234f', 'emd_numbers' => [['type' => 'baggage', 'number' => 'EMD-0981234']]];
        $customer = $this->createUserForTenant($this->agency, User::ROLE_CUSTOMER);
        $this->as($customer)->putJson("/api/booking-finder/{$b->id}/travellers/{$p->id}", $payload)->assertForbidden();
        $this->as($this->owner)->putJson("/api/booking-finder/{$b->id}/travellers/{$p->id}", $payload)->assertOk()->assertJsonPath('data.pan', 'ABCDE1234F');
        $this->assertSame('ABCDE1234F', $p->fresh()->pan);
        $this->assertNotSame('ABCDE1234F', \DB::table('booking_passengers')->where('id', $p->id)->value('pan')); // stored encrypted
        $this->as($this->agent)->getJson('/api/booking-finder?pnr=098-1234567890')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.travellers.0.emd_numbers.0.number', 'EMD-0981234');
        $this->as($this->owner)->putJson("/api/booking-finder/{$b->id}/pcc", ['supplier_pcc' => 'del1a2b'])->assertOk()->assertJsonPath('data.supplier_pcc', 'DEL1A2B');
        $this->as($this->agent)->putJson("/api/booking-finder/{$b->id}/pcc", ['supplier_pcc' => 'X'])->assertForbidden();
    }
}
