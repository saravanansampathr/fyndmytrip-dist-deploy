<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Booking ids (Dec 26 2026): FMT + product code + YYMMDD + a running number per
 * product that never starts over ("this num need to be sequenced continually").
 */
class BookingCodeTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function make($tenant, User $by, string $module, array $over = []): Booking
    {
        return Booking::withoutTenantScope()->create(array_merge([
            'tenant_id' => $tenant->id, 'created_by_user_id' => $by->id, 'module' => $module, 'status' => Booking::STATUS_HELD,
            'channel' => Booking::CHANNEL_DIRECT, 'supplier_code' => 'MOCK', 'gross_amount' => '1000.00', 'supplier_net_amount' => '900.00',
            'markup_amount' => '100.00', 'commission_amount' => '0.00', 'currency' => 'INR', 'total_amount' => '1000.00', 'passenger_count' => 1,
            'contact_email' => 'traveller@example.com', 'travel_date_start' => now()->addDays(10)->toDateString(),
        ], $over))->fresh();
    }

    public function test_every_product_has_its_two_letter_code(): void
    {
        $this->assertSame(['flight' => 'FL', 'hotel' => 'HO', 'bus' => 'BU', 'cab' => 'CA', 'holiday' => 'HD', 'insurance' => 'IN', 'visa' => 'VI', 'cruise' => 'CR', 'activity' => 'AC'], Booking::MODULE_CODES);
    }

    public function test_the_running_number_continues_across_days_and_is_kept_per_product(): void
    {
        $master = $this->createMasterTenant();
        $user = $this->createUserForTenant($master, User::ROLE_CUSTOMER);

        Carbon::setTestNow('2026-12-26 10:00:00');
        $f1 = $this->make($master, $user, 'flight');
        $f2 = $this->make($master, $user, 'flight');
        $h1 = $this->make($master, $user, 'hotel');
        $this->assertSame('FMTFL26122601', $f1->booking_code);
        $this->assertSame('FMTFL26122602', $f2->booking_code);
        $this->assertSame('FMTHO26122601', $h1->booking_code);

        // Next day: the date changes, the number does not start over.
        Carbon::setTestNow('2026-12-27 09:00:00');
        $f3 = $this->make($master, $user, 'flight');
        $v1 = $this->make($master, $user, 'visa');
        $c1 = $this->make($master, $user, 'cab');
        $this->assertSame('FMTFL26122703', $f3->booking_code);
        $this->assertSame('FMTVI26122701', $v1->booking_code);
        $this->assertSame('FMTCA26122701', $c1->booking_code);

        // Codes already given out never change.
        $this->assertSame('FMTFL26122601', $f1->fresh()->booking_code);
    }

    public function test_imported_bookings_keep_their_code_and_are_not_counted(): void
    {
        $master = $this->createMasterTenant();
        $user = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        Carbon::setTestNow('2026-12-26 10:00:00');
        // As legacy:import saves them: the old code and imported_from set before the insert.
        $old = new Booking(['tenant_id' => $master->id, 'created_by_user_id' => $user->id, 'module' => 'flight', 'status' => Booking::STATUS_TICKETED,
            'channel' => Booking::CHANNEL_DIRECT, 'supplier_code' => 'MOCK', 'gross_amount' => '1000.00', 'supplier_net_amount' => '900.00',
            'markup_amount' => '100.00', 'commission_amount' => '0.00', 'currency' => 'INR', 'total_amount' => '1000.00', 'passenger_count' => 1,
            'booking_code' => 'OLD-123', 'travel_date_start' => '2026-01-10']);
        $old->booking_reference = (string) \Illuminate\Support\Str::uuid();
        $old->imported_from = 'legacy';
        $old->saveQuietly();
        $old = Booking::withoutTenantScope()->find($old->id);
        $new = $this->make($master, $user, 'flight');
        $this->assertSame('OLD-123', $old->booking_code);
        $this->assertSame('FMTFL26122601', $new->booking_code);
    }

    public function test_numbers_grow_past_99_without_extra_zeros(): void
    {
        $master = $this->createMasterTenant();
        $user = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        Carbon::setTestNow('2026-12-26 10:00:00');
        for ($i = 0; $i < 99; $i++) {
            $this->make($master, $user, 'bus');
        }
        Carbon::setTestNow('2026-12-28 10:00:00');
        $this->assertSame('FMTBU261228100', $this->make($master, $user, 'bus')->booking_code);
    }
}
