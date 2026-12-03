<?php

namespace Tests\Feature;

use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Database\Seeders\HolidaySamplePackageSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Regression tests for the two Laravel advisories fixed in laravel/framework
 * 12.73/12.74 (docs/security/LARAVEL_ADVISORIES_2026-12.md):
 *
 *  - CVE-2026-142611 (GHSA-cq3g-fj94-c8p3): an array element whose key is ""
 *    (JSON {"items": {"": {...}}}) skipped every `items.*` rule. Our price and
 *    traveller arrays are validated with `x.*` rules, so a bad element could
 *    reach pricing unchecked.
 *  - CVE-2026-142612 (GHSA-8h64-cpq2-9h2g): a small JSON body with one very
 *    long key over a big array made TrimStrings/ConvertEmptyStringsToNull
 *    burn CPU and memory before routing and auth.
 *
 * Every test here fails on laravel/framework < 12.74.
 */
class LaravelAdvisoryRegressionTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    private const PACKAGE = 'goa-beach-escape-north-south-goa';

    public function test_framework_is_on_a_patched_version(): void
    {
        $this->assertTrue(version_compare(app()->version(), '12.74.0', '>='), 'laravel/framework '.app()->version().' is below 12.74.0');
    }

    /**
     * The one place our rules use a wildcard parameter (required_if:rates.*.rate_type):
     * on 12.71 a season rate under key "" saved with no dates at all.
     */
    public function test_holiday_season_rate_without_dates_is_refused_under_an_empty_key(): void
    {
        $master = $this->createMasterTenant();
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $this->seed(HolidaySamplePackageSeeder::class);
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_SUPER_ADMIN), ['*']);
        $p = \App\Domains\Holiday\Models\HolidayPackage::query()->where('slug', self::PACKAGE)->firstOrFail();

        $this->putJson("/api/holiday-packages/{$p->id}", [
            'name' => $p->name, 'package_type' => $p->package_type, 'booking_scope' => $p->booking_scope,
            'duration_nights' => $p->duration_nights, 'duration_days' => $p->duration_days,
            'net_price' => (string) $p->net_price, 'markup_percent' => (string) $p->markup_percent,
            'pricing_mode' => 'seasonal',
            'rates' => [
                '0' => ['rate_type' => 'month', 'month' => 1, 'adult_sharing_net' => '20000'],
                '' => ['rate_type' => 'season', 'label' => 'Everyday sale', 'adult_sharing_net' => '1'],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['rates..start_date', 'rates..end_date']);

        $this->assertSame(0, $p->rates()->count());
    }

    public function test_holiday_quote_rejects_an_unchecked_traveller_under_an_empty_key(): void
    {
        $master = $this->createMasterTenant();
        $this->seed(HolidaySamplePackageSeeder::class);
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_CUSTOMER), ['*']);

        $this->postJson('/api/packages/'.self::PACKAGE.'/quote', ['travelers' => [
            '0' => ['occupancy_type' => 'adult_sharing'],
            '' => ['occupancy_type' => 'free_rider'],
        ]])->assertStatus(422)->assertJsonValidationErrors(['travelers..occupancy_type']);
    }

    public function test_holiday_booking_rejects_an_unchecked_traveller_and_charges_nothing(): void
    {
        $master = $this->createMasterTenant();
        $this->seed(HolidaySamplePackageSeeder::class);
        $customer = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        app(WalletService::class)->credit($this->walletFor($customer), '50000.00', WalletLedgerEntry::REF_TOPUP);
        Sanctum::actingAs($customer, ['*']);

        $this->postJson('/api/packages/'.self::PACKAGE.'/bookings', [
            'travel_date' => now()->addDays(40)->toDateString(),
            'travelers' => ['' => ['occupancy_type' => 'nobody']],
        ])->assertStatus(422)->assertJsonValidationErrors(['travelers..name', 'travelers..occupancy_type']);

        $this->assertDatabaseCount('bookings', 0);
        $this->assertSame('50000.00', (string) $this->walletFor($customer)->fresh()->balance);
    }

    public function test_agent_quotation_rejects_a_negative_price_line_under_an_empty_key(): void
    {
        $agency = $this->createChildTenant($this->createMasterTenant(), Tenant::TYPE_AGENT);
        Sanctum::actingAs($this->createUserForTenant($agency, User::ROLE_AGENT), ['*']);

        $this->postJson('/api/quotes', [
            'title' => 'Goa trip', 'customer_name' => 'Priya Shah', 'customer_email' => 'priya@example.com',
            'valid_until' => now()->addDays(3)->toDateString(),
            'items' => [
                '0' => ['module' => 'hotel', 'title' => 'Taj Holiday Village', 'net_amount' => 21000],
                '' => ['module' => 'hotel', 'title' => 'Discount', 'net_amount' => -20000, 'markup_type' => 'percent', 'markup_value' => 99999],
            ],
        ])->assertStatus(422)->assertJsonValidationErrors(['items..net_amount']);

        $this->assertDatabaseCount('quotes', 0);
    }

    public function test_flight_hold_rejects_a_nameless_passenger_under_an_empty_key(): void
    {
        $master = $this->createMasterTenant();
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_CUSTOMER), ['*']);

        $this->postJson('/api/flights/bookings', [
            'legs' => [['supplier_code' => 'MOCKAIR', 'external_id' => 'X1']],
            'travel_date' => now()->addDays(20)->toDateString(),
            'passengers' => ['' => ['passenger_type' => 'pilot']],
        ])->assertStatus(422)->assertJsonValidationErrors(['passengers..first_name', 'passengers..passenger_type']);
    }

    public function test_loyalty_settings_reject_an_out_of_range_rate_under_an_empty_key(): void
    {
        $wl = $this->createChildTenant($this->createMasterTenant(), Tenant::TYPE_WHITE_LABEL);
        Sanctum::actingAs($this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN), ['*']);

        $this->putJson('/api/loyalty/programme', ['mode' => 'master', 'services' => ['' => ['earn_percent' => 500]]])
            ->assertStatus(422)->assertJsonValidationErrors(['services..earn_percent']);
    }

    public function test_amplified_json_keys_are_refused_quickly_before_auth(): void
    {
        // ~200 KB key repeated over 120 items: before 12.74 TrimStrings built
        // ~24 MB+ of key strings per pass; now it's capped at 20 MB and the
        // request ends with 413 before any route or auth runs.
        $body = json_encode([str_repeat('k', 200_000) => array_fill(0, 120, ' x ')]);
        $started = microtime(true);
        $this->call('POST', '/api/auth/login', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body)
            ->assertStatus(413);
        $this->assertLessThan(5, microtime(true) - $started);
    }

    public function test_ordinary_json_bodies_still_pass_the_input_cleaners(): void
    {
        $master = $this->createMasterTenant();
        $this->seed(HolidaySamplePackageSeeder::class);
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_CUSTOMER), ['*']);

        $this->postJson('/api/packages/'.self::PACKAGE.'/quote', ['travelers' => [
            ['occupancy_type' => 'adult_sharing'], ['occupancy_type' => 'adult_sharing'],
        ]])->assertOk()->assertJsonCount(2, 'data.travelers');
    }
}
