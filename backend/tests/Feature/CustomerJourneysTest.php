<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Coupons\Models\Coupon;
use App\Domains\Engagement\Models\EngagementAnnouncement;
use App\Domains\Engagement\Models\EngagementMessage;
use App\Domains\Engagement\Services\EngagementService;
use App\Domains\Marketing\Models\SearchEvent;
use App\Domains\Notifications\Models\NotificationLog;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Api\EmailPreferencesController;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * Sign-up as a traveller or a travel agent (agents get their account
 * instantly and book once verified), then the automatic journey: welcome,
 * services, first offer, "need help?", "can we help you book?", digest and
 * announcements, with consent, caps, white-label branding, tracked links
 * and conversions.
 */
class CustomerJourneysTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    const FMT = ['X-Storefront-Host' => 'www.fyndmytrip.com', 'Accept' => 'application/json'];

    const ACME = ['X-Storefront-Host' => 'acmetravel.com', 'Accept' => 'application/json'];

    protected Tenant $master;

    protected Tenant $acme;

    protected EngagementService $journeys;

    /** 11:00 IST, inside the default sending hours. */
    protected Carbon $at;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('local');
        $this->seed(RolePermissionSeeder::class);
        config(['app.frontend_url' => 'https://demo.fyndmytrip.com']);
        $this->master = $this->createMasterTenant();
        $this->master->forceFill(['custom_domain' => 'www.fyndmytrip.com'])->save();
        $this->acme = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Acme Travel', 'custom_domain' => 'acmetravel.com']);
        $this->journeys = app(EngagementService::class);
        $this->at = Carbon::parse('2026-12-03 05:30:00', 'UTC');
        Carbon::setTestNow($this->at);
        app(SettingsService::class)->put('engagement', ['started_at' => $this->at->copy()->subDays(30)->toIso8601String()]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function sent(string $event, ?string $to = null)
    {
        // recipient is stored encrypted: compare after reading.
        return NotificationLog::query()->where('template_key', $event)->get()->filter(fn ($l) => ! $to || $l->recipient === $to)->values();
    }

    protected function customer(Tenant $t, array $attrs = []): User
    {
        return $this->person($t, User::ROLE_CUSTOMER, $attrs + ['marketing_consent' => true]);
    }

    /** createUserForTenant() with the columns that are not mass-assignable too. */
    protected function person(Tenant $t, string $role, array $attrs = []): User
    {
        $extra = array_intersect_key($attrs, array_flip(['marketing_consent', 'created_at', 'last_login_at', 'last_active_at']));
        $u = $this->createUserForTenant($t, $role, array_diff_key($attrs, $extra));
        $u->forceFill($extra)->save();

        return $u->fresh();
    }

    protected function booking(User $by, string $status = Booking::STATUS_CONFIRMED, string $amount = '8000.00'): Booking
    {
        return Booking::withoutTenantScope()->create([
            'tenant_id' => $by->tenant_id, 'created_by_user_id' => $by->id, 'module' => 'flight', 'status' => $status,
            'channel' => Booking::CHANNEL_DIRECT, 'supplier_code' => 'MOCKAIR', 'gross_amount' => $amount, 'supplier_net_amount' => '7000.00',
            'currency' => 'INR', 'total_amount' => $amount, 'passenger_count' => 1, 'contact_email' => $by->email,
            'travel_date_start' => now()->addDays(20)->toDateString(),
        ]);
    }

    protected function agentForm(string $email, bool $docs = false): array
    {
        return [
            'company_name' => 'Sky Tours', 'contact_name' => 'Ravi Kumar', 'email' => $email, 'phone' => '9876543210', 'password' => 'secret123',
            'pan' => 'ABCDE1234F', 'address' => '1 Main Rd', 'city' => 'Chennai', 'state' => 'Tamil Nadu', 'consent' => '1', 'marketing_consent' => '1',
        ] + ($docs ? ['documents' => ['pan' => UploadedFile::fake()->create('pan.pdf', 50, 'application/pdf'), 'id_proof' => UploadedFile::fake()->image('id.jpg')]] : []);
    }

    public function test_customer_sign_up_gets_the_welcome_email_with_a_tracked_button(): void
    {
        $r = $this->withHeaders(self::FMT)->postJson('/api/auth/register', [
            'name' => 'Priya Raman', 'email' => 'priya@example.test', 'password' => 'secret123', 'marketing_consent' => true,
        ])->assertCreated();
        $this->assertNotEmpty($r->json('token'));
        $u = User::query()->where('email', 'priya@example.test')->firstOrFail();
        $this->assertSame('customer', $u->signup_type);

        $log = $this->sent('engage_welcome_customer', 'priya@example.test')->sole();
        $this->assertSame('sent', $log->status);
        $m = EngagementMessage::query()->where('user_id', $u->id)->where('step', 'welcome')->sole();
        $this->assertFalse($m->marketing);
        // FyndMyTrip's own people land on the main site.
        $this->assertStringStartsWith('https://demo.fyndmytrip.com/?utm_source=email', $m->target_url);

        // The button counts the click and lands on the page.
        $this->get('/api/e/c/'.$m->token)->assertRedirect($m->target_url);
        $this->get('/api/e/o/'.$m->token)->assertOk()->assertHeader('Content-Type', 'image/gif');
        $m->refresh();
        $this->assertSame(1, $m->clicks);
        $this->assertNotNull($m->opened_at);
        $this->get('/api/e/c/'.str_repeat('x', 32))->assertRedirect('https://demo.fyndmytrip.com/');

        // Welcome is sent once only.
        $this->journeys->sendStep($u, 'welcome');
        $this->assertCount(1, $this->sent('engage_welcome_customer', 'priya@example.test'));
    }

    public function test_emails_show_the_brand_and_the_company_only_as_a_product_of_line(): void
    {
        // FyndMyTrip is the brand; AFYND PRIVATE LIMITED is the business/billing name.
        $this->master->forceFill(['name' => 'FyndMyTrip (Master)', 'legal_name' => 'AFYND PRIVATE LIMITED'])->save();
        config(['mail.default' => 'array']);
        $this->withHeaders(self::FMT)->postJson('/api/auth/register', [
            'name' => 'Priya Raman', 'email' => 'brand@example.test', 'password' => 'secret123',
        ])->assertCreated();

        $msgs = collect(app('mailer')->getSymfonyTransport()->messages())->map(fn ($m) => $m->getOriginalMessage())
            ->filter(fn ($m) => collect($m->getTo())->contains(fn ($a) => $a->getAddress() === 'brand@example.test'))->values();
        $this->assertNotEmpty($msgs);
        $welcome = $msgs->first(fn ($m) => str_starts_with($m->getSubject(), 'Welcome to'));
        $this->assertNotNull($welcome, $msgs->map->getSubject()->implode(' | '));
        $this->assertSame('Welcome to FyndMyTrip, Priya', $welcome->getSubject());
        $this->assertSame('FyndMyTrip', $welcome->getFrom()[0]->getName());
        $html = (string) $welcome->getHtmlBody();
        $this->assertStringContainsString('FyndMyTrip &middot; a product of AFYND PRIVATE LIMITED', $html);
        $this->assertStringNotContainsString('(Master)', $html);
        // The company name appears only in that line.
        $this->assertSame(1, substr_count($html, 'AFYND PRIVATE LIMITED'));

        // A white-label partner's emails carry the partner's brand the same way.
        $this->acme->forceFill(['legal_name' => 'Acme Travel Pvt Ltd'])->save();
        $b = \App\Support\TenantMailBranding::resolve($this->acme->fresh());
        $this->assertSame('Acme Travel', $b['brand_name']);
        $this->assertSame('Acme Travel Pvt Ltd', $b['legal_name']);
        // Same name: no "a product of" line.
        $this->acme->forceFill(['legal_name' => 'acme travel'])->save();
        $this->assertNull(\App\Support\TenantMailBranding::resolve($this->acme->fresh())['legal_name']);
    }

    public function test_journey_runs_on_time_respects_consent_caps_and_bookings(): void
    {
        $yes = $this->customer($this->master, ['email' => 'yes@example.test', 'created_at' => $this->at->copy()->subDays(3)->subHour()]);
        $no = $this->customer($this->master, ['email' => 'no@example.test', 'marketing_consent' => false, 'created_at' => $this->at->copy()->subDays(3)->subHour()]);
        $booked = $this->customer($this->master, ['email' => 'booked@example.test', 'created_at' => $this->at->copy()->subDays(3)->subHour()]);
        $this->booking($booked);

        // Outside 09:00-20:00 IST nothing goes out.
        $this->assertSame('Outside the sending hours.', $this->journeys->run(Carbon::parse('2026-12-03 20:00:00', 'UTC'))['skipped']);
        $this->assertSame(0, EngagementMessage::query()->count());

        $this->journeys->run($this->at);
        // Day 3: the services tour (tips, everyone) is due first; one journey email a day.
        $this->assertCount(3, $this->sent('engage_services_customer'));
        $this->assertCount(0, $this->sent('engage_first_offer'));

        // Next day: the first-booking offer, only with offers consent and only without a booking.
        Carbon::setTestNow($this->at->copy()->addDay());
        $this->journeys->run(now());
        $this->assertSame(['yes@example.test'], $this->sent('engage_first_offer')->pluck('recipient')->all());

        // Day 7+: "not using it? facing a problem?" goes to both who never booked (it is not an offer).
        Carbon::setTestNow($this->at->copy()->addDays(5));
        $this->journeys->run(now());
        $this->assertEqualsCanonicalizing(['yes@example.test', 'no@example.test'], $this->sent('engage_need_help')->pluck('recipient')->all());
        $this->assertCount(0, $this->sent('engage_need_help', 'booked@example.test'));

        // Old accounts (before journeys started) never get onboarding steps.
        $old = $this->customer($this->master, ['email' => 'old@example.test', 'created_at' => $this->at->copy()->subDays(40)]);
        Carbon::setTestNow($this->at->copy()->addDays(6));
        $this->journeys->run(now());
        $this->assertSame(0, EngagementMessage::query()->where('user_id', $old->id)->whereIn('step', ['welcome', 'services_tour', 'first_offer', 'need_help'])->count());
    }

    public function test_offer_emails_are_capped_per_week(): void
    {
        app(SettingsService::class)->put('engagement', ['max_marketing_per_week' => 1]);
        $u = $this->customer($this->master, ['email' => 'cap@example.test']);
        EngagementMessage::query()->create(['user_id' => $u->id, 'step' => 'announcement', 'marketing' => true, 'token' => str_repeat('a', 32), 'target_url' => 'https://x.test', 'sent_at' => now()->subDays(3)]);
        $this->assertNull($this->journeys->sendStep($u, 'digest'));
        Carbon::setTestNow($this->at->copy()->addDays(5));
        $this->assertNotNull($this->journeys->sendStep($u, 'digest'));
    }

    public function test_quiet_accounts_get_a_personal_can_we_help_email_that_lands_on_their_search(): void
    {
        $u = $this->customer($this->master, ['email' => 'quiet@example.test', 'created_at' => $this->at->copy()->subDays(80), 'last_login_at' => $this->at->copy()->subDays(45)]);
        SearchEvent::query()->create(['tenant_id' => $this->master->id, 'user_id' => $u->id, 'module' => 'flight', 'summary' => 'Chennai → Dubai',
            'query' => ['origin' => 'MAA', 'destination' => 'DXB', 'departure_date' => '2027-01-20'], 'travel_date' => '2027-01-20', 'searched_at' => $this->at->copy()->subDays(40)]);
        $active = $this->customer($this->master, ['email' => 'active@example.test', 'created_at' => $this->at->copy()->subDays(80), 'last_active_at' => $this->at->copy()->subDays(2)]);

        $this->journeys->run($this->at);
        $m = EngagementMessage::query()->where('user_id', $u->id)->where('step', 'checkin')->sole();
        $this->assertFalse($m->ai_written); // no AI model connected: rules write it
        $this->assertStringContainsString('/flights?from=MAA&to=DXB&date=2027-01-20', $m->target_url);
        $this->assertSame(0, EngagementMessage::query()->where('user_id', $active->id)->where('step', 'checkin')->count());
        [$note] = $this->journeys->personalNote($u, $this->master);
        $this->assertStringContainsString('Chennai → Dubai', $note);

        // Not again within the cool-down.
        Carbon::setTestNow($this->at->copy()->addDays(10));
        $this->journeys->run(now());
        $this->assertSame(1, EngagementMessage::query()->where('user_id', $u->id)->where('step', 'checkin')->count());
    }

    public function test_click_then_booking_counts_as_a_conversion(): void
    {
        $u = $this->customer($this->master, ['email' => 'conv@example.test']);
        $m = $this->journeys->sendStep($u, 'digest');
        $this->get('/api/e/c/'.$m->token)->assertRedirect();
        Carbon::setTestNow($this->at->copy()->addDays(2));
        $b = $this->booking($u, Booking::STATUS_TICKETED, '12500.00');
        $this->assertSame(1, $this->journeys->attributeConversions());
        $m->refresh();
        $this->assertSame($b->id, $m->booking_id);
        $this->assertSame('12500.00', (string) $m->revenue);
        // A booking is credited to one email only.
        $this->assertSame(0, $this->journeys->attributeConversions());
        $stats = $this->journeys->stats();
        $this->assertSame(1, collect($stats['steps'])->firstWhere('step', 'digest')['booked']);
        $this->assertSame(12500.0, $stats['totals']['revenue']);
    }

    public function test_unsubscribe_stops_every_journey_email(): void
    {
        $u = $this->customer($this->master, ['email' => 'stop@example.test']);
        $this->get(EmailPreferencesController::link('stop@example.test'))->assertOk();
        $u->refresh();
        $this->assertTrue($u->engagement_opt_out);
        $this->assertFalse($u->marketing_consent);
        $this->assertNull($this->journeys->sendStep($u, 'need_help'));
        $this->assertNull($this->journeys->sendStep($u, 'digest'));
    }

    public function test_white_label_partner_brand_and_modes(): void
    {
        $u = $this->customer($this->acme, ['email' => 'acme-cust@example.test', 'created_at' => $this->at->copy()->subDays(1)->subHour()]);
        $this->journeys->run($this->at);
        $m = EngagementMessage::query()->where('user_id', $u->id)->where('step', 'services_tour')->sole();
        $this->assertSame($this->acme->id, $m->tenant_id);
        $this->assertStringStartsWith('https://acmetravel.com/packages', $m->target_url);

        // Partner switches journeys off: nothing more for its people, nor FyndMyTrip's announcements.
        $admin = $this->createUserForTenant($this->acme, User::ROLE_PARTNER_ADMIN);
        Sanctum::actingAs($admin);
        $this->putJson('/api/engagement', ['mode' => 'off'])->assertOk()->assertJsonPath('data.mode', 'off');
        $this->assertNull($this->journeys->sendStep($u->fresh(), 'need_help'));
        $this->assertSame(0, $this->journeys->announcementAudience(['tenant_id' => null, 'audience' => 'all', 'activity' => 'any'])->where('users.id', $u->id)->count());

        // Own journey: its own timing.
        $this->putJson('/api/engagement', ['mode' => 'own', 'steps' => ['need_help' => ['days' => 2]]])->assertOk()
            ->assertJsonPath('data.mode', 'own');
        $this->assertSame(2, $this->journeys->stepsFor($this->acme->fresh())['need_help']['days']);
        $this->assertSame(7, $this->journeys->stepsFor($this->master)['need_help']['days']);
        // A partner cannot change FyndMyTrip's settings or run the job.
        $this->putJson('/api/engagement', ['settings' => ['enabled' => false]])->assertOk();
        $this->assertTrue(app(SettingsService::class)->value('engagement', 'enabled'));
        $this->postJson('/api/engagement/run-now')->assertForbidden();

        // Customers and agents have no access.
        Sanctum::actingAs($u);
        $this->getJson('/api/engagement')->assertForbidden();
    }

    public function test_announcements_reach_the_chosen_segment_and_new_coupons_announce_themselves(): void
    {
        $staff = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        $flyer = $this->customer($this->master, ['email' => 'flyer@example.test']);
        SearchEvent::query()->create(['tenant_id' => $this->master->id, 'user_id' => $flyer->id, 'module' => 'hotel', 'summary' => 'Goa', 'query' => [], 'searched_at' => now()->subDay()]);
        $this->customer($this->master, ['email' => 'other@example.test']);
        $this->customer($this->master, ['email' => 'noconsent@example.test', 'marketing_consent' => false]);
        $agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT);
        $this->person($agency, User::ROLE_AGENT, ['email' => 'agent@example.test', 'marketing_consent' => true]);

        Sanctum::actingAs($staff);
        $this->getJson('/api/engagement/audience?audience=customers&interest=hotel')->assertOk()->assertJsonPath('data.count', 1);
        $this->getJson('/api/engagement/audience?audience=all')->assertJsonPath('data.count', 3);
        $this->getJson('/api/engagement/audience?audience=agents')->assertJsonPath('data.count', 1);

        $id = $this->postJson('/api/engagement/announcements', ['kind' => 'new_service', 'title' => 'Now: cruises', 'body' => 'Book cruises from Chennai.',
            'audience' => 'customers', 'cta_label' => 'See cruises', 'cta_path' => '/cruises'])->assertCreated()->json('data.id');
        $this->postJson("/api/engagement/announcements/{$id}/send")->assertOk();
        $this->assertEqualsCanonicalizing(['flyer@example.test', 'other@example.test'], $this->sent('engage_announcement')->pluck('recipient')->all());
        $this->assertSame('sent', EngagementAnnouncement::query()->find($id)->status);
        $this->postJson("/api/engagement/announcements/{$id}/send")->assertStatus(422);

        // A new coupon (after journeys started) is announced on the next run.
        Coupon::query()->create(['tenant_id' => null, 'code' => 'HOTEL10', 'discount_type' => Coupon::DISCOUNT_PERCENTAGE, 'value' => 10,
            'applicable_modules' => ['hotel'], 'valid_from' => now()->subDay(), 'valid_to' => now()->addMonth(), 'status' => Coupon::STATUS_ACTIVE]);
        Carbon::setTestNow($this->at->copy()->addDays(8));
        $this->journeys->run(now());
        $a = EngagementAnnouncement::query()->where('kind', 'coupon')->sole();
        $this->assertSame('HOTEL10', $a->coupon_code);
        $this->assertSame('hotel', $a->interest);
        $this->assertSame(['flyer@example.test'], EngagementMessage::query()->where('announcement_id', $a->id)->get()->map(fn ($m) => User::find($m->user_id)->email)->all());
        $this->journeys->run(now()->addMinutes(15));
        $this->assertSame(1, EngagementAnnouncement::query()->where('kind', 'coupon')->count());
    }

    public function test_admin_page_saves_settings_and_sends_a_test(): void
    {
        $staff = $this->createUserForTenant($this->master, User::ROLE_STAFF, ['email' => 'ops@example.test']);
        Sanctum::actingAs($staff);
        $this->getJson('/api/engagement')->assertOk()->assertJsonPath('data.scope.type', 'master')->assertJsonCount(8, 'data.steps');
        $this->putJson('/api/engagement', ['settings' => ['send_from_hour' => 8, 'max_marketing_per_week' => 2],
            'steps' => ['first_offer' => ['days' => 2, 'coupon_code' => 'first20', 'path' => '/hotels'], 'digest' => ['enabled' => false]]])->assertOk();
        $steps = $this->journeys->stepsFor(null);
        $this->assertSame('FIRST20', $steps['first_offer']['coupon_code']);
        $this->assertFalse($steps['digest']['enabled']);
        $this->assertSame(2, $this->journeys->settings()['max_marketing_per_week']);
        $this->putJson('/api/engagement', ['steps' => ['first_offer' => ['path' => 'javascript:alert(1)']]])->assertStatus(422);

        $this->postJson('/api/engagement/test', ['step' => 'welcome', 'as' => 'agent'])->assertOk();
        $this->assertCount(1, $this->sent('engage_welcome_agent', 'ops@example.test'));
        $this->assertSame(0, EngagementMessage::query()->count()); // tests are not counted
    }

    public function test_agent_gets_an_account_instantly_and_books_once_verified(): void
    {
        $r = $this->withHeaders(self::FMT)->post('/api/agent-signup', $this->agentForm('sky@example.test'))->assertCreated();
        $this->assertTrue($r->json('data.instant'));
        $this->assertSame('awaiting_documents', $r->json('data.verification'));
        $this->assertNotEmpty($r->json('token'));
        $agent = User::query()->where('email', 'sky@example.test')->firstOrFail();
        $this->assertSame(User::ROLE_AGENT, $agent->role);
        $this->assertSame('agent', $agent->signup_type);
        $this->assertTrue($agent->marketing_consent);
        $this->assertSame($this->master->id, $agent->tenant->parent_tenant_id);
        $this->assertCount(1, $this->sent('engage_welcome_agent', 'sky@example.test'));
        $this->assertStringContainsString('/business-verification', EngagementMessage::query()->where('user_id', $agent->id)->sole()->target_url);

        // Cannot book until verified.
        try {
            $this->booking($agent, Booking::STATUS_HELD);
            $this->fail('booking should be refused');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        Sanctum::actingAs($agent);
        $this->getJson('/api/agent/verification')->assertOk()->assertJsonPath('data.status', 'awaiting_documents')->assertJsonPath('data.can_book', false);
        $this->post('/api/agent/verification', ['documents' => ['pan' => UploadedFile::fake()->create('pan.pdf', 40, 'application/pdf')]], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.status', 'awaiting_documents');
        $this->post('/api/agent/verification', ['documents' => ['id_proof' => UploadedFile::fake()->image('id.jpg')]], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.status', 'pending');

        // Day 2 reminder only while not verified.
        $staff = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        Sanctum::actingAs($staff);
        $appId = \App\Domains\Kyc\Models\AgentApplication::query()->where('email', 'sky@example.test')->value('id');
        $this->postJson("/api/admin/agent-applications/{$appId}/reject", ['reason' => 'PAN is blurred'])->assertOk();
        $this->assertSame('rejected', data_get($agent->tenant->fresh()->config, 'signup.kyc'));
        Sanctum::actingAs($agent);
        $this->getJson('/api/agent/verification')->assertJsonPath('data.rejection_reason', 'PAN is blurred');
        $this->post('/api/agent/verification', ['documents' => ['pan' => UploadedFile::fake()->create('pan2.pdf', 40, 'application/pdf')]], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.status', 'pending');
        Sanctum::actingAs($staff);
        $this->postJson("/api/admin/agent-applications/{$appId}/approve")->assertOk();
        $this->assertSame('verified', data_get($agent->tenant->fresh()->config, 'signup.kyc'));
        $this->assertNull($this->journeys->sendStep($agent->fresh(), 'verify_reminder'));

        $this->assertNotNull($this->booking($agent->fresh(), Booking::STATUS_HELD)->id);
    }

    public function test_approval_mode_keeps_the_old_application_flow(): void
    {
        app(SettingsService::class)->put('engagement', ['agent_signup' => ['mode' => 'approval']]);
        $this->withHeaders(self::FMT)->post('/api/agent-signup', $this->agentForm('appr@example.test'))->assertStatus(422); // documents required
        $r = $this->withHeaders(self::FMT)->post('/api/agent-signup', $this->agentForm('appr@example.test', true))->assertCreated();
        $this->assertNull($r->json('token'));
        $this->assertSame(0, User::query()->where('email', 'appr@example.test')->count());
    }

    public function test_booking_before_verification_can_be_allowed(): void
    {
        $this->withHeaders(self::ACME)->post('/api/agent-signup', $this->agentForm('acme-agent@example.test'))->assertCreated();
        $agent = User::query()->where('email', 'acme-agent@example.test')->firstOrFail();
        $this->assertSame($this->acme->id, $agent->tenant->parent_tenant_id);
        $this->assertSame($this->acme->id, $this->journeys->brandFor($agent)->id);
        app(SettingsService::class)->put('engagement', ['agent_signup' => ['book_before_verification' => true]]);
        $this->assertNotNull($this->booking($agent, Booking::STATUS_HELD)->id);
    }
}
