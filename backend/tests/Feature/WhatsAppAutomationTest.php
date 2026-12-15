<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Services\BookingStatusService;
use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Notifications\Models\NotificationLog;
use App\Domains\Notifications\Models\WhatsAppOptOut;
use App\Domains\Notifications\Models\WhatsAppTemplateStatus;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Notifications\Services\WhatsAppLink;
use App\Domains\Notifications\Services\WhatsAppTemplates;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * WhatsApp automations: Meta-approved templates sent through the Cloud API
 * (or a wacrm inbox), with the values in the approved order, STOP opt-outs,
 * signed delivery receipts, signed button links and template submission.
 */
class WhatsAppAutomationTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected Tenant $master;

    protected User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://api.fyndmytrip.com', 'app.frontend_url' => 'https://fyndmytrip.com']);
        $this->master = $this->createMasterTenant();
        $this->master->forceFill(['name' => 'FyndMyTrip (Master)', 'legal_name' => 'AFYND PRIVATE LIMITED', 'support_phone' => '+91 44 4000 0000'])->save();
        $this->staff = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
    }

    protected function connectCloud(array $extra = []): NotificationGatewayConfig
    {
        return NotificationGatewayConfig::create(['tenant_id' => null, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'is_active' => true,
            'credentials_encrypted' => $extra + ['phone_number_id' => '1111', 'waba_id' => '2222', 'access_token' => 'EAAtoken', 'app_secret' => 'appsecret', 'verify_token' => 'verify-me']]);
    }

    protected function fakeGraph(): void
    {
        Http::fake(['graph.facebook.com/*/1111/messages' => Http::response(['messages' => [['id' => 'wamid.OK1']]], 200)]);
    }

    protected function booking(User $customer, array $attrs = []): Booking
    {
        return Booking::create(array_merge([
            'tenant_id' => $this->master->id, 'created_by_user_id' => $customer->id, 'module' => Booking::MODULE_FLIGHT,
            'supplier_code' => 'MOCKAIR', 'gross_amount' => '6240.00', 'supplier_net_amount' => '6000.00', 'total_amount' => '6240.00',
            'currency' => 'INR', 'status' => Booking::STATUS_CONFIRMED, 'contact_phone' => '9876543210',
            'travel_date_start' => now()->addDays(10)->toDateString(),
            'metadata' => ['origin' => 'MAA', 'destination' => 'DEL', 'ticket_numbers' => ['AB12CD']],
        ], $attrs));
    }

    protected function sent(): array
    {
        return collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn (HttpRequest $r) => str_contains($r->url(), '/messages'))->values()->all();
    }

    public function test_every_template_follows_metas_rules(): void
    {
        foreach (WhatsAppTemplates::all() as $event => $def) {
            $this->assertSame([], WhatsAppTemplates::lint($event, $def), $event);
        }
        $this->assertGreaterThanOrEqual(20, count(WhatsAppTemplates::all()));
    }

    public function test_nothing_is_sent_until_whatsapp_is_connected(): void
    {
        Http::fake();
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['phone' => '9876543210']);
        app(BookingStatusService::class)->transition($this->booking($customer), Booking::STATUS_TICKETED);

        $this->assertSame([], $this->sent());
        $this->assertSame(0, NotificationLog::withoutGlobalScopes()->where('channel', 'whatsapp')->count());
    }

    public function test_confirmed_booking_goes_as_the_approved_template_with_values_in_order(): void
    {
        $this->connectCloud();
        $this->fakeGraph();
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['name' => 'Priya', 'phone' => '9876543210']);
        app(BookingStatusService::class)->transition($this->booking($customer), Booking::STATUS_TICKETED);

        $req = $this->sent()[0];
        $t = $req['template'];
        $this->assertSame('919876543210', $req['to']);
        $this->assertSame('fmt_booking_confirmed', $t['name']);
        $this->assertSame('en', $t['language']['code']);
        $body = array_column($t['components'][0]['parameters'], 'text');
        $this->assertCount(7, $body);
        $this->assertSame('Flight', $body[1]);
        $this->assertSame('AB12CD', $body[5]);
        $this->assertSame('INR 6,240.00', $body[6]);
        $this->assertSame('Bearer EAAtoken', $req->header('Authorization')[0]);

        // The button opens the right site and page through a signed link.
        $code = $t['components'][1]['parameters'][0]['text'];
        $this->get('/api/wa/'.$code)->assertRedirect('https://fyndmytrip.com/my-trips');

        $log = NotificationLog::withoutGlobalScopes()->where('channel', 'whatsapp')->first();
        $this->assertSame('sent', $log->status);
        $this->assertSame('wamid.OK1', $log->provider_message_id);
    }

    public function test_brand_is_fyndmytrip_never_the_legal_name(): void
    {
        $this->connectCloud();
        $this->fakeGraph();
        app(NotificationService::class)->send('account_welcome', 'whatsapp', '9876543210', ['customer_name' => 'Priya'], $this->master);

        $body = array_column($this->sent()[0]['template']['components'][0]['parameters'], 'text');
        $this->assertSame(['Priya', 'FyndMyTrip'], array_slice($body, 0, 2));
        $this->assertStringNotContainsString('AFYND', json_encode($body));
    }

    public function test_sign_up_sends_the_welcome_template(): void
    {
        $this->connectCloud();
        $this->fakeGraph();
        $this->postJson('/api/auth/register', ['name' => 'Asha', 'email' => 'asha@example.test', 'phone' => '9000000004', 'password' => 'password123'])->assertCreated();

        $names = collect($this->sent())->map(fn ($r) => $r['template']['name'] ?? null)->all();
        $this->assertContains('fmt_account_welcome', $names);
    }

    public function test_agent_sign_up_verification_and_rejection_reach_whatsapp(): void
    {
        $this->connectCloud();
        $this->fakeGraph();
        $form = ['company_name' => 'Sky Tours', 'contact_name' => 'Ravi Kumar', 'email' => 'sky@example.test', 'phone' => '9876543210', 'password' => 'secret123',
            'pan' => 'ABCDE1234F', 'address' => '1 Main Rd', 'city' => 'Chennai', 'state' => 'Tamil Nadu', 'consent' => '1'];
        $this->post('/api/agent-signup', $form, ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.instant', true);
        $names = fn () => collect($this->sent())->map(fn ($r) => $r['template']['name'] ?? null)->all();
        $this->assertContains('fmt_account_welcome', $names());

        $agent = User::query()->where('email', 'sky@example.test')->firstOrFail();
        Sanctum::actingAs($agent);
        $this->post('/api/agent/verification', ['documents' => ['pan' => \Illuminate\Http\UploadedFile::fake()->create('pan.pdf', 40, 'application/pdf'), 'id_proof' => \Illuminate\Http\UploadedFile::fake()->image('id.jpg')]], ['Accept' => 'application/json'])->assertOk();
        $appId = \App\Domains\Kyc\Models\AgentApplication::query()->where('email', 'sky@example.test')->value('id');

        Sanctum::actingAs($this->staff);
        $this->postJson("/api/admin/agent-applications/{$appId}/reject", ['reason' => 'PAN is blurred'])->assertOk();
        $this->assertContains('fmt_agent_application_rejected', $names());

        Sanctum::actingAs($agent);
        $this->post('/api/agent/verification', ['documents' => ['pan' => \Illuminate\Http\UploadedFile::fake()->create('pan2.pdf', 40, 'application/pdf')]], ['Accept' => 'application/json'])->assertOk();
        Sanctum::actingAs($this->staff);
        $this->postJson("/api/admin/agent-applications/{$appId}/approve")->assertOk();
        $this->assertContains('fmt_agent_application_approved', $names());
        $this->assertNotContains('fmt_agent_application_received', $names()); // instant accounts skip "received"
    }

    public function test_wallet_entries_go_to_the_owner(): void
    {
        $this->connectCloud();
        $this->fakeGraph();
        $agent = $this->createUserForTenant($this->master, User::ROLE_AGENT, ['name' => 'Ravi', 'phone' => '9888877777']);
        app(WalletService::class)->credit($this->walletFor($agent), '25000.00', WalletLedgerEntry::REF_TOPUP);

        $req = collect($this->sent())->first(fn ($r) => ($r['template']['name'] ?? '') === 'fmt_wallet_credited');
        $this->assertNotNull($req);
        $body = array_column($req['template']['components'][0]['parameters'], 'text');
        $this->assertSame('Ravi', $body[0]);
        $this->assertStringContainsString('25,000.00', $body[1]);
    }

    public function test_offers_only_with_consent_and_stop_turns_them_off(): void
    {
        $gw = $this->connectCloud();
        $this->fakeGraph();
        $yes = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['phone' => '9111111111']);
        $yes->forceFill(['marketing_consent' => true])->save();
        $no = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['phone' => '9222222222']);

        $this->artisan('promotions:send', ['--title' => 'Sale', '--text' => 'Up to 20% off flights.', '--code' => 'FLY20', '--whatsapp' => true])->assertSuccessful();
        $this->assertSame(['919111111111'], collect($this->sent())->pluck('to')->all());

        // The customer replies STOP (signed by Meta).
        $payload = json_encode(['entry' => [['changes' => [['value' => ['messages' => [['from' => '919111111111', 'type' => 'text', 'text' => ['body' => 'Stop']]]]]]]]]);
        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], ['HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $payload, 'appsecret'), 'CONTENT_TYPE' => 'application/json'], $payload)->assertOk();
        $this->assertTrue(WhatsAppOptOut::blocks('9111111111', true));
        $this->assertFalse(WhatsAppOptOut::blocks('9111111111', false), 'booking updates still go');

        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.X']]], 200)]);
        $this->artisan('promotions:send', ['--title' => 'Sale', '--text' => 'Again.', '--whatsapp' => true])->assertSuccessful();
        $this->assertSame([], $this->sent());

        // START brings offers back.
        $payload = json_encode(['entry' => [['changes' => [['value' => ['messages' => [['from' => '919111111111', 'text' => ['body' => 'START']]]]]]]]]);
        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], ['HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $payload, 'appsecret'), 'CONTENT_TYPE' => 'application/json'], $payload)->assertOk();
        $this->assertFalse(WhatsAppOptOut::blocks('9111111111', true));
    }

    public function test_meta_webhook_verifies_and_records_receipts(): void
    {
        $this->connectCloud();
        $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=123')->assertForbidden();
        $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=123')->assertOk()->assertSee('123');

        $log = NotificationLog::create(['tenant_id' => $this->master->id, 'channel' => 'whatsapp', 'recipient' => '919876543210', 'template_key' => 'booking_confirmed', 'status' => 'sent', 'provider_message_id' => 'wamid.R1']);
        $payload = json_encode(['entry' => [['changes' => [['value' => ['statuses' => [['id' => 'wamid.R1', 'status' => 'read']]]]]]]]);

        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], ['HTTP_X_HUB_SIGNATURE_256' => 'sha256=bad', 'CONTENT_TYPE' => 'application/json'], $payload)->assertStatus(401);
        $this->assertNull($log->fresh()->read_at);

        $this->call('POST', '/api/webhooks/whatsapp', [], [], [], ['HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $payload, 'appsecret'), 'CONTENT_TYPE' => 'application/json'], $payload)->assertOk();
        $this->assertSame('delivered', $log->fresh()->status);
        $this->assertNotNull($log->fresh()->read_at);
    }

    public function test_wacrm_sends_through_its_api_and_its_signed_events_are_accepted(): void
    {
        NotificationGatewayConfig::create(['tenant_id' => null, 'channel' => 'whatsapp', 'provider' => 'wacrm', 'is_active' => true,
            'credentials_encrypted' => ['base_url' => 'https://inbox.fyndmytrip.com', 'api_key' => 'wacrm_live_x', 'webhook_secret' => 'whsec_1']]);
        Http::fake(['inbox.fyndmytrip.com/api/v1/messages' => Http::response(['data' => ['message_id' => 'm1', 'whatsapp_message_id' => 'wamid.W1']], 201)]);
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['name' => 'Priya', 'phone' => '9876543210']);
        app(BookingStatusService::class)->transition($this->booking($customer), Booking::STATUS_TICKETED);

        $req = $this->sent()[0];
        $this->assertSame('+919876543210', $req['to']);
        $this->assertSame('template', $req['type']);
        $this->assertSame('fmt_booking_confirmed', $req['template']['name']);
        $this->assertCount(7, $req['template']['params']['body']);
        $this->assertArrayHasKey('0', $req['template']['params']['buttonParams']);

        $raw = json_encode(['id' => 'd1', 'event' => 'message.status_updated', 'data' => ['whatsapp_message_id' => 'wamid.W1', 'status' => 'delivered']]);
        $t = time();
        $this->call('POST', '/api/webhooks/wacrm', [], [], [], ['HTTP_X_WACRM_SIGNATURE' => "t={$t},v1=".str_repeat('0', 64), 'CONTENT_TYPE' => 'application/json'], $raw)->assertStatus(401);
        $this->call('POST', '/api/webhooks/wacrm', [], [], [], ['HTTP_X_WACRM_SIGNATURE' => "t={$t},v1=".hash_hmac('sha256', $t.'.'.$raw, 'whsec_1'), 'CONTENT_TYPE' => 'application/json'], $raw)->assertOk();
        $this->assertSame('delivered', NotificationLog::withoutGlobalScopes()->where('provider_message_id', 'wamid.W1')->value('status'));
    }

    public function test_button_links_cannot_be_tampered_with(): void
    {
        $partner = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Sun Travels', 'subdomain' => 'sun']);
        $partner->forceFill(['custom_domain' => 'suntravels.in'])->save();

        $this->get('/api/wa/'.WhatsAppLink::code($partner->id, 'my-trips'))->assertRedirect('https://suntravels.in/my-trips');
        $this->get('/api/wa/'.WhatsAppLink::code(null, '//evil.example/x'))->assertRedirect('https://fyndmytrip.com/my-trips');
        [$payload] = explode('.', WhatsAppLink::code($partner->id, 'my-trips'));
        $this->get('/api/wa/'.$payload.'.0000000000000000')->assertRedirect('https://fyndmytrip.com/my-trips');
    }

    public function test_templates_are_submitted_to_meta_and_synced(): void
    {
        $gw = $this->connectCloud();
        Http::fake([
            'graph.facebook.com/*/2222/message_templates?*' => Http::response(['data' => [['id' => '9', 'name' => 'fmt_account_welcome', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY']]], 200),
            'graph.facebook.com/*/2222/message_templates' => Http::response(['id' => '10', 'status' => 'PENDING', 'category' => 'UTILITY'], 200),
        ]);
        Sanctum::actingAs($this->staff);

        $res = $this->postJson('/api/admin/whatsapp-templates/submit', ['target' => 'platform'])->assertOk();
        $this->assertSame('APPROVED', $res->json('data.account_welcome.status'));
        $this->assertSame('PENDING', $res->json('data.booking_confirmed.status'));
        $posts = collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn ($r) => $r->method() === 'POST');
        $this->assertCount(count(WhatsAppTemplates::all()) - 1, $posts, 'the one already in the account is not sent again');
        $confirmed = $posts->first(fn ($r) => $r['name'] === 'fmt_booking_confirmed');
        $this->assertSame('https://api.fyndmytrip.com/api/wa/{{1}}', $confirmed['components'][2]['buttons'][0]['url']);
        $otp = $posts->first(fn ($r) => $r['name'] === 'fmt_login_otp');
        $this->assertSame('AUTHENTICATION', $otp['category']);

        $this->assertSame(count(WhatsAppTemplates::all()), WhatsAppTemplateStatus::query()->where('gateway_config_id', $gw->id)->count());
        $list = $this->getJson('/api/admin/whatsapp-templates?target=platform')->assertOk();
        $this->assertSame('APPROVED', collect($list->json('data'))->firstWhere('event', 'account_welcome')['status']);
    }

    public function test_a_partner_cannot_manage_the_platform_templates(): void
    {
        $this->connectCloud();
        $partner = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Sun Travels', 'subdomain' => 'sun']);
        Sanctum::actingAs($this->createUserForTenant($partner, User::ROLE_PARTNER_ADMIN));
        $this->postJson('/api/admin/whatsapp-templates/submit', ['target' => 'platform'])->assertForbidden();
    }
}
