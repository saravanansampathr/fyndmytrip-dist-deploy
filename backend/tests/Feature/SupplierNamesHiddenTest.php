<?php

namespace Tests\Feature;

use App\Domains\Auth\Models\ApiPartnerCredential;
use App\Domains\Suppliers\Adapters\MockFlightSupplierAdapter;
use App\Domains\Suppliers\Adapters\MockHotelSupplierAdapter;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Middleware\HideSupplierCodes;
use App\Models\User;
use App\Support\Security\SupplierAlias;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * The owner's rule (Jan 2027): the public never learns which suppliers we use. Only
 * FyndMyTrip's own back office sees supplier codes and names; agents, partner admins of
 * agent accounts and partner API users get stand-ins, and brand words in text are swapped.
 */
class SupplierNamesHiddenTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function master(): Tenant
    {
        $master = $this->createMasterTenant();
        $s = Supplier::create(['code' => 'MOCKAIR', 'name' => 'Mock Air Desk', 'supported_modules' => ['flight'], 'adapter_class' => MockFlightSupplierAdapter::class]);
        // The TRIPJACK catalogue row comes with the migrations; its name is what the public must not read.
        Supplier::query()->updateOrCreate(['code' => 'TRIPJACK'], ['name' => 'TripJack', 'supported_modules' => ['flight'], 'adapter_class' => \App\Domains\Suppliers\Adapters\TripJackSupplierAdapter::class]);
        TenantSupplierConfig::create(['tenant_id' => $master->id, 'supplier_id' => $s->id, 'credentials_encrypted' => ['api_key' => 't'], 'is_active' => true, 'priority_order' => 1]);

        return $master;
    }

    protected function search(array $headers = []): array
    {
        return $this->postJson('/api/flights/search', ['origin' => 'DEL', 'destination' => 'BOM', 'departure_date' => now()->addDays(10)->toDateString()], $headers)
            ->assertOk()->json('data.legs.0.offers.0');
    }

    public function test_an_agent_accounts_admin_sees_a_stand_in(): void
    {
        $master = $this->master();
        $agency = $this->createChildTenant($master, Tenant::TYPE_AGENT);
        $admin = $this->createUserForTenant($agency, User::ROLE_PARTNER_ADMIN);
        $this->assertFalse(HideSupplierCodes::seesRealCodes($admin));

        Sanctum::actingAs($admin, ['*']);
        $offer = $this->search();
        $this->assertTrue(SupplierAlias::isAlias($offer['supplier_code']));
        $this->assertStringNotContainsString('MOCKAIR', json_encode($offer));
        $this->assertStringNotContainsString('Mock Air Desk', json_encode($offer));
    }

    public function test_master_back_office_keeps_the_real_code(): void
    {
        $master = $this->master();
        $this->assertTrue(HideSupplierCodes::seesRealCodes($this->createUserForTenant($master, User::ROLE_STAFF_USER)));
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_SUPER_ADMIN), ['*']);
        $this->assertSame('MOCKAIR', $this->search()['supplier_code']);
    }

    public function test_the_partner_api_gets_stand_ins_and_still_books_with_them(): void
    {
        $master = $this->createMasterTenant();
        $s = Supplier::create(['code' => 'MOCKHOTEL', 'name' => 'MOCKHOTEL', 'supported_modules' => ['hotel'], 'adapter_class' => MockHotelSupplierAdapter::class]);
        TenantSupplierConfig::create(['tenant_id' => $master->id, 'supplier_id' => $s->id, 'credentials_encrypted' => ['api_key' => 'x'], 'is_active' => true, 'priority_order' => 1]);
        $partner = $this->createChildTenant($master, Tenant::TYPE_API_PARTNER);
        $this->createUserForTenant($partner, User::ROLE_API_USER);
        $cred = ApiPartnerCredential::withoutTenantScope()->create([
            'tenant_id' => $partner->id, 'label' => 'Test', 'client_secret_hash' => Hash::make('s3cret'),
            'allowed_domain' => 'partner.example.com', 'allowed_scopes' => ['hotel'], 'rate_limit_per_min' => 30, 'is_active' => true,
        ]);
        $token = $this->postJson('/api/partner/v1/token', ['client_id' => $cred->client_id, 'client_secret' => 's3cret'])->assertOk()->json('access_token');
        $auth = ['Authorization' => 'Bearer '.$token];

        $res = $this->postJson('/api/partner/v1/hotels/search', [
            'city' => 'Goa', 'check_in_date' => now()->addDays(15)->toDateString(), 'check_out_date' => now()->addDays(17)->toDateString(), 'rooms' => 1, 'guests' => 2,
        ], $auth)->assertOk();
        $this->assertStringNotContainsString('MOCKHOTEL', $res->getContent());
        $code = (string) $res->json('data.offers.0.supplier_code');
        $this->assertTrue(SupplierAlias::isAlias($code));
        $this->assertSame('MOCKHOTEL', SupplierAlias::decode($code));
    }

    public function test_names_under_supplier_keys_and_brand_words_in_text_are_swapped(): void
    {
        $this->master();
        $mw = new HideSupplierCodes;
        $encode = (new \ReflectionClass($mw))->getMethod('encode');
        $data = [
            'supplier' => 'TRIPJACK',
            'supplier_name' => 'TripJack',
            'legs' => [['return_supplier_code' => 'TBO']],
            'note' => 'Sent to TripJack; TripSafe cover; Akbar Travels Online',
            'traveller' => 'AKBAR KHAN',
            'badge' => ['supplier_code' => 'OWN_INVENTORY'],
        ];
        $this->assertTrue($encode->invokeArgs($mw, [&$data, []]));

        $this->assertSame(SupplierAlias::encode('TRIPJACK'), $data['supplier']);
        $this->assertSame(SupplierAlias::encode('TRIPJACK'), $data['supplier_name']);
        $this->assertSame(SupplierAlias::encode('TBO'), $data['legs'][0]['return_supplier_code']);
        $this->assertSame('Sent to our supplier; our supplier cover; our supplier', $data['note']);
        $this->assertSame('AKBAR KHAN', $data['traveller'], 'a traveller who shares a name is left alone');
        $this->assertSame('OWN_INVENTORY', $data['badge']['supplier_code']);
    }

    public function test_a_white_label_owner_sees_only_its_own_connections(): void
    {
        $master = $this->master();
        $wl = $this->createChildTenant($master, Tenant::TYPE_WHITE_LABEL);
        $own = Supplier::create(['code' => 'OWNAIR', 'name' => 'Own Air Desk', 'supported_modules' => ['flight'], 'adapter_class' => MockFlightSupplierAdapter::class]);
        TenantSupplierConfig::withoutGlobalScopes()->create(['tenant_id' => $wl->id, 'supplier_id' => $own->id, 'credentials_encrypted' => ['api_key' => 'w'], 'is_active' => true, 'priority_order' => 1]);
        $owner = $this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN);

        $mw = new HideSupplierCodes;
        $ref = new \ReflectionClass($mw);
        $visible = $ref->getMethod('codesVisibleTo')->invoke($mw, $owner);
        $this->assertSame(['OWNAIR'], $visible);

        $data = ['a' => ['supplier_code' => 'OWNAIR'], 'b' => ['supplier_code' => 'TRIPJACK']];
        $ref->getMethod('encode')->invokeArgs($mw, [&$data, $visible]);
        $this->assertSame('OWNAIR', $data['a']['supplier_code']);
        $this->assertSame(SupplierAlias::encode('TRIPJACK'), $data['b']['supplier_code']);
    }
}
