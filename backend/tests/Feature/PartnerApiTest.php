<?php

namespace Tests\Feature;

use App\Domains\Auth\Models\ApiPartnerCredential;
use App\Domains\Booking\Models\Booking;
use App\Domains\Suppliers\Adapters\MockHotelSupplierAdapter;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** The partner (Connect) API: token, scopes, origin, rate limit, and a full hotel booking. */
class PartnerApiTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected User $apiUser;

    protected function credential(array $overrides = []): array
    {
        $master = $this->createMasterTenant();
        $supplier = Supplier::create(['code' => 'MOCKHOTEL', 'name' => 'MOCKHOTEL', 'supported_modules' => ['hotel'], 'adapter_class' => MockHotelSupplierAdapter::class]);
        TenantSupplierConfig::create(['tenant_id' => $master->id, 'supplier_id' => $supplier->id, 'credentials_encrypted' => ['api_key' => 'x'], 'is_active' => true, 'priority_order' => 1]);

        $partner = $this->createChildTenant($master, Tenant::TYPE_API_PARTNER);
        $this->apiUser = $this->createUserForTenant($partner, User::ROLE_API_USER);
        app(WalletService::class)->credit($this->walletFor($this->apiUser), '100000.00', WalletLedgerEntry::REF_TOPUP);

        $credential = ApiPartnerCredential::withoutTenantScope()->create(array_merge([
            'tenant_id' => $partner->id,
            'label' => 'Test',
            'client_secret_hash' => Hash::make('s3cret'),
            'allowed_domain' => 'partner.example.com',
            'allowed_scopes' => ['hotel'],
            'rate_limit_per_min' => 30,
            'is_active' => true,
        ], $overrides));

        return [$credential->client_id, 's3cret', $credential];
    }

    protected function token(string $id, string $secret): string
    {
        return $this->postJson('/api/partner/v1/token', ['client_id' => $id, 'client_secret' => $secret])->assertOk()->json('access_token');
    }

    public function test_a_partner_books_a_hotel_end_to_end_from_its_wallet(): void
    {
        [$id, $secret] = $this->credential();
        $auth = ['Authorization' => 'Bearer '.$this->token($id, $secret)];

        $this->getJson('/api/partner/v1/me', $auth)->assertOk()->assertJsonPath('data.wallet.balance', '100000.00');

        $in = now()->addDays(15)->toDateString();
        $out = now()->addDays(17)->toDateString();
        $offer = $this->postJson('/api/partner/v1/hotels/search', ['city' => 'Goa', 'check_in_date' => $in, 'check_out_date' => $out, 'rooms' => 1, 'guests' => 2], $auth)
            ->assertOk()->json('data.offers.0');
        $this->assertArrayNotHasKey('net_amount', $offer);

        $hold = $this->postJson('/api/partner/v1/hotels/bookings', [
            'supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'segment' => $offer['segments'][0],
            'check_in_date' => $in, 'check_out_date' => $out, 'rooms' => 1, 'guests' => [['name' => 'Asha', 'age' => 30], ['name' => 'Ravi', 'age' => 31]],
        ], $auth)->assertCreated()->json('data');
        $this->assertEqualsWithDelta((float) $offer['gross_amount'], (float) $hold['total_amount'], 0.01);

        $this->postJson("/api/partner/v1/hotels/bookings/{$hold['id']}/confirm", [], $auth)->assertOk();
        $booking = $this->getJson("/api/partner/v1/bookings/{$hold['id']}", $auth)->assertOk()->json('data');
        $this->assertContains($booking['status'], [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED]);
        $this->assertSame(1, $this->getJson('/api/partner/v1/bookings', $auth)->assertOk()->json('meta.total'));

        $this->postJson("/api/partner/v1/bookings/{$hold['id']}/cancel", [], $auth)->assertOk();
    }

    public function test_bad_secret_scope_origin_and_revocation_are_refused(): void
    {
        [$id, $secret, $credential] = $this->credential();
        $this->postJson('/api/partner/v1/token', ['client_id' => $id, 'client_secret' => 'wrong'])->assertUnauthorized();

        $auth = ['Authorization' => 'Bearer '.$this->token($id, $secret)];
        $this->postJson('/api/partner/v1/flights/search', ['origin' => 'DEL', 'destination' => 'BOM', 'departure_date' => now()->addDays(5)->toDateString(), 'adults' => 1], $auth)->assertForbidden();
        $this->getJson('/api/partner/v1/me', $auth + ['Origin' => 'https://evil.example.org'])->assertForbidden();
        $this->getJson('/api/partner/v1/me', $auth + ['Origin' => 'https://www.partner.example.com'])->assertOk();

        // A normal portal login token can't be used on the partner API.
        $portal = $this->apiUser->createToken('portal')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/partner/v1/me', ['Authorization' => 'Bearer '.$portal])->assertUnauthorized();

        $credential->update(['is_active' => false]);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/partner/v1/me', $auth)->assertUnauthorized();
    }

    public function test_rate_limit_applies_per_credential(): void
    {
        [$id, $secret] = $this->credential(['rate_limit_per_min' => 2]);
        $auth = ['Authorization' => 'Bearer '.$this->token($id, $secret)];
        $this->getJson('/api/partner/v1/me', $auth)->assertOk();
        $this->getJson('/api/partner/v1/me', $auth)->assertOk();
        $this->getJson('/api/partner/v1/me', $auth)->assertStatus(429);
    }

    public function test_test_keys_work_only_on_the_test_server_and_live_keys_only_on_live(): void
    {
        [$id, $secret, $credential] = $this->credential(['environment' => ApiPartnerCredential::ENV_TEST]);

        // This server is live (the default): a test key gets no token.
        $this->postJson('/api/partner/v1/token', ['client_id' => $id, 'client_secret' => $secret])
            ->assertForbidden()->assertJsonPath('message', 'This is a test key. Use it on the test (sandbox) API, not the live API.');

        config(['partner_api.environment' => 'test']);
        $auth = ['Authorization' => 'Bearer '.$this->token($id, $secret)];
        $this->getJson('/api/partner/v1/me', $auth)->assertOk()->assertJsonPath('data.environment', 'test');

        // A token issued on the test server stops working if the server is live.
        config(['partner_api.environment' => 'live']);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/partner/v1/me', $auth)->assertForbidden();

        $credential->update(['environment' => ApiPartnerCredential::ENV_LIVE]);
        $this->app['auth']->forgetGuards();
        $this->token($id, $secret);
    }

    public function test_server_address_list_is_enforced(): void
    {
        [$id, $secret, $credential] = $this->credential(['allowed_ips' => ['203.0.113.0/24', '2001:db8::1']]);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
            ->postJson('/api/partner/v1/token', ['client_id' => $id, 'client_secret' => $secret])->assertForbidden();

        $token = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->postJson('/api/partner/v1/token', ['client_id' => $id, 'client_secret' => $secret])->assertOk()->json('access_token');
        $auth = ['Authorization' => 'Bearer '.$token];
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->getJson('/api/partner/v1/me', $auth)->assertOk();

        // The token alone is not enough from another address.
        $this->app['auth']->forgetGuards();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->getJson('/api/partner/v1/me', $auth)->assertForbidden();

        // An empty list means any address.
        $credential->update(['allowed_ips' => []]);
        $this->app['auth']->forgetGuards();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->getJson('/api/partner/v1/me', $auth)->assertOk();
    }

    public function test_a_resent_hold_or_confirm_with_the_same_idempotency_key_runs_once(): void
    {
        [$id, $secret] = $this->credential();
        $auth = ['Authorization' => 'Bearer '.$this->token($id, $secret)];

        $in = now()->addDays(15)->toDateString();
        $out = now()->addDays(17)->toDateString();
        $offer = $this->postJson('/api/partner/v1/hotels/search', ['city' => 'Goa', 'check_in_date' => $in, 'check_out_date' => $out, 'rooms' => 1, 'guests' => 2], $auth)
            ->assertOk()->json('data.offers.0');
        $body = [
            'supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'segment' => $offer['segments'][0],
            'check_in_date' => $in, 'check_out_date' => $out, 'rooms' => 1, 'guests' => [['name' => 'Asha', 'age' => 30], ['name' => 'Ravi', 'age' => 31]],
        ];

        $first = $this->postJson('/api/partner/v1/hotels/bookings', $body, $auth + ['Idempotency-Key' => 'hold-1'])->assertCreated();
        $again = $this->postJson('/api/partner/v1/hotels/bookings', $body, $auth + ['Idempotency-Key' => 'hold-1'])->assertCreated();
        $again->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($first->json('data.id'), $again->json('data.id'));
        $this->assertSame(1, Booking::withoutTenantScope()->count(), 'a resent hold must not book twice');

        // The same key for a different request is refused.
        $other = $body;
        $other['guests'][0]['name'] = 'Someone Else';
        $this->postJson('/api/partner/v1/hotels/bookings', $other, $auth + ['Idempotency-Key' => 'hold-1'])->assertStatus(422);

        $bookingId = $first->json('data.id');
        $wallet = $this->walletFor($this->apiUser);
        $before = (string) $wallet->fresh()->balance;
        $this->postJson("/api/partner/v1/hotels/bookings/{$bookingId}/confirm", [], $auth + ['Idempotency-Key' => 'pay-1'])->assertOk();
        $afterFirst = (string) $wallet->fresh()->balance;
        $this->assertNotSame($before, $afterFirst);
        $this->postJson("/api/partner/v1/hotels/bookings/{$bookingId}/confirm", [], $auth + ['Idempotency-Key' => 'pay-1'])
            ->assertOk()->assertHeader('Idempotent-Replayed', 'true');
        $this->assertSame($afterFirst, (string) $wallet->fresh()->balance, 'a resent confirm must not pay twice');
    }

    public function test_admin_sets_key_environment_and_server_addresses(): void
    {
        [, , $credential] = $this->credential();
        $admin = $this->createUserForTenant($this->createMasterTenant(), User::ROLE_SUPER_ADMIN);
        $tenantId = $credential->tenant_id;
        Sanctum::actingAs($admin, ['*']);

        $made = $this->postJson("/api/tenants/{$tenantId}/api-credentials", [
            'allowed_domain' => 'partner.example.com', 'allowed_scopes' => ['hotel'], 'allowed_ips' => ['203.0.113.0/24'],
        ])->assertCreated();
        // Made on the live server with no choice given: a live key.
        $made->assertJsonPath('data.environment', 'live')->assertJsonPath('data.allowed_ips', ['203.0.113.0/24']);

        $this->postJson("/api/tenants/{$tenantId}/api-credentials", [
            'allowed_domain' => 'partner.example.com', 'environment' => 'test',
        ])->assertCreated()->assertJsonPath('data.environment', 'test');

        $this->postJson("/api/tenants/{$tenantId}/api-credentials", [
            'allowed_domain' => 'partner.example.com', 'allowed_ips' => ['not-an-ip'],
        ])->assertStatus(422);
        $this->postJson("/api/tenants/{$tenantId}/api-credentials", [
            'allowed_domain' => 'partner.example.com', 'environment' => 'production',
        ])->assertStatus(422);
    }

    public function test_docs_are_published(): void
    {
        $this->getJson('/api/partner/v1/openapi.json')->assertOk()->assertJsonPath('info.title', 'FyndMyTrip Partner API');
        $this->get('/api/partner/v1/docs')->assertOk()->assertSee('redoc', false)
            // The API's deny-everything policy would block Redoc and show a blank page.
            ->assertHeader('Content-Security-Policy', \App\Http\Controllers\Api\PartnerApiController::DOCS_CSP);
    }
}
