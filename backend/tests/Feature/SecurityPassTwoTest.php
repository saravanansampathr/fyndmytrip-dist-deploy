<?php

namespace Tests\Feature;

use App\Domains\Auth\Models\ApiPartnerCredential;
use App\Domains\Booking\Models\Booking;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantContext;
use App\Http\Middleware\ResolveTenant;
use App\Models\User;
use App\Support\Security\CsvSafe;
use App\Support\Security\MailEndpoint;
use App\Support\Security\PartnerDomain;
use App\Support\Security\SupplierEndpoint;
use App\Support\Security\UploadGuard;
use App\Support\Security\UrlGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Security pass 2 (Dec 25 2026): tenant isolation on record ids, web
 * addresses partners can claim, partner API tokens, uploads, links in emails
 * and exports. docs/security/SECURITY_PASS_2026-12-25.md lists each finding.
 */
class SecurityPassTwoTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected function booking(Tenant $t, User $u): Booking
    {
        return Booking::create([
            'tenant_id' => $t->id, 'created_by_user_id' => $u->id, 'module' => Booking::MODULE_FLIGHT,
            'supplier_code' => 'MOCKAIR', 'gross_amount' => '5000.00', 'supplier_net_amount' => '4700.00',
            'travel_date_start' => now()->addWeek()->toDateString(),
        ]);
    }

    /** Like production (one process per request): no tenant left over from an earlier request. */
    protected function freshRequest(): void
    {
        app(TenantContext::class)->clear();
        $this->app['auth']->forgetGuards();
    }

    // ---- C1: another account's booking by its number -------------------------

    public function test_an_agent_cannot_open_or_change_another_accounts_booking_by_id(): void
    {
        $master = $this->createMasterTenant();
        $a = $this->createChildTenant($master, Tenant::TYPE_AGENT, ['name' => 'Agent A']);
        $b = $this->createChildTenant($master, Tenant::TYPE_AGENT, ['name' => 'Agent B']);
        $userA = $this->createUserForTenant($a, User::ROLE_AGENT);
        $userB = $this->createUserForTenant($b, User::ROLE_AGENT);
        $bookingA = $this->booking($a, $userA);

        // The very first request in the process: nothing set the tenant before it.
        $this->freshRequest();
        Sanctum::actingAs($userB, ['*']);
        $this->getJson("/api/flights/bookings/{$bookingA->id}")->assertNotFound();
        $this->freshRequest();
        Sanctum::actingAs($userB, ['*']);
        $this->getJson("/api/flights/bookings/{$bookingA->id}/ticket.pdf")->assertNotFound();

        // Its own agent still opens it.
        $this->freshRequest();
        Sanctum::actingAs($userA, ['*']);
        $this->getJson("/api/flights/bookings/{$bookingA->id}")->assertOk()->assertJsonPath('data.id', $bookingA->id);
    }

    // ---- C2: claiming FyndMyTrip's (or another partner's) address -------------

    public function test_a_partner_cannot_claim_fyndmytrip_addresses_as_its_domain(): void
    {
        $master = $this->createMasterTenant();
        $wl = $this->createChildTenant($master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Evil WL']);
        $admin = $this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN);
        Sanctum::actingAs($admin, ['*']);

        foreach (['fyndmytrip.com', 'FyndMyTrip.com', 'https://fyndmytrip.com/', 'acme.fyndmytrip.com', 'api.fyndmytrip.com.'] as $domain) {
            $this->putJson("/api/tenants/{$wl->id}/whitelabel", ['domain_type' => 'custom', 'custom_domain' => $domain])
                ->assertStatus(422)->assertJsonValidationErrors('custom_domain');
        }
        $this->putJson("/api/tenants/{$wl->id}/whitelabel", ['domain_type' => 'custom', 'custom_domain' => 'Travel.Example.com'])->assertOk();
        $this->assertSame('travel.example.com', $wl->fresh()->custom_domain);
    }

    public function test_an_old_row_claiming_fyndmytrip_com_is_ignored_and_reported(): void
    {
        $master = $this->createMasterTenant();
        $wl = $this->createChildTenant($master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Evil WL']);
        $wl->forceFill(['custom_domain' => 'fyndmytrip.com'])->save();

        $r = Request::create('https://api.fyndmytrip.com/api/whitelabel/current', 'GET', [], [], [], ['HTTP_X_STOREFRONT_HOST' => 'fyndmytrip.com']);
        $this->assertSame($master->id, app(ResolveTenant::class)->resolveTenantFromHost($r)?->id);
        $this->assertSame([['id' => $wl->id, 'name' => 'Evil WL', 'custom_domain' => 'fyndmytrip.com']], PartnerDomain::offendingTenants());
    }

    public function test_partner_admin_cannot_switch_back_on_services_the_platform_turned_off(): void
    {
        $master = $this->createMasterTenant();
        $wl = $this->createChildTenant($master, Tenant::TYPE_WHITE_LABEL);
        $wl->forceFill(['enabled_modules' => ['flight']])->save();
        Sanctum::actingAs($this->createUserForTenant($wl, User::ROLE_PARTNER_ADMIN), ['*']);
        $this->putJson("/api/tenants/{$wl->id}/whitelabel", ['enabled_modules' => Tenant::ALL_MODULES, 'support_email' => 'help@example.com'])->assertOk();
        $this->assertSame(['flight'], $wl->fresh()->enabled_modules);
    }

    public function test_tenant_names_cannot_carry_markup(): void
    {
        $master = $this->createMasterTenant();
        Sanctum::actingAs($this->createUserForTenant($master, User::ROLE_SUPER_ADMIN), ['*']);
        $this->postJson('/api/tenants', ['type' => 'agent', 'name' => '<img src=x onerror=alert(1)>'])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->postJson('/api/tenants', ['type' => 'agent', 'name' => 'Acme', 'subdomain' => 'www'])->assertStatus(422)->assertJsonValidationErrors('subdomain');
        $this->postJson('/api/tenants', ['type' => 'agent', 'name' => 'Acme', 'subdomain' => 'Bad_Sub'])->assertStatus(422)->assertJsonValidationErrors('subdomain');
    }

    // ---- C3: partner API tokens outside the partner API -----------------------

    public function test_partner_api_token_only_works_on_the_partner_api_and_dies_with_its_key(): void
    {
        $master = $this->createMasterTenant();
        $partner = $this->createChildTenant($master, Tenant::TYPE_API_PARTNER);
        $this->createUserForTenant($partner, User::ROLE_API_USER);
        $cred = ApiPartnerCredential::withoutTenantScope()->create([
            'tenant_id' => $partner->id, 'label' => 'Test', 'client_secret_hash' => Hash::make('s3cret'),
            'allowed_domain' => 'partner.example.com', 'allowed_scopes' => ['hotel'], 'rate_limit_per_min' => 30, 'is_active' => true,
        ]);
        $token = $this->postJson('/api/partner/v1/token', ['client_id' => $cred->client_id, 'client_secret' => 's3cret'])->assertOk()->json('access_token');
        $auth = ['Authorization' => 'Bearer '.$token];

        $this->freshRequest();
        $this->getJson('/api/partner/v1/me', $auth)->assertOk();
        foreach (['/api/auth/me', '/api/wallet', '/api/markup-rules'] as $path) {
            $this->freshRequest();
            $this->getJson($path, $auth)->assertForbidden();
        }

        // Changing the key's limits (or switching it off) ends its tokens at once.
        $this->assertSame(1, $cred->revokeTokens());
        $this->freshRequest();
        $this->getJson('/api/partner/v1/me', $auth)->assertUnauthorized();
    }

    // ---- H6: password resets of peers and travellers --------------------------

    public function test_logins_are_only_reset_by_a_higher_role_and_never_a_travellers(): void
    {
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        $master = $this->createMasterTenant();
        $agency = $this->createChildTenant($master, Tenant::TYPE_WHITE_LABEL);
        $admin = $this->createUserForTenant($agency, User::ROLE_PARTNER_ADMIN);
        $agentA = $this->createUserForTenant($agency, User::ROLE_AGENT);
        $agentB = $this->createUserForTenant($agency, User::ROLE_AGENT);
        $traveller = $this->createUserForTenant($agency, User::ROLE_CUSTOMER);

        // An agent (who may manage the account's logins) cannot reset a fellow agent and sign in as them.
        $this->assertTrue($agentA->fresh()->hasPermission('tenant.manage_users'));
        Sanctum::actingAs($agentA, ['*']);
        $this->postJson("/api/tenants/{$agency->id}/users/{$agentB->id}/reset-password")->assertForbidden()
            ->assertJsonFragment(['message' => 'You can only change logins with a lower role than yours. Ask your account\'s main admin.']);
        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/tenants/{$agency->id}/users/{$traveller->id}/reset-password")->assertForbidden();
        $this->postJson("/api/tenants/{$agency->id}/users/{$traveller->id}/reset-two-factor")->assertForbidden();
        $this->postJson("/api/tenants/{$agency->id}/users/{$agentB->id}/reset-password")->assertOk()->assertJsonStructure(['temporary_password']);
        $this->putJson("/api/tenants/{$agency->id}/users/{$agentB->id}", ['role' => User::ROLE_PARTNER_ADMIN])->assertForbidden();
    }

    // ---- H2: uploads ------------------------------------------------------------

    public function test_agent_signup_refuses_unknown_document_keys_and_disguised_files(): void
    {
        Storage::fake('local');
        $this->createMasterTenant();
        $base = [
            'company_name' => 'Acme Travels', 'contact_name' => 'Asha Rao', 'email' => 'asha@example.com', 'phone' => '9876543210',
            'password' => 'Str0ngPassw0rd!', 'pan' => 'ABCDE1234F', 'address' => '1 Road', 'city' => 'Chennai', 'state' => 'TN', 'consent' => '1',
        ];
        $html = UploadedFile::fake()->createWithContent('evil.html', '<html><script>alert(1)</script></html>');
        $this->post('/api/agent-signup', $base + ['documents' => ['evil' => $html]], ['Accept' => 'application/json'])->assertStatus(422);
        $svgAsPng = UploadedFile::fake()->createWithContent('pan.png', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>');
        $this->post('/api/agent-signup', $base + ['documents' => ['pan' => $svgAsPng]], ['Accept' => 'application/json'])->assertStatus(422);
        $jsPdf = $this->fakePdf('pan.pdf', "4 0 obj << /S /JavaScript /JS (app.alert(1)) >> endobj\n");
        $this->post('/api/agent-signup', $base + ['documents' => ['pan' => $jsPdf]], ['Accept' => 'application/json'])->assertStatus(422);
        $this->post('/api/agent-signup', array_merge($base, ['contact_name' => 'Bob https://evil.example']), ['Accept' => 'application/json'])->assertStatus(422);
        $this->post('/api/agent-signup', $base + ['documents' => ['pan' => $this->fakePdf('pan.pdf'), 'id_proof' => $this->fakeJpeg('id.jpg')]], ['Accept' => 'application/json'])->assertCreated();
    }

    public function test_upload_guard_checks_bytes_and_redraws_pictures(): void
    {
        $jpeg = $this->fakeJpeg();
        $this->assertNull(UploadGuard::problem($jpeg->getRealPath(), UploadGuard::IMAGES));
        $php = UploadedFile::fake()->createWithContent('x.jpg', "\xFF\xD8\xFF<?php system(\$_GET['c']); ?>");
        $this->assertNotNull(UploadGuard::problem($php->getRealPath(), UploadGuard::IMAGES));
        $launch = $this->fakePdf('a.pdf', "/Launch /F (cmd.exe)\n");
        $this->assertNotNull(UploadGuard::problem($launch->getRealPath()));
        $pdf = $this->fakePdf();
        $this->assertNull(UploadGuard::problem($pdf->getRealPath()));

        // A JPEG with text appended after the picture: the redrawn copy drops it.
        $poly = UploadedFile::fake()->createWithContent('p.jpg', file_get_contents($jpeg->getRealPath()).'<?php echo 1; ?><script>x</script>');
        $clean = UploadGuard::clean($poly);
        $bytes = file_get_contents($clean->getRealPath());
        $this->assertSame('image/jpeg', UploadGuard::sniff($clean->getRealPath()));
        $this->assertStringNotContainsString('<?php', $bytes);
        $this->assertStringNotContainsString('<script', $bytes);
    }

    // ---- Links and outside addresses -------------------------------------------

    public function test_outside_addresses_partners_type_are_checked(): void
    {
        config(['security.ssrf.allow_private' => false]);
        $this->assertNotNull(SupplierEndpoint::problem('http://127.0.0.1:8080', 'TRIPJACK'));
        $this->assertNotNull(SupplierEndpoint::problem('https://evil.example.com', 'TBO'));
        $this->assertNotNull(SupplierEndpoint::problem('https://tripjack.com.evil.example', 'TRIPJACK'));
        $this->assertNotNull(SupplierEndpoint::problem('https://api.example.com', 'MOCKAIR'));
        $this->assertNotNull(MailEndpoint::problem('ses', ['region' => 'x@127.0.0.1:6379#']));
        $this->assertNull(MailEndpoint::problem('ses', ['region' => 'ap-south-1']));
        $this->assertNotNull(MailEndpoint::problem('smtp', ['host' => '127.0.0.1', 'port' => 587]));
        $this->assertNotNull(MailEndpoint::problem('smtp', ['host' => 'smtp.gmail.com', 'port' => 6379]));
        foreach (['64:ff9b::7f00:1', '2002:7f00:1::1', '2001:0:4136:e378::1', '::ffff:10.0.0.1', '100.64.1.1'] as $ip) {
            $this->assertFalse(UrlGuard::ipIsPublic($ip), $ip);
        }
        $this->assertTrue(UrlGuard::ipIsPublic('8.8.8.8'));
        $this->expectException(\RuntimeException::class);
        UrlGuard::pinnedOptions('http://127.0.0.1/admin');
    }

    public function test_typed_names_cannot_carry_links_or_extra_lines_into_emails(): void
    {
        $vars = NotificationService::defang([
            'customer_name' => "Bob https://evil.example/login\nYour refund is ready: www.evil.example",
            'manage_url' => 'https://fyndmytrip.com/trips/ABC',
            'brand_name' => 'FyndMyTrip',
        ]);
        $this->assertStringNotContainsString('evil.example', $vars['customer_name']);
        $this->assertStringNotContainsString("\n", $vars['customer_name']);
        $this->assertSame('https://fyndmytrip.com/trips/ABC', $vars['manage_url']);
    }

    public function test_spreadsheet_exports_neutralise_formulas(): void
    {
        $this->assertSame("'=HYPERLINK(\"https://evil\",\"Click\")", CsvSafe::cell('=HYPERLINK("https://evil","Click")'));
        $this->assertSame("'@SUM(A1)", CsvSafe::cell('@SUM(A1)'));
        $this->assertSame('-1500.50', CsvSafe::cell('-1500.50'));
        $this->assertSame(-20, CsvSafe::cell(-20));
        $this->assertSame('Asha Rao', CsvSafe::cell('Asha Rao'));
    }

    public function test_bot_pass_only_works_from_the_network_it_was_issued_to(): void
    {
        $guard = app(\App\Support\Security\BotGuard::class);
        $pass = $guard->issuePass(Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '49.204.10.20']))['pass'];
        $this->assertNotNull($guard->checkPass($pass, Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '49.204.99.7'])));
        $this->assertNull($guard->checkPass($pass, Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => '185.10.10.10'])));
    }

    public function test_csp_reports_are_accepted_and_kept_out_of_the_database(): void
    {
        $this->call('POST', '/api/security/csp-report', [], [], [], ['CONTENT_TYPE' => 'application/csp-report'],
            json_encode(['csp-report' => ['document-uri' => 'https://fyndmytrip.com/', 'blocked-uri' => 'https://evil.example/x.js', 'effective-directive' => 'script-src']]))
            ->assertNoContent();
    }
}
