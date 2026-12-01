<?php

namespace Tests\Feature;

use App\Domains\MobileApps\Models\MobileApp;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/** White-label partner apps: access, validation, image checks, checklist, submit, build config. */
class MobileAppTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected function setUp(): void
    {
        parent::setUp();
        $this->master = $this->createMasterTenant();
    }

    protected function partner(array $attrs = []): array
    {
        $t = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, $attrs + ['name' => 'Acme Travel', 'custom_domain' => 'acmetravel.com']);
        $admin = $this->createUserForTenant($t, User::ROLE_PARTNER_ADMIN);

        return [$t, $admin];
    }

    /** A real PNG of the given size; alpha = RGBA colour type. */
    protected function png(int $w, int $h, bool $alpha = false): UploadedFile
    {
        $ct = $alpha ? 6 : 2;
        $bpp = $alpha ? 4 : 3;
        $chunk = fn ($type, $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $raw = str_repeat("\0".str_repeat("\x10\x60\xd0".($alpha ? "\xff" : ''), $w), $h);
        $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $w, $h, 8, $ct, 0, 0, 0)).$chunk('IDAT', gzcompress($raw)).$chunk('IEND', '');
        $path = tempnam(sys_get_temp_dir(), 'png');
        file_put_contents($path, $png);

        return new UploadedFile($path, "img-{$w}x{$h}.png", 'image/png', null, true);
    }

    protected function fill(Tenant $t, array $over = []): void
    {
        $this->putJson("/api/tenants/{$t->id}/mobile-app", $over + [
            'app_name' => 'Acme Travel', 'app_id' => 'com.acmetravel.app', 'primary_color' => '#0055aa', 'secondary_color' => '#102040',
            'privacy_policy_url' => 'https://acmetravel.com/privacy-policy', 'support_email' => 'help@acmetravel.com',
            'short_description' => 'Book flights, hotels and holidays with Acme Travel.',
            'full_description' => str_repeat('Acme Travel helps families in Pune plan holidays, book flights, hotels and buses with 24x7 support. ', 3),
        ])->assertOk();
    }

    public function test_partner_sees_suggested_defaults_from_their_site(): void
    {
        [$t, $admin] = $this->partner();
        Sanctum::actingAs($admin, ['*']);
        $r = $this->getJson("/api/tenants/{$t->id}/mobile-app")->assertOk();
        $this->assertFalse($r->json('data.saved'));
        $this->assertSame('Acme Travel', $r->json('data.app_name'));
        $this->assertSame('com.acmetravel.app', $r->json('data.app_id'));
        $this->assertSame('https://acmetravel.com/privacy-policy', $r->json('data.privacy_policy_url'));
        $this->assertSame('acmetravel.com', $r->json('data.storefront_host'));
        $this->assertFalse($r->json('readiness.build_ready'));
        $this->assertFalse($r->json('can_manage_build'));
        $keys = array_column($r->json('checklist'), 'key');
        foreach (['app_name', 'app_id', 'icon', 'apple_team', 'apple_access', 'play_account', 'privacy', 'reviewer', 'distinct', 'shots_apple', 'shots_play', 'deletion'] as $k) {
            $this->assertContains($k, $keys);
        }
    }

    public function test_access_is_limited_to_own_white_label_account(): void
    {
        [$t] = $this->partner();
        [$other, $otherAdmin] = $this->partner(['name' => 'Other Co', 'custom_domain' => 'other.example']);
        Sanctum::actingAs($otherAdmin, ['*']);
        $this->getJson("/api/tenants/{$t->id}/mobile-app")->assertForbidden();
        $this->putJson("/api/tenants/{$t->id}/mobile-app", ['app_name' => 'X'])->assertForbidden();
        $this->getJson('/api/admin/mobile-apps')->assertForbidden();
        $this->getJson("/api/tenants/{$other->id}/mobile-app/build-config")->assertForbidden();

        $agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        Sanctum::actingAs($this->createUserForTenant($agency, User::ROLE_AGENT), ['*']);
        $this->getJson("/api/tenants/{$agency->id}/mobile-app")->assertStatus(422);
        $this->getJson("/api/tenants/{$t->id}/mobile-app")->assertForbidden();

        // Partner staff users (not the partner admin) cannot change the app.
        Sanctum::actingAs($this->createUserForTenant($t, User::ROLE_STAFF_USER), ['*']);
        $this->getJson("/api/tenants/{$t->id}/mobile-app")->assertForbidden();
    }

    public function test_validation_blocks_store_rule_breakers(): void
    {
        [$t, $admin] = $this->partner();
        Sanctum::actingAs($admin, ['*']);
        $url = "/api/tenants/{$t->id}/mobile-app";
        $this->putJson($url, ['app_id' => 'Com.Acme'])->assertStatus(422);
        $this->putJson($url, ['app_id' => 'acme'])->assertStatus(422);
        $this->putJson($url, ['app_id' => 'in.fyndmytrip.acme'])->assertStatus(422);
        $this->putJson($url, ['app_name' => 'Acme by FyndMyTrip'])->assertStatus(422);
        $this->putJson($url, ['app_name' => str_repeat('a', 31)])->assertStatus(422);
        $this->putJson($url, ['primary_color' => 'blue'])->assertStatus(422);
        $this->putJson($url, ['privacy_policy_url' => 'http://acmetravel.com/privacy'])->assertStatus(422);
        $this->putJson($url, ['apple_team_id' => 'ABC'])->assertStatus(422);
        $this->putJson($url, ['short_description' => str_repeat('x', 81)])->assertStatus(422);
        // Partners cannot move the build status themselves.
        $this->putJson($url, ['status' => 'live'])->assertForbidden();
        $this->putJson($url, ['steps' => ['apple_review' => ['status' => 'done']]])->assertForbidden();

        $this->putJson($url, ['apple_team_id' => 'ab12cd34ef'])->assertOk()->assertJsonPath('data.apple_team_id', 'AB12CD34EF');
        // App ID is unique across partners.
        $this->putJson($url, ['app_id' => 'com.acmetravel.app'])->assertOk();
        [$t2, $a2] = $this->partner(['name' => 'Zed Tours', 'custom_domain' => 'zedtours.in']);
        Sanctum::actingAs($a2, ['*']);
        $this->putJson("/api/tenants/{$t2->id}/mobile-app", ['app_id' => 'com.acmetravel.app'])->assertStatus(422);
        // Same app name as another partner fails the checklist.
        $r = $this->putJson("/api/tenants/{$t2->id}/mobile-app", ['app_name' => 'acme travel'])->assertOk();
        $this->assertFalse(collect($r->json('checklist'))->firstWhere('key', 'app_name')['ok']);
    }

    public function test_icon_and_screenshot_checks(): void
    {
        [$t, $admin] = $this->partner();
        Sanctum::actingAs($admin, ['*']);
        $url = "/api/tenants/{$t->id}/mobile-app/assets";
        $this->post($url, ['kind' => 'icon', 'file' => $this->png(512, 512)], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonFragment(['message' => 'The app icon must be exactly 1024 × 1024 pixels (this one is 512 × 512).']);
        $this->post($url, ['kind' => 'icon', 'file' => $this->png(1024, 1024, true)], ['Accept' => 'application/json'])->assertStatus(422);
        $r = $this->post($url, ['kind' => 'icon', 'file' => $this->png(1024, 1024)], ['Accept' => 'application/json'])->assertCreated();
        $this->assertTrue(collect($r->json('checklist'))->firstWhere('key', 'icon')['ok']);
        $this->assertStringContainsString('/api/media/', $r->json('data.icon_url'));

        $this->post($url, ['kind' => 'screenshot', 'file' => $this->png(400, 300)], ['Accept' => 'application/json'])->assertStatus(422);
        $r = $this->post($url, ['kind' => 'screenshot', 'file' => $this->png(1290, 2796)], ['Accept' => 'application/json'])->assertCreated();
        $shot = $r->json('data.screenshots.0');
        $this->assertTrue($shot['apple']);
        $this->assertFalse($shot['play'], '1290x2796 is more than 2:1, Google rejects it');
        $r = $this->post($url, ['kind' => 'screenshot', 'file' => $this->png(1080, 1920)], ['Accept' => 'application/json'])->assertCreated();
        $this->assertTrue($r->json('data.screenshots.1.play'));
        $this->assertFalse($r->json('data.screenshots.1.apple'));

        $this->deleteJson("/api/tenants/{$t->id}/mobile-app/screenshots/{$shot['id']}")->assertOk()->assertJsonCount(1, 'data.screenshots');
        $this->deleteJson("/api/tenants/{$t->id}/mobile-app/screenshots/999999")->assertNotFound();
    }

    public function test_submit_needs_build_items_then_staff_moves_it_through_the_stores(): void
    {
        [$t, $admin] = $this->partner();
        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/tenants/{$t->id}/mobile-app/submit")->assertStatus(422)->assertJsonFragment(['missing' => ['App icon (1024 × 1024 PNG, no transparency)']]);

        $this->fill($t);
        $this->post("/api/tenants/{$t->id}/mobile-app/assets", ['kind' => 'icon', 'file' => $this->png(1024, 1024)], ['Accept' => 'application/json'])->assertCreated();
        // The partner ticks "access given": the step goes to in progress for us to confirm.
        $r = $this->putJson("/api/tenants/{$t->id}/mobile-app", ['apple_team_id' => 'AB12CD34EF', 'apple_access_granted' => true, 'reviewer_email' => 'nobody@example.com', 'reviewer_password' => 'Review#2026'])->assertOk();
        $this->assertSame('in_progress', collect($r->json('data.step_list'))->firstWhere('key', 'apple_access')['status']);
        $this->assertTrue($r->json('data.has_reviewer_password'));
        $this->assertArrayNotHasKey('reviewer_password', $r->json('data'));
        $this->assertFalse(collect($r->json('checklist'))->firstWhere('key', 'reviewer')['ok'], 'reviewer must be a user of this partner');
        // An admin login is not accepted for the reviewers.
        $r = $this->putJson("/api/tenants/{$t->id}/mobile-app", ['reviewer_email' => $admin->email])->assertOk();
        $this->assertFalse(collect($r->json('checklist'))->firstWhere('key', 'reviewer')['ok']);
        $reviewer = $this->createUserForTenant($t, User::ROLE_CUSTOMER, ['email' => 'review@acmetravel.com']);
        $r = $this->putJson("/api/tenants/{$t->id}/mobile-app", ['reviewer_email' => $reviewer->email, 'reviewer_password' => ''])->assertOk();
        $this->assertTrue(collect($r->json('checklist'))->firstWhere('key', 'reviewer')['ok'], 'blank password keeps the saved one');

        $r = $this->postJson("/api/tenants/{$t->id}/mobile-app/submit")->assertOk();
        $this->assertSame('submitted', $r->json('data.status'));
        $this->postJson("/api/tenants/{$t->id}/mobile-app/submit")->assertStatus(422);
        $this->assertNotSame('Review#2026', MobileApp::query()->first()->getRawOriginal('reviewer_password'));

        // Platform staff: list, build config, statuses.
        $staff = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        Sanctum::actingAs($staff, ['*']);
        $list = $this->getJson('/api/admin/mobile-apps')->assertOk();
        $this->assertSame(1, $list->json('stats.waiting_build'));
        $this->assertSame('Acme Travel', $list->json('data.0.app_name'));
        $cfg = $this->getJson("/api/tenants/{$t->id}/mobile-app/build-config")->assertOk()->json('data');
        $this->assertSame('com.acmetravel.app', $cfg['app_id']);
        $this->assertSame('acmetravel.com', $cfg['storefront_host']);
        $this->assertSame('Review#2026', $cfg['review']['password']);
        $this->assertStringContainsString('/api/media/', $cfg['icon_url']);

        $r = $this->putJson("/api/tenants/{$t->id}/mobile-app", ['status' => 'testing', 'build_number' => 3, 'steps' => ['test_builds' => ['status' => 'done', 'note' => 'TestFlight 1.0.0 (3)'], 'bogus' => ['status' => 'done']]])->assertOk();
        $this->assertSame('done', collect($r->json('data.step_list'))->firstWhere('key', 'test_builds')['status']);
        $this->assertNotNull(collect($r->json('data.step_list'))->firstWhere('key', 'test_builds')['at']);
        $this->assertArrayNotHasKey('bogus', MobileApp::query()->first()->steps);
        $this->putJson("/api/tenants/{$t->id}/mobile-app", ['steps' => ['apple_review' => ['status' => 'maybe']]])->assertStatus(422);
        // After a store build the app ID is locked.
        $this->putJson("/api/tenants/{$t->id}/mobile-app", ['app_id' => 'com.acme.newapp'])->assertStatus(422);

        // Live: the website gets store links.
        $this->putJson("/api/tenants/{$t->id}/mobile-app", ['status' => 'live', 'play_store_url' => 'https://play.google.com/store/apps/details?id=com.acmetravel.app'])->assertOk();
        $this->assertNotNull(MobileApp::query()->first()->live_at);
        $this->app['auth']->forgetGuards(); // a visitor on the partner's site
        $cur = $this->withHeaders(['X-Storefront-Host' => 'acmetravel.com'])->getJson('/api/whitelabel/current')->assertOk();
        $this->assertSame('Acme Travel', $cur->json('data.mobile_app.name'));

        // The partner changing branding on a live app flags a new build.
        Sanctum::actingAs($admin, ['*']);
        $this->putJson("/api/tenants/{$t->id}/mobile-app", ['primary_color' => '#003377'])->assertOk();
        $this->assertStringContainsString('a new build is needed', (string) MobileApp::query()->first()->staff_note);
        // Saving again (same or other colours that day) does not repeat the note; saving unchanged values never adds it.
        $this->putJson("/api/tenants/{$t->id}/mobile-app", ['primary_color' => '#003388', 'app_name' => 'Acme Travel'])->assertOk();
        $this->assertSame(1, substr_count((string) MobileApp::query()->first()->staff_note, 'a new build is needed'));
        MobileApp::query()->update(['staff_note' => null]);
        $this->putJson("/api/tenants/{$t->id}/mobile-app", ['primary_color' => '#003388', 'app_name' => 'Acme Travel'])->assertOk();
        $this->assertNull(MobileApp::query()->first()->staff_note);
    }

    public function test_listing_must_not_copy_another_partner(): void
    {
        [$t, $admin] = $this->partner();
        Sanctum::actingAs($admin, ['*']);
        $this->fill($t);
        [$t2, $a2] = $this->partner(['name' => 'Zed Tours', 'custom_domain' => 'zedtours.in']);
        Sanctum::actingAs($a2, ['*']);
        $copy = str_repeat('Acme Travel helps families in Pune plan holidays, book flights, hotels and buses with 24x7 support. ', 3);
        $r = $this->putJson("/api/tenants/{$t2->id}/mobile-app", ['full_description' => str_replace('Acme Travel', 'Zed Tours', $copy)])->assertOk();
        $this->assertFalse(collect($r->json('checklist'))->firstWhere('key', 'distinct')['ok']);
        $r = $this->putJson("/api/tenants/{$t2->id}/mobile-app", ['full_description' => 'Zed Tours runs small-group treks across Ladakh and Spiti, with our own guides, camps and vehicles. Book a departure and pay in parts.'])->assertOk();
        $this->assertTrue(collect($r->json('checklist'))->firstWhere('key', 'distinct')['ok']);
        // Low contrast colour is flagged as advice.
        $r = $this->putJson("/api/tenants/{$t2->id}/mobile-app", ['primary_color' => '#ffee88'])->assertOk();
        $c = collect($r->json('checklist'))->firstWhere('key', 'contrast');
        $this->assertFalse($c['ok']);
        $this->assertNull($c['required']);
    }

    public function test_ci_build_endpoint_needs_the_token(): void
    {
        [$t, $admin] = $this->partner(['subdomain' => 'acme', 'custom_domain' => null]);
        Sanctum::actingAs($admin, ['*']);
        $this->fill($t, ['app_id' => 'com.acme.app']);
        $this->app['auth']->forgetGuards();

        config(['services.mobile_build.token' => '']);
        $this->getJson('/api/mobile-build/acme')->assertNotFound();
        config(['services.mobile_build.token' => str_repeat('k', 40)]);
        $this->getJson('/api/mobile-build/acme')->assertUnauthorized();
        $this->getJson('/api/mobile-build/acme', ['X-Build-Token' => 'wrong'])->assertUnauthorized();
        $ok = $this->getJson('/api/mobile-build/acme', ['X-Build-Token' => str_repeat('k', 40)])->assertOk();
        $this->assertSame('com.acme.app', $ok->json('data.app_id'));
        $this->assertSame('acme', $ok->json('data.slug'));
        $this->getJson('/api/mobile-build/'.$t->uuid, ['X-Build-Token' => str_repeat('k', 40)])->assertOk();
        $this->getJson('/api/mobile-build/nobody', ['X-Build-Token' => str_repeat('k', 40)])->assertNotFound();
    }
}
