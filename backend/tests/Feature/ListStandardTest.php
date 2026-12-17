<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Suppliers\Models\MarkupRule;
use App\Domains\Support\Models\SupportTicket;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Every list speaks the same language (Concerns\ListsRecords): page and
 * per_page 25/50/100/custom (max 500), from/to dates, status, user_id and
 * q, and always says how many rows there are. Bad input is a 422, never a
 * server error.
 */
class ListStandardTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->master = $this->createMasterTenant();
        $this->admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN, ['email' => 'admin@list.test']);
        Sanctum::actingAs($this->admin, ['*']);
    }

    protected function bookings(int $n, array $attrs = []): void
    {
        for ($i = 0; $i < $n; $i++) {
            $b = Booking::withoutTenantScope()->create(array_merge([
                'tenant_id' => $this->master->id, 'created_by_user_id' => $this->admin->id, 'module' => Booking::MODULE_FLIGHT,
                'supplier_code' => 'MOCKAIR', 'gross_amount' => '1000.00', 'total_amount' => '1000.00', 'supplier_net_amount' => '900.00',
                'currency' => 'INR', 'status' => Booking::STATUS_TICKETED, 'passenger_count' => 1, 'travel_date_start' => now()->addDays(20)->toDateString(), 'contact_email' => "pax{$i}@list.test",
            ], array_diff_key($attrs, ['created_at' => 1])));
            if (isset($attrs['created_at'])) {
                DB::table('bookings')->where('id', $b->id)->update(['created_at' => $attrs['created_at']]);
            }
        }
    }

    public function test_page_size_is_clamped_and_never_a_server_error(): void
    {
        $this->bookings(30);

        $this->getJson('/api/flights/bookings?per_page=-5')->assertOk()->assertJsonPath('meta.per_page', 25);
        $this->getJson('/api/flights/bookings?per_page=0')->assertOk()->assertJsonPath('meta.per_page', 25);
        $this->getJson('/api/flights/bookings?per_page=abc')->assertOk()->assertJsonPath('meta.per_page', 25);
        $this->getJson('/api/flights/bookings?per_page=100000')->assertOk()->assertJsonPath('meta.per_page', 500);
        $this->getJson('/api/flights/bookings?per_page=all')->assertOk()->assertJsonPath('meta.per_page', 500);
        $this->getJson('/api/flights/bookings?page=-3')->assertOk()->assertJsonPath('meta.current_page', 1);
        foreach ([25, 50, 100] as $size) {
            $this->getJson("/api/flights/bookings?per_page={$size}")->assertOk()->assertJsonPath('meta.per_page', $size)->assertJsonPath('meta.total', 30);
        }
        $this->getJson('/api/flights/bookings?per_page=7&page=5')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.last_page', 5);
        $this->getJson('/api/tenants?per_page=-1')->assertOk();
    }

    public function test_bad_dates_are_a_422_not_a_server_error(): void
    {
        foreach (['/api/my-bookings', '/api/quotes', '/api/flights/bookings', '/api/support-tickets', '/api/markup-rules'] as $url) {
            $this->getJson($url.'?from=abc')->assertStatus(422)->assertJsonValidationErrors('from');
            $this->getJson($url.'?to=2026-02-31')->assertStatus(422)->assertJsonValidationErrors('to');
        }
        $this->getJson('/api/my-bookings?from=2026-01-01&to=2026-01-31')->assertOk();
    }

    public function test_date_status_user_and_search_filters(): void
    {
        $other = $this->createUserForTenant($this->master, User::ROLE_STAFF, ['email' => 'staff@list.test']);
        $this->bookings(3, ['created_at' => '2025-01-10 10:00:00']);
        $this->bookings(2, ['created_at' => '2025-03-10 10:00:00', 'status' => Booking::STATUS_CANCELLED]);
        $this->bookings(4, ['created_by_user_id' => $other->id, 'status' => Booking::STATUS_HELD, 'contact_email' => 'needle@list.test']);

        $this->getJson('/api/flights/bookings?from=2025-01-01&to=2025-01-31')->assertJsonPath('meta.total', 3);
        // date_from/date_to aliases and a reversed range both work.
        $this->getJson('/api/flights/bookings?date_from=2025-01-01&date_to=2025-03-31')->assertJsonPath('meta.total', 5);
        $this->getJson('/api/flights/bookings?from=2025-03-31&to=2025-01-01')->assertJsonPath('meta.total', 5);
        $this->getJson('/api/flights/bookings?status=cancelled')->assertJsonPath('meta.total', 2);
        $this->getJson('/api/flights/bookings?status=cancelled,held')->assertJsonPath('meta.total', 6);
        $this->getJson('/api/flights/bookings?status=all')->assertJsonPath('meta.total', 9);
        $this->getJson('/api/flights/bookings?user_id='.$other->id)->assertJsonPath('meta.total', 4);
        $this->getJson('/api/flights/bookings?q=needle')->assertJsonPath('meta.total', 4);
        $this->getJson('/api/flights/bookings?q=100%25')->assertJsonPath('meta.total', 0);

        $this->getJson('/api/my-bookings?user_id='.$other->id)->assertJsonPath('total', 4);
        $this->getJson('/api/my-bookings?q=needle')->assertJsonPath('total', 4);
        $this->getJson('/api/my-bookings?status=cancelled,held')->assertJsonPath('total', 6);
        $this->getJson('/api/reports/bookings?from=2024-01-01&to=2030-12-31&user_id='.$other->id)->assertJsonPath('meta.total', 4);
    }

    public function test_whole_lists_report_total_and_page_on_request(): void
    {
        foreach (range(1, 30) as $i) {
            MarkupRule::withoutTenantScope()->create([
                'tenant_id' => $this->master->id, 'name' => "Rule {$i}", 'module' => $i % 2 ? 'flight' : 'hotel',
                'rule_type' => 'percentage', 'config' => ['value' => 2], 'applies_to_role' => 'all', 'is_active' => $i <= 20,
            ]);
        }

        // Old screens: every row, plus meta.total.
        $this->getJson('/api/markup-rules')->assertOk()->assertJsonCount(30, 'data')->assertJsonPath('meta.total', 30);
        // One page on request.
        $this->getJson('/api/markup-rules?per_page=25&page=2')->assertOk()->assertJsonCount(5, 'data')
            ->assertJsonPath('meta.total', 30)->assertJsonPath('meta.last_page', 2)->assertJsonPath('meta.from', 26);
        $this->getJson('/api/markup-rules?status=inactive')->assertJsonPath('meta.total', 10);
        $this->getJson('/api/markup-rules?status=active')->assertJsonPath('meta.total', 20);
        $this->getJson('/api/markup-rules?q=Rule 3')->assertJsonPath('meta.total', 2);
    }

    public function test_tickets_and_wallet_statement_filters(): void
    {
        $raiser = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        $this->bookings(1);
        $bookingId = Booking::withoutTenantScope()->value('id');
        foreach (range(1, 6) as $i) {
            SupportTicket::query()->create(['tenant_id' => $this->master->id, 'booking_id' => $bookingId, 'category' => SupportTicket::CATEGORIES[0], 'subject' => $i <= 2 ? "Refund {$i}" : "Seat {$i}",
                'description' => 'x', 'status' => $i <= 3 ? SupportTicket::STATUS_OPEN : 'resolved', 'raised_by_user_id' => $i <= 4 ? $raiser->id : $this->admin->id]);
        }
        $this->getJson('/api/support-tickets?q=refund')->assertJsonPath('meta.total', 2);
        $this->getJson('/api/support-tickets?search=refund')->assertJsonPath('meta.total', 2);
        $this->getJson('/api/support-tickets?user_id='.$raiser->id)->assertJsonPath('meta.total', 4);
        $this->getJson('/api/support-tickets?status=open')->assertJsonPath('meta.total', 3);

        $wallet = $this->walletFor($this->admin);
        $svc = app(WalletService::class);
        $svc->credit($wallet, '500.00', WalletLedgerEntry::REF_TOPUP);
        $svc->credit($wallet, '200.00', WalletLedgerEntry::REF_TOPUP);
        $this->getJson('/api/wallet/statement?per_page=1')->assertOk()->assertJsonPath('total', 2)->assertJsonCount(1, 'data');
        $this->getJson('/api/wallet/statement?from=2001-01-01&to=2001-01-02')->assertJsonPath('total', 0);
    }
}
