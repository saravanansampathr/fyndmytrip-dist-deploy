<?php

namespace Tests\Feature;

use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** CRM coupons: create, banner preview, publish to the website, unpublish. */
class CouponAdminTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('public');
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_coupon_banner_and_publish_flow(): void
    {
        $master = $this->createMasterTenant();
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_SUPER_ADMIN));

        $c = $this->postJson('/api/admin/coupons', ['discount_type' => 'flat', 'value' => 750, 'min_booking_amount' => 5000,
            'applicable_modules' => ['hotel'], 'valid_from' => now()->subDay()->toDateString(), 'valid_to' => now()->addMonth()->toDateString(), 'status' => 'active'])
            ->assertCreated()->json('data');
        $this->assertSame('STAY750', $c['code']);
        $this->assertSame('Flat ₹750 OFF', $c['headline']);
        $this->assertSame('on hotels over ₹5,000', $c['subline']);

        $url = $this->postJson("/api/admin/coupons/{$c['id']}/banner", ['style' => 'navy'])->assertOk()->json('data.image_url');
        $path = substr(parse_url($url, PHP_URL_PATH), strlen('/storage/'));
        Storage::disk('public')->assertExists($path);
        [$w, $h] = getimagesizefromstring(Storage::disk('public')->get($path));
        $this->assertSame([1200, 500], [$w, $h]);
        $this->assertSame([], $this->getJson('/api/content?type=offer&module=hotel')->json('data.offer'), 'not on the site before publishing');

        $this->postJson("/api/admin/coupons/{$c['id']}/publish", ['image_url' => $url])->assertOk()->assertJsonPath('data.offer.is_live', true);
        $offer = $this->getJson('/api/content?type=offer&module=hotel')->json('data.offer.0');
        $this->assertSame('STAY750', $offer['data']['coupon_code']);
        $this->assertSame('/hotels', $offer['link_url']);
        $this->assertSame($url, $offer['image_url']);

        $this->postJson("/api/admin/coupons/{$c['id']}/unpublish")->assertOk()->assertJsonPath('data.offer.is_live', false);
        $this->assertSame([], $this->getJson('/api/content?type=offer&module=hotel')->json('data.offer'));
        $this->assertCount(1, $this->getJson('/api/admin/coupons')->assertOk()->json('data'));
    }

    public function test_draft_coupon_cannot_be_published_and_agents_cannot_manage_coupons(): void
    {
        $master = $this->createMasterTenant();
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_SUPER_ADMIN));
        $id = $this->postJson('/api/admin/coupons', ['code' => 'try10', 'discount_type' => 'percentage', 'value' => 10,
            'valid_from' => now()->toDateString(), 'valid_to' => now()->addDays(3)->toDateString()])->assertCreated()->json('data.id');
        $this->postJson("/api/admin/coupons/$id/publish", ['image_url' => 'https://x.example/b.jpg'])->assertStatus(422);
        $this->postJson('/api/admin/coupons', ['code' => 'TRY10', 'discount_type' => 'flat', 'value' => 5, 'valid_from' => now()->toDateString(), 'valid_to' => now()->addDay()->toDateString()])->assertStatus(422);

        Sanctum::actingAs($this->createUserForTenant($this->createChildTenant($master, Tenant::TYPE_AGENT), User::ROLE_AGENT));
        $this->getJson('/api/admin/coupons')->assertForbidden();
    }
}
