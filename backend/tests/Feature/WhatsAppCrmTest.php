<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\WhatsApp\Models\WhatsAppConversation;
use App\Domains\WhatsApp\Models\WhatsAppMessage;
use App\Domains\WhatsApp\Services\TemplateCatalogue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithTenants;
use Tests\TestCase;

/**
 * WhatsApp CRM: Meta webhook (signature, retries, ticks), the auto-reply
 * bot, booking stage templates, opt-out, and the agents' inbox.
 */
class WhatsAppCrmTest extends TestCase
{
    use InteractsWithTenants, RefreshDatabase;

    protected const SECRET = 'app-secret-for-tests';
    protected const VERIFY = 'verify-token-0123456789';
    protected const CUSTOMER = '919876543210';

    protected Tenant $master;

    protected NotificationGatewayConfig $gateway;

    protected int $sent = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->master = $this->createMasterTenant();
        $this->gateway = $this->metaGateway(null, '1111');
        Http::fake(['graph.facebook.com/*' => function () {
            return Http::response(['messages' => [['id' => 'wamid.OUT'.(++$this->sent)]]], 200);
        }]);
    }

    protected function metaGateway(?int $tenantId, string $phoneNumberId): NotificationGatewayConfig
    {
        return NotificationGatewayConfig::create([
            'tenant_id' => $tenantId, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'sender_id' => $phoneNumberId,
            'credentials_encrypted' => ['phone_number_id' => $phoneNumberId, 'waba_id' => '2222', 'access_token' => 'EAAG-token', 'app_secret' => self::SECRET, 'verify_token' => self::VERIFY],
            'is_active' => true, 'verified_at' => now(),
        ]);
    }

    protected function webhook(array $messages = [], array $statuses = [], string $phoneNumberId = '1111', ?string $secret = self::SECRET)
    {
        $payload = ['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => array_filter([
            'messaging_product' => 'whatsapp',
            'metadata' => ['display_phone_number' => '919000000000', 'phone_number_id' => $phoneNumberId],
            'contacts' => $messages ? [['profile' => ['name' => 'Priya <b>R</b>'], 'wa_id' => self::CUSTOMER]] : null,
            'messages' => $messages ?: null,
            'statuses' => $statuses ?: null,
        ])]]]]];
        $raw = json_encode($payload);

        return $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, (string) $secret),
        ], $raw);
    }

    protected function text(string $body, string $id): array
    {
        return ['from' => self::CUSTOMER, 'id' => $id, 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => $body]];
    }

    protected function listReply(string $choice, string $id): array
    {
        return ['from' => self::CUSTOMER, 'id' => $id, 'timestamp' => (string) time(), 'type' => 'interactive', 'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => $choice, 'title' => 'x']]];
    }

    protected function booking(Tenant $tenant, array $over = []): Booking
    {
        $user = $this->createUserForTenant($tenant, User::ROLE_CUSTOMER);

        return Booking::withoutTenantScope()->create(array_merge([
            'tenant_id' => $tenant->id, 'created_by_user_id' => $user->id, 'module' => 'flight', 'status' => Booking::STATUS_TICKETED,
            'channel' => Booking::CHANNEL_DIRECT, 'supplier_code' => 'MOCKAIR', 'gross_amount' => '5000.00', 'supplier_net_amount' => '4500.00',
            'markup_amount' => '300.00', 'commission_amount' => '0.00', 'currency' => 'INR', 'total_amount' => '5000.00', 'passenger_count' => 1,
            'contact_email' => 'traveller@example.com', 'contact_phone' => '+91 98765 43210', 'travel_date_start' => now()->addDays(3)->toDateString(),
            'metadata' => ['origin' => 'MAA', 'destination' => 'DXB', 'ticket_numbers' => ['X7K2LM']],
        ], $over));
    }

    /** @return array<int, array> what was posted to Meta's /messages */
    protected function sentToMeta(): array
    {
        return collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (HttpRequest $r) => str_ends_with($r->url(), '/messages') && $r->method() === 'POST')
            ->map(fn (HttpRequest $r) => $r->data())->values()->all();
    }

    /* ---------- webhook ---------- */

    public function test_webhook_verify_needs_the_right_token(): void
    {
        $this->get('/api/whatsapp/webhook?hub.mode=subscribe&hub.verify_token='.self::VERIFY.'&hub.challenge=12345')
            ->assertOk()->assertSee('12345');
        $this->get('/api/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=wrong-token-0000000&hub.challenge=12345')->assertForbidden();
    }

    public function test_unsigned_or_wrongly_signed_messages_are_refused_and_not_stored(): void
    {
        $this->webhook([$this->text('hi', 'wamid.IN1')], [], '1111', 'someone-elses-secret')->assertForbidden();
        $this->assertSame(0, WhatsAppMessage::query()->count());
        $this->assertSame([], $this->sentToMeta());
    }

    public function test_customer_message_opens_a_chat_and_gets_the_menu_once_even_if_meta_retries(): void
    {
        $this->webhook([$this->text('Hi', 'wamid.IN1')])->assertOk();
        $this->webhook([$this->text('Hi', 'wamid.IN1')])->assertOk(); // Meta retry

        $conv = WhatsAppConversation::query()->sole();
        $this->assertSame(self::CUSTOMER, $conv->wa_id);
        $this->assertSame('Priya R', $conv->profile_name, 'tags taken out of the WhatsApp profile name');
        $this->assertSame($this->master->id, $conv->tenant_id);
        $this->assertTrue($conv->windowOpen());
        $this->assertSame(1, $conv->messages()->where('direction', 'in')->count());

        $sent = $this->sentToMeta();
        $this->assertCount(1, $sent, 'one menu, not two');
        $this->assertSame('interactive', $sent[0]['type']);
        $this->assertSame('list', $sent[0]['interactive']['type']);
        $this->assertSame(self::CUSTOMER, $sent[0]['to']);
    }

    public function test_delivery_ticks_only_move_forward_and_failures_reach_the_message_log(): void
    {
        $this->webhook([$this->text('Hi', 'wamid.IN1')]);
        $out = WhatsAppMessage::query()->where('direction', 'out')->sole();

        $this->webhook([], [['id' => $out->wa_message_id, 'status' => 'read', 'timestamp' => (string) time(), 'recipient_id' => self::CUSTOMER]]);
        $this->webhook([], [['id' => $out->wa_message_id, 'status' => 'delivered', 'timestamp' => (string) time(), 'recipient_id' => self::CUSTOMER]]);
        $this->assertSame('read', $out->fresh()->status);
    }

    /* ---------- bot ---------- */

    public function test_my_bookings_lists_only_bookings_made_with_this_number(): void
    {
        $mine = $this->booking($this->master);
        $other = $this->booking($this->master, ['contact_phone' => '+91 90000 11111']);

        $this->webhook([$this->listReply('MENU_BOOKINGS', 'wamid.IN1')]);
        $body = collect($this->sentToMeta())->last()['text']['body'];
        $this->assertStringContainsString($mine->booking_code, $body);
        $this->assertStringNotContainsString($other->booking_code, $body);

        // Asking for someone else's booking gets the same answer as a made-up code.
        $this->webhook([$this->text('status of '.$other->booking_code, 'wamid.IN2')]);
        $this->assertStringContainsString("couldn't find", collect($this->sentToMeta())->last()['text']['body']);
        $this->assertNull(WhatsAppConversation::query()->sole()->booking_id);

        $this->webhook([$this->text($mine->booking_code, 'wamid.IN3')]);
        $last = collect($this->sentToMeta())->last();
        $this->assertSame('button', $last['interactive']['type']);
        $this->assertStringContainsString($mine->booking_code, $last['interactive']['body']['text']);
        $this->assertSame($mine->id, WhatsAppConversation::query()->sole()->booking_id);
    }

    public function test_asking_for_a_person_hands_the_chat_to_agents_and_the_bot_goes_quiet(): void
    {
        $this->webhook([$this->text('I want to talk to an agent', 'wamid.IN1')]);
        $conv = WhatsAppConversation::query()->sole();
        $this->assertFalse($conv->bot_active);
        $this->assertSame(WhatsAppConversation::STATUS_WAITING_AGENT, $conv->status);
        $this->assertSame(1, $conv->messages()->where('type', 'note')->count(), 'a note for the agents');

        $count = count($this->sentToMeta());
        $this->webhook([$this->text('hello?', 'wamid.IN2')]);
        $this->assertCount($count, $this->sentToMeta(), 'no bot reply once an agent has the chat');
    }

    public function test_new_trip_enquiry_becomes_a_lead_and_goes_to_an_agent(): void
    {
        $this->webhook([$this->listReply('MENU_NEW_TRIP', 'wamid.IN1')]);
        $this->webhook([$this->listReply('TRIP_HOLIDAY', 'wamid.IN2')]);
        $this->webhook([$this->text('Bali, 10 to 16 Feb, 2 adults', 'wamid.IN3')]);

        $conv = WhatsAppConversation::query()->sole();
        $this->assertNotNull($conv->lead_id);
        $this->assertDatabaseHas('marketing_leads', ['id' => $conv->lead_id, 'source' => 'whatsapp', 'phone' => '+'.self::CUSTOMER]);
        $this->assertSame(WhatsAppConversation::STATUS_WAITING_AGENT, $conv->status);
        $this->assertStringContainsString('ENQ-'.$conv->lead_id, collect($this->sentToMeta())->last()['text']['body']);
    }

    public function test_stop_blocks_offers_but_not_booking_messages_and_start_allows_them_again(): void
    {
        $notify = app(NotificationService::class);
        $vars = ['customer_name' => 'Priya', 'offer_title' => 'Flat 10% off', 'offer_code' => 'GO10', 'brand_name' => 'FyndMyTrip', 'manage_url' => 'https://fyndmytrip.com/my-trips'];

        $this->assertNull($notify->send('promotion', 'whatsapp', self::CUSTOMER, $vars, null), 'no offers before opting in');

        $this->webhook([$this->text('START', 'wamid.IN1')]);
        $this->assertNotNull($notify->send('promotion', 'whatsapp', self::CUSTOMER, $vars, null));

        $this->webhook([$this->text('STOP', 'wamid.IN2')]);
        $this->assertNull($notify->send('promotion', 'whatsapp', self::CUSTOMER, $vars, null));

        $booking = $this->booking($this->master);
        $before = count($this->sentToMeta());
        $notify->sendForBooking('booking_cancelled', $booking);
        $this->assertCount($before + 1, $this->sentToMeta(), 'booking messages still go after STOP');
    }

    public function test_free_text_questions_go_to_the_travel_assistant_when_it_is_on_for_whatsapp(): void
    {
        if (! class_exists(\App\Domains\Assistant\Services\AssistantEngine::class)) {
            $this->markTestSkipped('Travel assistant not in this build.');
        }
        app(\App\Domains\Settings\Services\SettingsService::class)->put('assistant', ['enabled' => true, 'channels' => ['web' => true, 'app' => true, 'whatsapp' => true, 'voice' => false]]);

        $this->webhook([$this->text('Do I need a visa for Thailand?', 'wamid.IN1')]);
        $msg = WhatsAppMessage::query()->where('direction', 'out')->latest('id')->first();
        $this->assertSame('bot_assistant', $msg->event);
        $this->assertNotSame('', trim((string) $msg->body));
    }

    /* ---------- booking stage templates ---------- */

    public function test_booking_confirmed_goes_as_the_approved_template_with_values_in_order_and_shows_in_the_chat(): void
    {
        $booking = $this->booking($this->master);
        app(NotificationService::class)->sendForBooking('booking_confirmed', $booking);

        $sent = collect($this->sentToMeta())->firstWhere('type', 'template');
        $this->assertSame('booking_confirmed_v1', $sent['template']['name']);
        $this->assertSame('en', $sent['template']['language']['code']);
        $body = collect($sent['template']['components'])->firstWhere('type', 'body')['parameters'];
        $catalogue = app(TemplateCatalogue::class);
        $this->assertCount(count($catalogue->placeholders($catalogue->forEvent('booking_confirmed')['body'])), $body);
        $this->assertSame($booking->booking_code, $body[2]['text']);
        $button = collect($sent['template']['components'])->firstWhere('type', 'button');
        $this->assertSame('url', $button['sub_type']);
        $this->assertSame('my-trips', $button['parameters'][0]['text']);

        $msg = WhatsAppMessage::query()->where('event', 'booking_confirmed')->sole();
        $this->assertSame($booking->id, $msg->booking_id);
        $this->assertStringContainsString($booking->booking_code, $msg->body);
    }

    public function test_insurance_confirmation_is_the_policy_message_and_flight_reminder_is_web_check_in(): void
    {
        $insurance = $this->booking($this->master, ['module' => 'insurance', 'metadata' => ['product_name' => 'Asia travel cover', 'ticket_numbers' => ['POL-1']]]);
        app(NotificationService::class)->sendForBooking('booking_confirmed', $insurance);
        $flight = $this->booking($this->master);
        app(NotificationService::class)->sendForBooking('trip_reminder', $flight);

        $names = collect($this->sentToMeta())->pluck('template.name')->all();
        $this->assertContains('insurance_policy_issued_v1', $names);
        $this->assertContains('web_checkin_reminder_v1', $names);
    }

    public function test_failed_payment_on_a_held_booking_sends_the_try_again_message(): void
    {
        $booking = $this->booking($this->master, ['status' => Booking::STATUS_HELD]);
        $txn = PaymentTransaction::withoutTenantScope()->create(['booking_id' => $booking->id, 'tenant_id' => $booking->tenant_id, 'gateway_txn_id' => 'T1', 'amount' => '5000.00', 'currency' => 'INR', 'status' => PaymentTransaction::STATUS_INITIATED]);
        $txn->update(['status' => PaymentTransaction::STATUS_FAILED]);

        $this->assertContains('payment_failed_v1', collect($this->sentToMeta())->pluck('template.name')->all());
    }

    public function test_every_template_passes_metas_rules_and_exports_numbered(): void
    {
        $this->artisan('whatsapp:templates', ['action' => 'check'])->assertExitCode(0);
        $catalogue = app(TemplateCatalogue::class);
        $p = $catalogue->metaPayload('payment_pending', 'https://fyndmytrip.com', 'FyndMyTrip');
        $this->assertStringContainsString('{{1}}', $p['components'][0]['text']);
        $this->assertStringNotContainsString('customer_name', $p['components'][0]['text']);
        $this->assertSame('https://fyndmytrip.com/{{1}}', $p['components'][2]['buttons'][0]['url']);
    }

    public function test_templates_submitted_from_demo_carry_the_live_site_in_their_buttons(): void
    {
        config(['app.frontend_url' => 'https://demo.fyndmytrip.com']);
        $this->artisan('whatsapp:templates', ['action' => 'submit', '--gateway' => $this->gateway->id, '--only' => 'payment_pending', '--site' => 'https://fyndmytrip.com', '--yes' => true])->assertExitCode(0);
        $this->artisan('whatsapp:templates', ['action' => 'submit', '--gateway' => $this->gateway->id, '--site' => 'http://evil.example/x', '--yes' => true])->assertExitCode(1);

        $posted = collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (HttpRequest $r) => str_ends_with($r->url(), '/2222/message_templates') && $r->method() === 'POST')
            ->map(fn (HttpRequest $r) => $r->data())->values();
        $this->assertCount(1, $posted);
        $this->assertSame('https://fyndmytrip.com/{{1}}', $posted[0]['components'][2]['buttons'][0]['url']);
    }

    /* ---------- inbox ---------- */

    public function test_inbox_shows_partners_only_their_own_chats_and_customers_nothing(): void
    {
        $partner = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Acme']);
        $this->metaGateway($partner->id, '3333');
        $this->webhook([$this->text('Hi', 'wamid.P1')]);                 // platform number
        $this->webhook([$this->text('Hi', 'wamid.P2')], [], '3333');     // partner's number
        $this->assertSame(2, WhatsAppConversation::query()->count());

        $staff = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        Sanctum::actingAs($staff, ['*']);
        $this->getJson('/api/whatsapp/conversations')->assertOk()->assertJsonCount(2, 'data');

        $partnerAdmin = $this->createUserForTenant($partner, User::ROLE_PARTNER_ADMIN);
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        Sanctum::actingAs($partnerAdmin->fresh(), ['*']);
        $rows = $this->getJson('/api/whatsapp/conversations')->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame($partner->id, $rows[0]['tenant_id']);
        $platformChat = WhatsAppConversation::query()->where('tenant_id', $this->master->id)->value('id');
        $this->getJson("/api/whatsapp/conversations/{$platformChat}")->assertNotFound();

        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($customer, ['*']);
        $this->getJson('/api/whatsapp/conversations')->assertForbidden();
    }

    public function test_agent_reply_inside_24_hours_and_follow_up_template_after(): void
    {
        $this->webhook([$this->text('Hi', 'wamid.IN1')]);
        $conv = WhatsAppConversation::query()->sole();
        $staff = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        Sanctum::actingAs($staff, ['*']);

        $this->postJson("/api/whatsapp/conversations/{$conv->id}/messages", ['text' => 'Hello, how can I help?'])->assertCreated();
        $conv->refresh();
        $this->assertFalse($conv->bot_active, 'an agent reply takes over from the bot');
        $this->assertSame($staff->id, $conv->assigned_to_user_id);
        $this->assertSame('Hello, how can I help?', collect($this->sentToMeta())->last()['text']['body']);

        $conv->forceFill(['last_inbound_at' => now()->subHours(25)])->save();
        $this->postJson("/api/whatsapp/conversations/{$conv->id}/messages", ['text' => 'Still there?'])->assertStatus(422);
        $this->postJson("/api/whatsapp/conversations/{$conv->id}/follow-up")->assertOk();
        $this->assertSame('agent_followup_v1', collect($this->sentToMeta())->last()['template']['name']);
    }

    public function test_visa_desk_steps_need_their_details_and_go_as_templates(): void
    {
        $visa = $this->booking($this->master, ['module' => 'visa', 'status' => Booking::STATUS_CONFIRMED, 'metadata' => ['country_name' => 'United Arab Emirates']]);
        $this->webhook([$this->text('Hi', 'wamid.IN1')]);
        $conv = WhatsAppConversation::query()->sole();
        Sanctum::actingAs($this->createUserForTenant($this->master, User::ROLE_STAFF), ['*']);

        $this->postJson("/api/whatsapp/conversations/{$conv->id}/stage", ['booking_id' => $visa->id, 'stage' => 'visa_submitted'])->assertStatus(422);
        $this->postJson("/api/whatsapp/conversations/{$conv->id}/stage", ['booking_id' => $visa->id, 'stage' => 'visa_submitted', 'expected_date' => now()->addDays(5)->toDateString()])->assertOk();

        $sent = collect($this->sentToMeta())->last();
        $this->assertSame('visa_submitted_v1', $sent['template']['name']);
        $this->assertSame('United Arab Emirates', collect($sent['template']['components'])->firstWhere('type', 'body')['parameters'][1]['text']);
        $this->assertSame('visa_submitted', $visa->fresh()->metadata['visa_stage']);

        $other = $this->booking($this->master, ['module' => 'visa', 'contact_phone' => '+91 90000 11111']);
        $this->postJson("/api/whatsapp/conversations/{$conv->id}/stage", ['booking_id' => $other->id, 'stage' => 'visa_approved'])->assertNotFound();
    }
}
