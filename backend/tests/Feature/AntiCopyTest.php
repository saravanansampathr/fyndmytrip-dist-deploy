<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Suppliers\Adapters\MockFlightSupplierAdapter;
use App\Domains\Suppliers\Models\Supplier;
use App\Domains\Suppliers\Models\TenantSupplierConfig;
use App\Models\User;
use App\Support\Security\SupplierAlias;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Copy and clone deterrents on the API (docs/security/ANTI_COPY.md):
 * which suppliers we use stays private, and AI crawlers can't read the API.
 */
class AntiCopyTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function master()
    {
        $master = $this->createMasterTenant();
        $s = Supplier::create(['code' => 'MOCKAIR', 'name' => 'Mock air', 'supported_modules' => ['flight'], 'adapter_class' => MockFlightSupplierAdapter::class]);
        TenantSupplierConfig::create(['tenant_id' => $master->id, 'supplier_id' => $s->id, 'credentials_encrypted' => ['api_key' => 't'], 'is_active' => true, 'priority_order' => 1]);

        return $master;
    }

    protected function search(): array
    {
        return $this->postJson('/api/flights/search', ['origin' => 'DEL', 'destination' => 'BOM', 'departure_date' => now()->addDays(10)->toDateString()])
            ->assertOk()->json('data.legs.0.offers.0');
    }

    public function test_guests_and_travellers_see_a_stand_in_supplier_code_that_still_books(): void
    {
        $master = $this->master();

        $guest = $this->search();
        $this->assertTrue(SupplierAlias::isAlias($guest['supplier_code']));
        $this->assertStringNotContainsString('MOCKAIR', json_encode($guest));

        $customer = $this->createUserForTenant($master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($customer, ['*']);
        $offer = $this->search();
        $this->assertSame($guest['supplier_code'], $offer['supplier_code'], 'the same supplier always gets the same stand-in');

        $res = $this->postJson('/api/flights/bookings', [
            'legs' => [['supplier_code' => $offer['supplier_code'], 'external_id' => $offer['external_id'], 'segments' => $offer['segments']]],
            'travel_date' => now()->addDays(10)->toDateString(),
            'passengers' => [['first_name' => 'Asha', 'last_name' => 'Rao']],
        ])->assertSuccessful();

        $booking = Booking::withoutTenantScope()->findOrFail($res->json('data.id'));
        $this->assertSame('MOCKAIR', $booking->supplier_code, 'the booking keeps the real supplier');
        $this->assertStringNotContainsString('MOCKAIR', $res->getContent());
    }

    public function test_platform_staff_see_the_real_supplier_code(): void
    {
        $master = $this->master();
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_SUPER_ADMIN), ['*']);

        $this->assertSame('MOCKAIR', $this->search()['supplier_code']);
    }

    public function test_own_inventory_and_unknown_stand_ins_are_left_alone(): void
    {
        $this->assertTrue(SupplierAlias::isPublic('OWN_INVENTORY'));
        $this->assertNull(SupplierAlias::decode('sp_0000000000'));
        $this->assertNotSame(SupplierAlias::encode('TBO'), SupplierAlias::encode('TRIPJACK'));
    }

    public function test_ai_training_crawlers_cannot_read_the_api_but_ai_search_can(): void
    {
        $this->master();
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; GPTBot/1.2; +https://openai.com/gptbot)'])
            ->getJson('/api/packages')->assertStatus(403);
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)'])
            ->getJson('/api/visa')->assertStatus(403);
        // AI search may read it (the owner's choice): ChatGPT search, Claude, Perplexity.
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; OAI-SearchBot/1.0; +https://openai.com/searchbot'])
            ->getJson('/api/packages')->assertOk();
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ChatGPT-User/1.0; +https://openai.com/bot'])
            ->getJson('/api/packages')->assertOk();
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; PerplexityBot/1.0; +https://perplexity.ai/perplexitybot)'])
            ->getJson('/api/packages')->assertOk();
        $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/120.0 Mobile Safari/537.36'])
            ->getJson('/api/packages')->assertOk();
        $this->withHeaders(['User-Agent' => 'okhttp/4.12.0'])->getJson('/api/packages')->assertOk();
    }
}
