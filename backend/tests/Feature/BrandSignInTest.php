<?php

namespace Tests\Feature;

use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Each brand's website and phone app only accept that brand's accounts
 * (FyndMyTrip vs a white-label partner such as Acme Travel). The portal on
 * the master host still lets partners' business users in.
 */
class BrandSignInTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected Tenant $acme;

    protected Tenant $acmeAgency;

    protected Tenant $masterAgency;

    const ACME = ['X-Storefront-Host' => 'acmetravel.com'];

    const ACME_APP = ['X-Storefront-Host' => 'acmetravel.com', 'X-Client' => 'fyndmytrip-app/1'];

    const FMT = ['X-Storefront-Host' => 'www.fyndmytrip.com'];

    const FMT_APP = ['X-Storefront-Host' => 'www.fyndmytrip.com', 'X-Client' => 'fyndmytrip-app/1'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->master = $this->createMasterTenant();
        $this->acme = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Acme Travel', 'custom_domain' => 'acmetravel.com']);
        $this->acmeAgency = $this->createChildTenant($this->acme, Tenant::TYPE_AGENT, ['name' => 'Acme Agency']);
        $this->masterAgency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'Direct Agency']);
    }

    protected function login(string $email, array $headers, string $password = 'password')
    {
        return $this->flushHeaders()->withHeaders($headers)->postJson('/api/auth/login', ['email' => $email, 'password' => $password]);
    }

    public function test_customers_only_sign_in_on_their_own_brand(): void
    {
        $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'fmt@cust.test']);
        $this->createUserForTenant($this->acme, User::ROLE_CUSTOMER, ['email' => 'acme@cust.test']);

        foreach ([self::ACME, self::ACME_APP] as $h) {
            $this->login('fmt@cust.test', $h)->assertStatus(422)->assertJsonPath('errors.email.0', 'These credentials do not match our records.');
            $this->login('acme@cust.test', $h)->assertOk();
        }
        foreach ([self::FMT, self::FMT_APP, []] as $h) {
            $this->login('acme@cust.test', $h)->assertStatus(422);
            $this->login('fmt@cust.test', $h)->assertOk();
        }
    }

    public function test_same_email_on_two_brands_signs_into_the_right_account(): void
    {
        $fmt = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'both@cust.test', 'password_hash' => Hash::make('fmt-pass-1')]);
        $acme = $this->createUserForTenant($this->acme, User::ROLE_CUSTOMER, ['email' => 'both@cust.test', 'password_hash' => Hash::make('acme-pass-1')]);

        $this->assertSame($acme->id, $this->login('both@cust.test', self::ACME_APP, 'acme-pass-1')->assertOk()->json('user.id'));
        $this->login('both@cust.test', self::ACME_APP, 'fmt-pass-1')->assertStatus(422);
        $this->assertSame($fmt->id, $this->login('both@cust.test', self::FMT_APP, 'fmt-pass-1')->assertOk()->json('user.id'));
        $this->login('both@cust.test', self::FMT_APP, 'acme-pass-1')->assertStatus(422);
    }

    public function test_registration_is_per_brand(): void
    {
        $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'reg@cust.test']);
        $form = ['name' => 'Priya', 'email' => 'reg@cust.test', 'password' => 'Secret-pass-9', 'password_confirmation' => 'Secret-pass-9'];

        $this->flushHeaders()->withHeaders(self::ACME_APP)->postJson('/api/auth/register', $form)->assertCreated();
        $this->assertSame($this->acme->id, User::query()->where('email', 'reg@cust.test')->latest('id')->value('tenant_id'));
        $this->flushHeaders()->withHeaders(self::FMT_APP)->postJson('/api/auth/register', $form)->assertStatus(422);
        $this->login('reg@cust.test', self::ACME_APP, 'Secret-pass-9')->assertOk();
    }

    public function test_business_users_in_apps_and_in_the_portal(): void
    {
        $acmeAgent = $this->createUserForTenant($this->acmeAgency, User::ROLE_AGENT, ['email' => 'agent@acme.test']);
        $acmeAdmin = $this->createUserForTenant($this->acme, User::ROLE_PARTNER_ADMIN, ['email' => 'admin@acme.test']);
        $this->createUserForTenant($this->master, User::ROLE_STAFF, ['email' => 'staff@fmt.test']);
        $this->createUserForTenant($this->masterAgency, User::ROLE_AGENT, ['email' => 'agent@fmt.test']);

        // Partner's own app and site: their agents (under them) and admins.
        $this->login('agent@acme.test', self::ACME_APP)->assertOk();
        $this->login('admin@acme.test', self::ACME)->assertOk();
        // Not FyndMyTrip's staff or agents.
        $this->login('staff@fmt.test', self::ACME_APP)->assertStatus(422);
        $this->login('agent@fmt.test', self::ACME_APP)->assertStatus(422);
        $this->login('agent@fmt.test', self::ACME)->assertStatus(422);

        // FyndMyTrip app: its own agents, not the partner's.
        $this->login('agent@fmt.test', self::FMT_APP)->assertOk();
        $this->login('agent@acme.test', self::FMT_APP)->assertStatus(422);
        $this->login('admin@acme.test', self::FMT_APP)->assertStatus(422);

        // Portal on the master host (no app header): partners manage their account there.
        $this->assertSame($acmeAgent->id, $this->login('agent@acme.test', self::FMT)->assertOk()->json('user.id'));
        $this->assertSame($acmeAdmin->id, $this->login('admin@acme.test', [])->assertOk()->json('user.id'));
        $this->login('staff@fmt.test', [])->assertOk();
    }

    public function test_unknown_site_gets_the_master_rules(): void
    {
        $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'fmt@cust.test']);
        $this->createUserForTenant($this->acme, User::ROLE_CUSTOMER, ['email' => 'acme@cust.test']);
        $this->createUserForTenant($this->acmeAgency, User::ROLE_AGENT, ['email' => 'agent@acme.test']);
        $unknown = ['X-Storefront-Host' => 'nosuchsite.fyndmytrip.com', 'X-Client' => 'fyndmytrip-app/1'];

        $this->login('acme@cust.test', $unknown)->assertStatus(422);
        $this->login('agent@acme.test', $unknown)->assertStatus(422);
        $this->login('fmt@cust.test', $unknown)->assertOk();
        $token = User::query()->where('email', 'agent@acme.test')->first()->issueApiToken();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->withHeaders($unknown + ['Authorization' => 'Bearer '.$token])->getJson('/api/auth/me')->assertStatus(401);
    }

    public function test_tenant_uuid_cannot_cross_brands(): void
    {
        $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'fmt@cust.test']);
        $this->flushHeaders()->withHeaders(self::ACME_APP)->postJson('/api/auth/login', ['email' => 'fmt@cust.test', 'password' => 'password', 'tenant_uuid' => $this->master->uuid])->assertStatus(422);
    }

    public function test_app_session_from_another_brand_is_ended(): void
    {
        $fmt = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'fmt@cust.test']);
        $acmeAgent = $this->createUserForTenant($this->acmeAgency, User::ROLE_AGENT, ['email' => 'agent@acme.test']);
        $fmtToken = $fmt->issueApiToken();
        $agentToken = $acmeAgent->issueApiToken();

        $this->flushHeaders()->withHeaders(self::ACME_APP + ['Authorization' => 'Bearer '.$fmtToken])->getJson('/api/auth/me')
            ->assertStatus(401)->assertJsonPath('message', 'This account belongs to another site. Please sign in again.');
        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->withHeaders(self::FMT_APP + ['Authorization' => 'Bearer '.$fmtToken])->getJson('/api/auth/me')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->withHeaders(self::ACME_APP + ['Authorization' => 'Bearer '.$agentToken])->getJson('/api/auth/me')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->flushHeaders()->withHeaders(self::FMT_APP + ['Authorization' => 'Bearer '.$agentToken])->getJson('/api/auth/me')->assertStatus(401);
        $this->app['auth']->forgetGuards();
        // The portal (no app header) keeps working for the partner's agent.
        $this->flushHeaders()->withHeaders(self::FMT + ['Authorization' => 'Bearer '.$agentToken])->getJson('/api/auth/me')->assertOk();
    }

    public function test_password_reset_follows_the_same_rules(): void
    {
        $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'fmt@cust.test']);
        $agent = $this->createUserForTenant($this->acmeAgency, User::ROLE_AGENT, ['email' => 'agent@acme.test']);

        // Another brand's customer: same answer, but no code is made.
        $this->flushHeaders()->withHeaders(self::ACME_APP)->postJson('/api/auth/forgot-password', ['email' => 'fmt@cust.test'])->assertOk();
        $this->assertSame(0, DB::table('password_reset_tokens')->count());

        // The partner's agent (an account under the partner) can reset in the partner's app.
        $this->flushHeaders()->withHeaders(self::ACME_APP)->postJson('/api/auth/forgot-password', ['email' => 'agent@acme.test'])->assertOk();
        $row = DB::table('password_reset_tokens')->first();
        $this->assertSame($agent->tenant_id, (int) $row->tenant_id);
        DB::table('password_reset_tokens')->update(['token' => Hash::make('CODE1234')]);

        $reset = ['email' => 'agent@acme.test', 'token' => 'CODE1234', 'password' => 'New-pass-77', 'password_confirmation' => 'New-pass-77'];
        $this->flushHeaders()->withHeaders(self::FMT_APP)->postJson('/api/auth/reset-password', $reset)->assertStatus(422);
        $this->flushHeaders()->withHeaders(self::ACME_APP)->postJson('/api/auth/reset-password', $reset)->assertOk();
        $this->login('agent@acme.test', self::ACME_APP, 'New-pass-77')->assertOk();
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
    }

    public function test_agent_signup_email_check_is_per_brand(): void
    {
        $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['email' => 'fmt@cust.test']);
        $this->createUserForTenant($this->acme, User::ROLE_CUSTOMER, ['email' => 'acme@cust.test']);
        $form = fn ($email) => [
            'company_name' => 'Sky Tours', 'contact_name' => 'Ravi', 'email' => $email, 'phone' => '9876543210', 'password' => 'secret123',
            'pan' => 'ABCDE1234F', 'address' => '1 Main Rd', 'city' => 'Chennai', 'state' => 'Tamil Nadu', 'consent' => '1',
            'documents' => ['pan' => UploadedFile::fake()->create('pan.pdf', 50, 'application/pdf'), 'id_proof' => UploadedFile::fake()->image('id.jpg')],
        ];
        $h = self::ACME + ['Accept' => 'application/json'];

        $this->flushHeaders()->post('/api/agent-signup', $form('acme@cust.test'), $h)->assertStatus(422);
        $this->flushHeaders()->post('/api/agent-signup', $form('fmt@cust.test'), $h)->assertCreated();
        $this->flushHeaders()->post('/api/agent-signup', $form('fmt@cust.test'), $h)->assertStatus(422);
        $this->flushHeaders()->post('/api/agent-signup', $form('fmt@cust.test'), self::FMT + ['Accept' => 'application/json'])->assertStatus(422);
    }
}
