<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\WhatsApp\Models\WhatsAppBroadcast;
use App\Domains\WhatsApp\Models\WhatsAppConnection;
use App\Domains\WhatsApp\Models\WhatsAppContact;
use App\Domains\WhatsApp\Models\WhatsAppConversation;
use App\Domains\WhatsApp\Models\WhatsAppMessage;
use App\Domains\WhatsApp\Models\WhatsAppTeam;
use App\Domains\WhatsApp\Models\WhatsAppTemplateApproval;
use App\Domains\WhatsApp\Services\TemplateCatalogue;
use App\Models\User;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

/**
 * WhatsApp CRM, second part: connecting a number with Meta's Embedded Signup
 * (also one that stays on the WhatsApp Business app), the app's history,
 * contacts and phone replies, who each chat is with, teams, tickets in the
 * chat, and broadcasts.
 */
class WhatsAppCrmConnectTest extends WhatsAppTestCase
{
    /** @var array<int, array{0: string, 1: string}> method + path of every Meta call */
    protected array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'whatsapp.app_secret' => self::SECRET,
            'whatsapp.embedded_signup.app_id' => '123456',
            'whatsapp.embedded_signup.config_id' => '654321',
        ]);
        $this->fakeMeta();
    }

    protected function fakeMeta(): void
    {
        Http::swap(new Factory);
        Http::fake(['graph.facebook.com/*' => function (HttpRequest $r) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            $this->calls[] = [$r->method(), $path];

            return match (true) {
                str_contains($path, '/oauth/access_token') => Http::response(['access_token' => 'EAAB-business-token', 'token_type' => 'bearer']),
                str_ends_with($path, '/phone_numbers') => Http::response(['data' => [['id' => '7777', 'display_phone_number' => '+91 90000 00000', 'verified_name' => 'FyndMyTrip']]]),
                str_ends_with($path, '/subscribed_apps') => Http::response(['success' => true]),
                str_ends_with($path, '/register') => Http::response(['success' => true]),
                str_ends_with($path, '/smb_app_data') => Http::response(['messaging_product' => 'whatsapp', 'request_id' => 'req-'.count($this->calls)]),
                str_ends_with($path, '/media') => Http::response(['id' => 'media-1']),
                default => Http::response(['messages' => [['id' => 'wamid.OUT'.(++$this->sent)]]]),
            };
        }]);
    }

    protected function signed(array $payload)
    {
        $raw = json_encode($payload);

        return $this->call('POST', '/api/whatsapp/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, self::SECRET),
        ], $raw);
    }

    protected function change(string $field, array $value, string $phoneNumberId = '1111'): array
    {
        return ['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => $field, 'value' => [
            'messaging_product' => 'whatsapp',
            'metadata' => ['display_phone_number' => '919000000000', 'phone_number_id' => $phoneNumberId],
        ] + $value]]]]];
    }

    /* ---------- connecting a number ---------- */

    public function test_a_manager_connects_a_number_that_stays_on_the_business_app_and_history_is_requested(): void
    {
        NotificationGatewayConfig::query()->delete();
        config(['whatsapp.webhook_url' => 'https://api-demo.example.com/api/whatsapp/webhook', 'whatsapp.verify_token' => self::VERIFY]);
        $admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        Sanctum::actingAs($admin, ['*']);

        $this->getJson('/api/whatsapp/connect')->assertOk()->assertJsonPath('app_id', '123456')->assertJsonPath('config_id', '654321')->assertJsonPath('ready', true)->assertJsonPath('es_feature', 'whatsapp_business_app_onboarding');
        $res = $this->postJson('/api/whatsapp/connect', ['code' => 'one-time-code', 'waba_id' => '2222', 'phone_number_id' => '7777', 'coexistence' => true])->assertCreated();
        $this->assertSame([], $res->json('warnings'));

        $gateway = NotificationGatewayConfig::query()->sole();
        $this->assertNull($gateway->tenant_id);
        $this->assertSame('meta_cloud', $gateway->provider);
        $this->assertSame('7777', $gateway->credentials_encrypted['phone_number_id']);
        $this->assertSame('EAAB-business-token', $gateway->credentials_encrypted['access_token']);
        $conn = WhatsAppConnection::query()->sole();
        $this->assertTrue($conn->coexistence);
        $this->assertNotNull($conn->history_sync_request_id);
        $this->assertNotNull($conn->contacts_sync_request_id);

        $paths = collect($this->calls)->map(fn ($c) => $c[0].' '.$c[1]);
        $this->assertTrue($paths->contains(fn ($p) => str_ends_with($p, '/2222/subscribed_apps') && str_starts_with($p, 'POST')));
        // Its webhooks go to our endpoint; the Meta app's own callback URL is left alone.
        Http::assertSent(fn (HttpRequest $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/2222/subscribed_apps')
            && $r['override_callback_uri'] === 'https://api-demo.example.com/api/whatsapp/webhook'
            && $r['verify_token'] === self::VERIFY);
        // ...and on the number itself, or Meta can keep the messages at the app's URL (one grey tick).
        Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/7777')
            && ($r['webhook_configuration']['override_callback_uri'] ?? null) === 'https://api-demo.example.com/api/whatsapp/webhook');
        $this->assertSame(2, $paths->filter(fn ($p) => str_ends_with($p, '/7777/smb_app_data'))->count());
        // A number on the WhatsApp Business app is already registered: no register call.
        $this->assertFalse($paths->contains(fn ($p) => str_ends_with($p, '/register')));
        // The token never comes back to the page.
        $this->assertStringNotContainsString('EAAB', $res->getContent());
    }

    public function test_only_managers_connect_and_a_partner_cannot_take_the_platforms_number(): void
    {
        $agentUser = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($agentUser, ['*']);
        $this->postJson('/api/whatsapp/connect', ['code' => 'x', 'waba_id' => '2222', 'coexistence' => false])->assertForbidden();

        $admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        Sanctum::actingAs($admin, ['*']);
        $this->postJson('/api/whatsapp/connect', ['code' => 'x', 'waba_id' => '2222', 'coexistence' => false])->assertCreated();

        $partner = $this->createChildTenant($this->master, Tenant::TYPE_WHITE_LABEL, ['name' => 'Acme']);
        $partnerAdmin = $this->createUserForTenant($partner, User::ROLE_PARTNER_ADMIN);
        $this->seed(\Database\Seeders\RolePermissionSeeder::class);
        Sanctum::actingAs($partnerAdmin->fresh(), ['*']);
        // WhatsApp is a paid add-on: the partner gets in only once it is switched on.
        $this->postJson('/api/whatsapp/connect', ['code' => 'y', 'waba_id' => '2222', 'coexistence' => false])
            ->assertForbidden()->assertJsonPath('addon_required', true);
        app(\App\Domains\WhatsApp\Services\WhatsAppAddon::class)->set($partner, true, 999, $admin);
        $this->postJson('/api/whatsapp/connect', ['code' => 'y', 'waba_id' => '2222', 'coexistence' => false])
            ->assertStatus(422)->assertJsonPath('message', 'This number is already connected to another business on this platform.');
    }

    public function test_a_number_added_in_whatsapp_manager_is_linked_with_a_permanent_key_and_registered_with_its_pin(): void
    {
        NotificationGatewayConfig::query()->delete();
        $admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        Sanctum::actingAs($admin, ['*']);

        $this->postJson('/api/whatsapp/connect/key', ['access_token' => 'EAAG-system-user-key-0123456789', 'waba_id' => '2222', 'phone_number_id' => '7777', 'pin' => '12345'])
            ->assertStatus(422)->assertJsonValidationErrors('pin');
        $res = $this->postJson('/api/whatsapp/connect/key', ['access_token' => 'EAAG-system-user-key-0123456789', 'waba_id' => '2222', 'phone_number_id' => '7777', 'pin' => '246810'])
            ->assertCreated()->assertJsonPath('connection.display_phone_number', '+91 90000 00000');

        $gateway = NotificationGatewayConfig::query()->sole();
        $this->assertSame('EAAG-system-user-key-0123456789', $gateway->credentials_encrypted['access_token']);
        $this->assertFalse(WhatsAppConnection::query()->sole()->coexistence);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/7777/register') && $r['pin'] === '246810');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with((string) parse_url($r->url(), PHP_URL_PATH), '/2222/subscribed_apps'));
        // No app history to copy for a number that is only on the Cloud API.
        $this->assertFalse(collect($this->calls)->contains(fn ($c) => str_ends_with($c[1], '/smb_app_data')));
        // The key and PIN never come back to the page.
        $this->assertStringNotContainsString('EAAG', $res->getContent());
        $this->assertStringNotContainsString('246810', $res->getContent());

        $agentUser = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($agentUser, ['*']);
        $this->postJson('/api/whatsapp/connect/key', ['access_token' => 'EAAG-system-user-key-0123456789', 'waba_id' => '2222'])->assertForbidden();
    }

    /* ---------- WhatsApp Business app: history, contacts, phone replies ---------- */

    public function test_six_months_of_app_history_lands_in_the_chats_with_original_times_and_no_bot_reply(): void
    {
        WhatsAppConnection::query()->create(['gateway_config_id' => $this->gateway->id, 'tenant_id' => null, 'waba_id' => '2222', 'phone_number_id' => '1111', 'coexistence' => true, 'history_sync_request_id' => 'r1']);
        $old = now()->subMonths(2)->timestamp;
        $this->signed($this->change('history', ['history' => [[
            'metadata' => ['phase' => 0, 'chunk_order' => 1, 'progress' => 100],
            'threads' => [[
                'id' => self::CUSTOMER,
                'messages' => [
                    ['from' => self::CUSTOMER, 'id' => 'wamid.H1', 'timestamp' => (string) $old, 'type' => 'text', 'text' => ['body' => 'Need Dubai visa']],
                    ['from' => '919000000000', 'to' => self::CUSTOMER, 'id' => 'wamid.H2', 'timestamp' => (string) ($old + 60), 'type' => 'text', 'text' => ['body' => 'Sure, send passport copy'], 'history_context' => ['status' => 'READ']],
                    ['from' => self::CUSTOMER, 'id' => 'wamid.H3', 'timestamp' => (string) ($old + 120), 'type' => 'media_placeholder'],
                ],
            ]],
        ]]]))->assertOk();
        // Meta resends the chunk: nothing doubles.
        $this->signed($this->change('history', ['history' => [['metadata' => ['progress' => 100], 'threads' => [['id' => self::CUSTOMER, 'messages' => [
            ['from' => self::CUSTOMER, 'id' => 'wamid.H1', 'timestamp' => (string) $old, 'type' => 'text', 'text' => ['body' => 'Need Dubai visa']],
        ]]]]]]))->assertOk();

        $conv = WhatsAppConversation::query()->sole();
        $this->assertSame(3, $conv->messages()->count());
        $msgs = $conv->messages()->orderBy('id')->get();
        $this->assertSame([WhatsAppMessage::IN, WhatsAppMessage::OUT, WhatsAppMessage::IN], $msgs->pluck('direction')->all());
        $this->assertSame('history', $msgs[0]->origin);
        $this->assertSame($old, $msgs[0]->sent_at->timestamp);
        $this->assertSame('read', $msgs[1]->status);
        $this->assertSame(WhatsAppConversation::STATUS_CLOSED, $conv->status);
        $this->assertSame([], $this->sentMessages());
        $conn = WhatsAppConnection::query()->sole();
        $this->assertSame(100, $conn->history_progress);
        $this->assertSame(3, $conn->messages_imported);
        // A number nobody knows becomes a traveller (pax) record, without taking the phone number.
        $this->assertSame(WhatsAppConversation::CONTACT_CUSTOMER, $conv->contact_type);
        $pax = User::query()->find($conv->user_id);
        $this->assertNull($pax->phone);
        $this->assertTrue($pax->is_guest);
        $this->assertSame($this->master->id, $pax->tenant_id);

        // When they sign up with this number, the chat moves to their real account.
        $real = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['phone' => '+91 98765 43210']);
        $this->webhook([$this->text('Hi again', 'wamid.NEW1')]);
        $this->assertSame($real->id, $conv->fresh()->user_id);
    }

    public function test_app_contacts_give_names_and_a_reply_typed_on_the_phone_shows_and_quiets_the_bot(): void
    {
        $this->signed($this->change('smb_app_state_sync', ['state_sync' => [
            ['type' => 'contact', 'contact' => ['full_name' => 'Priya Raman', 'phone_number' => self::CUSTOMER], 'action' => 'add', 'metadata' => ['timestamp' => (string) time()]],
        ]]))->assertOk();
        $this->assertSame('Priya Raman', WhatsAppContact::query()->sole()->name);

        $this->webhook([$this->text('Hi', 'wamid.IN1')]);
        $conv = WhatsAppConversation::query()->sole();
        $this->assertTrue($conv->bot_active);

        $this->signed($this->change('smb_message_echoes', ['message_echoes' => [
            ['from' => '919000000000', 'to' => self::CUSTOMER, 'id' => 'wamid.E1', 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => 'Hi Priya, Saravanan here']],
        ]]))->assertOk();
        $conv->refresh();
        $echo = $conv->messages()->where('wa_message_id', 'wamid.E1')->sole();
        $this->assertSame(WhatsAppMessage::OUT, $echo->direction);
        $this->assertSame('phone', $echo->origin);
        $this->assertFalse($conv->bot_active);

        $before = count($this->sentMessages());
        $this->webhook([$this->text('When can I travel?', 'wamid.IN2')]);
        $this->assertCount($before, $this->sentMessages()); // a person is answering on the phone
    }

    public function test_meta_disconnecting_the_number_turns_it_off(): void
    {
        WhatsAppConnection::query()->create(['gateway_config_id' => $this->gateway->id, 'waba_id' => '2222', 'phone_number_id' => '1111', 'coexistence' => true]);
        $payload = ['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'account_update', 'value' => [
            'event' => 'ACCOUNT_OFFBOARDED', 'waba_info' => ['waba_id' => '2222', 'owner_business_id' => '99'],
        ]]]]]];
        $raw = json_encode($payload);
        $this->call('POST', '/api/whatsapp/webhook', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, 'wrong')], $raw)->assertForbidden();
        $this->assertTrue($this->gateway->fresh()->is_active);

        $this->signed($payload)->assertOk();
        $this->assertFalse($this->gateway->fresh()->is_active);
        $this->assertSame('offboarded', WhatsAppConnection::query()->sole()->status);
    }

    /* ---------- who the chat is with ---------- */

    public function test_an_agents_number_links_the_chat_to_the_agent_company_and_its_bookings(): void
    {
        $agency = $this->createChildTenant($this->master, Tenant::TYPE_AGENT, ['name' => 'Kumar Travels']);
        $agent = $this->createUserForTenant($agency, User::ROLE_AGENT, ['phone' => '+91 98765-43210']);
        $this->booking($agency, ['contact_phone' => '+91 90000 11111', 'booking_code' => 'FMTFL26122501']);

        $this->webhook([$this->text('Hi', 'wamid.IN1')]);
        $conv = WhatsAppConversation::query()->sole();
        $this->assertSame(WhatsAppConversation::CONTACT_AGENT, $conv->contact_type);
        $this->assertSame($agent->id, $conv->user_id);
        $this->assertSame($agency->id, $conv->agent_tenant_id);
        $this->assertSame(0, User::query()->where('is_guest', true)->count()); // no pax made for an agent

        $staff = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        Sanctum::actingAs($staff, ['*']);
        $t = $this->getJson("/api/whatsapp/conversations/{$conv->id}/timeline")->assertOk();
        $t->assertJsonPath('contact.type', 'agent')->assertJsonPath('contact.agent_company', 'Kumar Travels')->assertJsonPath('summary.bookings', 1)
            ->assertJsonPath('contact.search_phone', '9876543210'); // the CRM's bookings search for this person
        $this->assertTrue(collect($t->json('items'))->contains(fn ($i) => $i['kind'] === 'booking' && str_contains($i['title'], 'FMTFL26122501')));
    }

    public function test_an_existing_traveller_is_linked_not_duplicated(): void
    {
        $customer = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER, ['phone' => '098765 43210']);
        $this->webhook([$this->text('Hi', 'wamid.IN1')]);
        $conv = WhatsAppConversation::query()->sole();
        $this->assertSame($customer->id, $conv->user_id);
        $this->assertSame(WhatsAppConversation::CONTACT_CUSTOMER, $conv->contact_type);
        $this->assertSame(0, User::query()->where('is_guest', true)->count());
    }

    /* ---------- teams ---------- */

    public function test_chats_needing_a_person_go_to_team_members_in_turn(): void
    {
        $admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        $a = $this->createUserForTenant($this->master, User::ROLE_STAFF, ['name' => 'Anu']);
        $b = $this->createUserForTenant($this->master, User::ROLE_STAFF, ['name' => 'Bala']);
        Sanctum::actingAs($admin, ['*']);
        $teamId = $this->postJson('/api/whatsapp/teams', ['name' => 'Sales', 'member_ids' => [$a->id, $b->id]])->assertCreated()->json('data.id');
        $outsider = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $this->patchJson("/api/whatsapp/teams/{$teamId}", ['member_ids' => [$outsider->id]])->assertStatus(422);

        foreach (['919876543210', '919876500001', '919876500002'] as $i => $number) {
            $this->postSignedText($number, 'talk to an agent', 'wamid.T'.$i);
        }
        $assigned = WhatsAppConversation::query()->orderBy('id')->pluck('assigned_to_user_id')->all();
        $this->assertSame([$a->id, $b->id, $a->id], $assigned);
        $this->assertSame(3, WhatsAppConversation::query()->where('team_id', $teamId)->count());
    }

    /* ---------- tickets in the chat ---------- */

    public function test_get_my_ticket_sends_the_pdf_only_for_a_booking_made_with_this_number(): void
    {
        $this->instance(\App\Domains\Booking\Services\BookingTicketPdf::class, new class extends \App\Domains\Booking\Services\BookingTicketPdf
        {
            public function forBooking(Booking $booking): ?array
            {
                return ['name' => $booking->booking_code.'-eticket.pdf', 'mime' => 'application/pdf', 'data' => '%PDF-1.4 test'];
            }
        });
        $mine = $this->booking($this->master, ['booking_code' => 'FMTFL26122501']);
        $theirs = $this->booking($this->master, ['booking_code' => 'FMTFL26122502', 'contact_phone' => '+91 90000 22222']);

        $tap = fn ($code, $id) => ['from' => self::CUSTOMER, 'id' => $id, 'timestamp' => (string) time(), 'type' => 'button', 'button' => ['text' => 'Get my ticket here', 'payload' => 'TICKET:'.$code]];
        $this->webhook([$tap('FMTFL26122501', 'wamid.B1')]);
        $docs = collect($this->sentMessages())->where('type', 'document');
        $this->assertCount(1, $docs);
        $this->assertSame('media-1', $docs->first()['document']['id']);
        $this->assertSame('FMTFL26122501-eticket.pdf', $docs->first()['document']['filename']);

        $this->webhook([$tap('FMTFL26122502', 'wamid.B2')]);
        $this->assertCount(1, collect($this->sentMessages())->where('type', 'document')); // not theirs: no file
        $this->assertStringContainsString('could not find that booking', (string) collect($this->sentMessages())->last()['text']['body']);

        // The template's button carries the booking code.
        $parts = app(TemplateCatalogue::class)->sendParts('booking_confirmed', ['booking_code' => 'FMTFL26122501', 'manage_url' => 'https://fyndmytrip.com/my-trips']);
        $this->assertSame('TICKET:FMTFL26122501', $parts['buttons'][1]['value']);
    }

    public function test_a_held_booking_is_paid_from_the_chat_through_a_signed_link_never_with_card_details(): void
    {
        $held = $this->booking($this->master, ['booking_code' => 'FMTFL26122601', 'status' => Booking::STATUS_HELD]);
        $this->webhook([$this->text('I want to pay', 'wamid.P1')]);
        $body = (string) collect($this->sentMessages())->last()['text']['body'];
        $this->assertStringContainsString('FMTFL26122601', $body);
        $this->assertStringContainsString('/api/whatsapp/pay/'.$held->id.'?expires=', $body);
        $this->assertStringContainsString('never ask for card numbers, CVV', $body);
        $this->assertStringNotContainsStringIgnoringCase('enter your card', $body);

        // The link only works signed; it opens the payment page (My Trips while no gateway is set up here).
        preg_match('#https?://\S+/api/whatsapp/pay/\S+#', $body, $m);
        $this->get(parse_url($m[0], PHP_URL_PATH).'?'.parse_url($m[0], PHP_URL_QUERY))->assertRedirect();
        $this->get('/api/whatsapp/pay/'.$held->id)->assertForbidden();
        $this->get('/api/whatsapp/paid?status=success')->assertOk()->assertSee('Payment received')->assertDontSee('FMTFL26122601');

        // An agent sends it from the chat too, only for this customer's held booking.
        $conv = WhatsAppConversation::query()->sole();
        Sanctum::actingAs($this->createUserForTenant($this->master, User::ROLE_STAFF), ['*']);
        $this->postJson("/api/whatsapp/conversations/{$conv->id}/pay-link", ['booking_id' => $held->id])->assertCreated()->assertJsonPath('message', 'Payment link sent in the chat.');
        $paid = $this->booking($this->master, ['booking_code' => 'FMTFL26122602']);
        $this->postJson("/api/whatsapp/conversations/{$conv->id}/pay-link", ['booking_id' => $paid->id])->assertStatus(422);
    }

    public function test_only_a_platform_super_admin_switches_the_ai_assistant_on_whatsapp(): void
    {
        $staff = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        Sanctum::actingAs($staff, ['*']);
        $this->getJson('/api/whatsapp/automations')->assertOk()->assertJsonPath('can_change_ai', false);

        $admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        Sanctum::actingAs($admin, ['*']);
        $this->putJson('/api/whatsapp/automations', ['ai' => true])->assertOk()->assertJsonPath('ai_on', true);
        $this->assertTrue((bool) app(\App\Domains\Settings\Services\SettingsService::class)->value('assistant', 'channels.whatsapp'));
        $this->putJson('/api/whatsapp/automations', ['ai' => false])->assertOk()->assertJsonPath('ai_on', false);
    }

    /* ---------- broadcasts ---------- */

    public function test_broadcasts_reach_only_people_who_agreed_and_wait_for_metas_approval_and_a_confirmed_start(): void
    {
        $admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        foreach (['919876500001', '919876500002', '919876500003'] as $i => $n) {
            $this->postSignedText($n, 'Hi', 'wamid.BC'.$i);
        }
        $convs = WhatsAppConversation::query()->orderBy('id')->get();
        $convs[0]->forceFill(['marketing_opt_in_at' => now()])->save();
        $convs[1]->forceFill(['marketing_opt_in_at' => now(), 'opted_out_at' => now()])->save(); // sent STOP
        // the third never agreed

        Sanctum::actingAs($admin, ['*']);
        $this->postJson('/api/whatsapp/broadcasts/count', ['audience' => ['contact_type' => 'any']])->assertOk()->assertJsonPath('count', 1);
        $this->postJson('/api/whatsapp/broadcasts', ['name' => 'Bookings', 'template_key' => 'booking_confirmed'])->assertStatus(422); // not an offer template
        $id = $this->postJson('/api/whatsapp/broadcasts', ['name' => 'New year', 'template_key' => 'promotion', 'values' => ['offer_title' => 'flat 10% off Dubai holidays', 'offer_code' => 'NY10']])
            ->assertCreated()->assertJsonPath('data.total', 1)->json('data.id');

        $this->postJson("/api/whatsapp/broadcasts/{$id}/start", ['confirm' => true])->assertStatus(422); // Meta has not approved it
        WhatsAppTemplateApproval::query()->create(['gateway_config_id' => $this->gateway->id, 'name' => 'promotion_v1', 'language' => 'en', 'category' => 'MARKETING', 'status' => 'approved']);
        $this->postJson("/api/whatsapp/broadcasts/{$id}/start", [])->assertStatus(422); // needs the confirmation
        $this->postJson("/api/whatsapp/broadcasts/{$id}/start", ['confirm' => true])->assertOk()->assertJsonPath('data.status', 'scheduled');

        config(['whatsapp.broadcasts.pause_microseconds' => 0]);
        $before = count($this->sentMessages());
        $this->artisan('whatsapp:broadcasts')->assertExitCode(0);
        $sent = array_slice($this->sentMessages(), $before);
        $this->assertCount(1, $sent);
        $this->assertSame($convs[0]->wa_id, $sent[0]['to']);
        $this->assertSame('promotion_v1', $sent[0]['template']['name']);
        $this->assertSame(['flat 10% off Dubai holidays', 'NY10', \App\Support\TenantMailBranding::resolve($this->master)['brand_name']], array_slice(array_column($sent[0]['template']['components'][0]['parameters'], 'text'), 1));
        $b = WhatsAppBroadcast::query()->find($id);
        $this->assertSame('done', $b->status);
        $this->assertSame(1, $b->sent);

        // A customer who sent STOP cannot be switched back on by an agent.
        $this->patchJson("/api/whatsapp/conversations/{$convs[1]->id}", ['marketing_opt_in' => true])->assertStatus(422);
        $this->patchJson("/api/whatsapp/conversations/{$convs[2]->id}", ['marketing_opt_in' => true])->assertOk()->assertJsonPath('data.offers_ok', true);
    }

    public function test_an_offer_flyer_goes_with_its_picture_voucher_and_buttons(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        config(['app.url' => 'https://api-demo.example.com', 'app.frontend_url' => 'https://demo.example.com', 'whatsapp.call_number' => '+91 98405 94820']);
        $admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        $this->postSignedText('919876500009', 'Hi', 'wamid.FL1');
        WhatsAppConversation::query()->sole()->forceFill(['marketing_opt_in_at' => now()])->save();
        \App\Domains\Coupons\Models\Coupon::query()->withoutGlobalScopes()->create(['tenant_id' => $this->master->id, 'code' => 'DUBAI10', 'discount_type' => 'percentage', 'value' => 10,
            'valid_from' => now()->subDay(), 'valid_to' => now()->addMonth(), 'status' => 'active', 'applicable_modules' => ['holiday']]);

        Sanctum::actingAs($admin, ['*']);
        $this->getJson('/api/whatsapp/broadcasts/vouchers')->assertOk()->assertJsonPath('data.0.code', 'DUBAI10');
        $flyer = $this->post('/api/whatsapp/broadcasts/flyer', ['file' => \Illuminate\Http\UploadedFile::fake()->image('summer.png', 800, 600)], ['Accept' => 'application/json'])->assertCreated()->json('url');
        $this->assertStringStartsWith(\App\Domains\WhatsApp\Services\Broadcasts::flyerBase(), $flyer);

        $values = ['offer_title' => 'Summer sale on Dubai', 'offer_details' => 'Valid till June.', 'offer_code' => 'DUBAI10', 'offer_url' => 'https://demo.example.com/holidays/dubai'];
        $this->postJson('/api/whatsapp/broadcasts', ['name' => 'No picture', 'template_key' => 'offer_flyer', 'values' => $values + ['flyer_url' => 'https://elsewhere.example.org/x.png']])->assertStatus(422);
        $id = $this->postJson('/api/whatsapp/broadcasts', ['name' => 'Summer', 'template_key' => 'offer_flyer', 'values' => $values + ['flyer_url' => $flyer]])->assertCreated()->json('data.id');
        WhatsAppTemplateApproval::query()->create(['gateway_config_id' => $this->gateway->id, 'name' => 'offer_flyer_v1', 'language' => 'en', 'category' => 'MARKETING', 'status' => 'approved']);
        $this->postJson("/api/whatsapp/broadcasts/{$id}/start", ['confirm' => true])->assertOk();

        config(['whatsapp.broadcasts.pause_microseconds' => 0]);
        $before = count($this->sentMessages());
        $this->artisan('whatsapp:broadcasts')->assertExitCode(0);
        $c = collect(array_slice($this->sentMessages(), $before)[0]['template']['components']);
        $this->assertSame($flyer, $c->firstWhere('type', 'header')['parameters'][0]['image']['link']);
        $url = $c->first(fn ($x) => ($x['sub_type'] ?? '') === 'url');
        $this->assertSame('0', $url['index']);
        $this->assertSame('holidays/dubai', $url['parameters'][0]['text']);
        $this->assertSame('2', $c->first(fn ($x) => ($x['sub_type'] ?? '') === 'quick_reply')['index']); // after the call button

        // What Meta approves: picture on top, call button with the business number.
        $payload = app(TemplateCatalogue::class)->metaPayload('offer_flyer', 'https://demo.example.com', 'FyndMyTrip', 'handle-1');
        $this->assertSame(['type' => 'HEADER', 'format' => 'IMAGE', 'example' => ['header_handle' => ['handle-1']]], $payload['components'][0]);
        $buttons = collect($payload['components'])->firstWhere('type', 'BUTTONS')['buttons'];
        $this->assertSame(['type' => 'PHONE_NUMBER', 'text' => 'Call us', 'phone_number' => '+919840594820'], $buttons[1]);
    }

    public function test_a_regular_offer_goes_out_again_next_week_until_its_next_round_is_cancelled(): void
    {
        $admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        $this->postSignedText('919876500011', 'Hi', 'wamid.RO1');
        WhatsAppConversation::query()->sole()->forceFill(['marketing_opt_in_at' => now()])->save();
        WhatsAppTemplateApproval::query()->create(['gateway_config_id' => $this->gateway->id, 'name' => 'promotion_v1', 'language' => 'en', 'category' => 'MARKETING', 'status' => 'approved']);
        config(['whatsapp.broadcasts.pause_microseconds' => 0]);

        Sanctum::actingAs($admin, ['*']);
        $this->postJson('/api/whatsapp/broadcasts', ['name' => 'Weekend deals', 'template_key' => 'promotion', 'repeat' => 'yearly', 'values' => ['offer_title' => 'x', 'offer_code' => 'y']])->assertStatus(422);
        $id = $this->postJson('/api/whatsapp/broadcasts', ['name' => 'Weekend deals', 'template_key' => 'promotion', 'repeat' => 'weekly', 'values' => ['offer_title' => 'weekend hotel deals', 'offer_code' => 'WKND']])
            ->assertCreated()->assertJsonPath('data.repeat', 'weekly')->json('data.id');
        $this->postJson("/api/whatsapp/broadcasts/{$id}/start", ['confirm' => true])->assertOk();
        $first = WhatsAppBroadcast::query()->find($id);

        $this->artisan('whatsapp:broadcasts')->assertExitCode(0);
        $this->assertSame('done', $first->fresh()->status);
        $next = WhatsAppBroadcast::query()->where('repeat_of_id', $id)->sole();
        $this->assertSame('scheduled', $next->status);
        $this->assertSame('weekly', $next->repeat);
        $this->assertTrue($next->scheduled_at->between($first->scheduled_at->copy()->addWeek()->subMinute(), $first->scheduled_at->copy()->addWeek()->addMinute()));

        // Not due yet: nothing more goes out, and running again does not add a second round.
        $before = count($this->sentMessages());
        $this->artisan('whatsapp:broadcasts')->assertExitCode(0);
        $this->assertCount($before, $this->sentMessages());
        $this->assertSame(1, WhatsAppBroadcast::query()->where('repeat_of_id', $id)->count());

        // Cancelling the scheduled round stops the series.
        $this->postJson("/api/whatsapp/broadcasts/{$next->id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->travel(8)->days();
        $this->artisan('whatsapp:broadcasts')->assertExitCode(0);
        $this->assertCount($before, $this->sentMessages());
        $this->assertSame(1, WhatsAppBroadcast::query()->where('repeat_of_id', $id)->count());
    }

    public function test_the_inbox_can_be_shown_inside_the_crm_sites_only(): void
    {
        config(['app.frontend_url' => 'https://demo.example.com', 'whatsapp.embed_parents' => 'crm.example.org, not a host']);
        $this->master->forceFill(['custom_domain' => 'partner.example.net', 'status' => 'active'])->save();

        $res = $this->get('/api/whatsapp/embed')->assertOk();
        $csp = (string) $res->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('frame-ancestors https://demo.example.com https://crm.example.org', $csp);
        $this->assertStringContainsString('https://partner.example.net', $csp);
        $this->assertStringNotContainsString('not', $csp);
        $this->assertNull($res->headers->get('X-Frame-Options'));
        $this->assertStringContainsString('data-embed="1"', $res->getContent());
        $this->assertStringContainsString('data-parents="https://demo.example.com https://crm.example.org', $res->getContent());

        // Everything else in the API still refuses to be framed.
        $this->assertSame('DENY', $this->getJson('/api/whatsapp/connect')->headers->get('X-Frame-Options'));

        // One address and one login: the old WhatsApp address goes to the CRM's WhatsApp page.
        $this->get('/api/whatsapp/open')->assertRedirect('https://demo.example.com/whatsapp');
        $this->assertStringContainsString('/api/whatsapp/open', (string) file_get_contents(public_path('wa/index.html')));
    }

    public function test_managers_switch_automatic_messages_and_the_bot_and_a_switched_off_message_is_not_sent(): void
    {
        $staff = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        Sanctum::actingAs($staff, ['*']);
        $list = $this->getJson('/api/whatsapp/automations')->assertOk()->assertJsonPath('bot_on', true);
        $events = collect($list->json('data'))->pluck('event');
        $this->assertTrue($events->contains('booking_confirmed'));
        $this->assertFalse($events->contains('login_otp')); // sign-in codes always go
        $this->assertFalse($events->contains('promotion'));  // offers are broadcasts, sent by a person

        $admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        Sanctum::actingAs($admin, ['*']);
        $this->putJson('/api/whatsapp/automations', ['event' => 'booking_confirmed', 'on' => false])->assertOk()
            ->assertJsonPath('can_change', true);
        $this->putJson('/api/whatsapp/automations', ['event' => 'no_such_message', 'on' => false])->assertStatus(422);
        $this->putJson('/api/whatsapp/automations', ['bot' => false])->assertOk()->assertJsonPath('bot_on', false);

        $before = count($this->calls);
        app(\App\Domains\Notifications\Services\NotificationService::class)->send('booking_confirmed', 'whatsapp', '+91 90000 22222', ['customer_name' => 'Asha'], null);
        $this->assertCount($before, $this->calls); // switched off: nothing went to Meta
        $this->putJson('/api/whatsapp/automations', ['event' => 'booking_confirmed', 'on' => true])->assertOk();
        app(\App\Domains\Notifications\Services\NotificationService::class)->send('booking_confirmed', 'whatsapp', '+91 90000 22222', ['customer_name' => 'Asha'], null);
        $this->assertGreaterThan($before, count($this->calls)); // on again: it goes

        $agentUser = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        Sanctum::actingAs($agentUser, ['*']);
        $this->putJson('/api/whatsapp/automations', ['bot' => true])->assertForbidden();
    }

    /* ---------- helpers ---------- */

    /* ---------- contact import and safer broadcasts ---------- */

    public function test_contacts_come_from_a_file_and_only_those_who_agreed_get_offers(): void
    {
        $admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        $this->postSignedText('919876500021', 'STOP', 'wamid.IM1'); // already here and sent STOP
        $stopped = WhatsAppConversation::query()->sole();
        $this->assertNotNull($stopped->opted_out_at);

        $csv = "name,phone,type,consent,consent_source\nPriya,9876500011,traveller,yes,Website form\nRavi Travels,+91 98765 00012,agent,yes,Agent agreement\nArun,9876500013,,no,\nStopped,9876500021,traveller,yes,Old list\nBad,12345,,yes,\n";
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('contacts.csv', $csv);
        $before = count($this->sentMessages());
        Sanctum::actingAs($admin, ['*']);
        $r = $this->post('/api/whatsapp/contacts/import', ['file' => $file], ['Accept' => 'application/json'])->assertOk()->json('data');

        $this->assertSame(['rows' => 5, 'added' => 3, 'updated' => 1, 'opted_in' => 2, 'kept_opted_out' => 1, 'bad_numbers' => 1, 'bad_rows' => [6]], $r);
        $priya = WhatsAppConversation::query()->where('wa_id', '919876500011')->sole();
        $this->assertSame('Priya', $priya->profile_name);
        $this->assertSame('Import: Website form', $priya->marketing_opt_in_source);
        $this->assertSame(WhatsAppConversation::CONTACT_AGENT, WhatsAppConversation::query()->where('wa_id', '919876500012')->value('contact_type'));
        $this->assertNull(WhatsAppConversation::query()->where('wa_id', '919876500013')->value('marketing_opt_in_at'));
        $this->assertNotNull($stopped->fresh()->opted_out_at, 'a file never undoes STOP');
        $this->assertCount($before, $this->sentMessages(), 'adding contacts messages nobody');

        // Added contacts wait out of the chat list until a message goes or comes, but search finds them.
        $this->getJson('/api/whatsapp/conversations')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/whatsapp/conversations?q=Priya')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/whatsapp/broadcasts/count', ['audience' => []])->assertJsonPath('count', 2);
    }

    public function test_a_broadcast_sends_a_test_batch_waits_for_continue_and_reports_results(): void
    {
        config(['whatsapp.broadcasts.pause_microseconds' => 0]);
        $admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        foreach (['919876500031', '919876500032', '919876500033'] as $i => $n) {
            $this->postSignedText($n, 'Hi', 'wamid.TB'.$i);
        }
        WhatsAppConversation::query()->update(['marketing_opt_in_at' => now()]);
        $convs = WhatsAppConversation::query()->orderBy('id')->get();
        WhatsAppTemplateApproval::query()->create(['gateway_config_id' => $this->gateway->id, 'name' => 'promotion_v1', 'language' => 'en', 'category' => 'MARKETING', 'status' => 'approved']);
        // The third person got another offer yesterday.
        $old = WhatsAppBroadcast::query()->create(['tenant_id' => $this->master->id, 'gateway_config_id' => $this->gateway->id, 'name' => 'Old', 'template_key' => 'promotion', 'status' => 'done', 'total' => 1]);
        \App\Domains\WhatsApp\Models\WhatsAppBroadcastRecipient::query()->create(['broadcast_id' => $old->id, 'conversation_id' => $convs[2]->id, 'wa_id' => $convs[2]->wa_id, 'status' => 'sent', 'sent_at' => now()->subDay()]);

        Sanctum::actingAs($admin, ['*']);
        $id = $this->postJson('/api/whatsapp/broadcasts', ['name' => 'New year', 'template_key' => 'promotion', 'values' => ['offer_title' => 'flat 10% off', 'offer_code' => 'NY10']])->assertCreated()->json('data.id');
        $this->postJson("/api/whatsapp/broadcasts/{$id}/start", ['confirm' => true, 'test_size' => 1])->assertOk();

        $before = count($this->sentMessages());
        $this->artisan('whatsapp:broadcasts')->assertExitCode(0);
        $this->assertCount(1, array_slice($this->sentMessages(), $before), 'only the test batch');
        $b = WhatsAppBroadcast::query()->find($id);
        $this->assertSame('paused', $b->status);
        $this->assertStringContainsString('Test batch of 1 sent', $b->paused_reason);
        $this->artisan('whatsapp:broadcasts')->assertExitCode(0);
        $this->assertCount(1, array_slice($this->sentMessages(), $before), 'nothing more until Continue');

        // The test message was delivered and read, and the person replied.
        $wamid = \App\Domains\WhatsApp\Models\WhatsAppBroadcastRecipient::query()->where('broadcast_id', $id)->where('status', 'sent')->value('wa_message_id');
        WhatsAppMessage::query()->where('wa_message_id', $wamid)->update(['status' => 'read']);
        $this->postSignedText($convs[0]->wa_id, 'Tell me more', 'wamid.TBR');

        $this->postJson("/api/whatsapp/broadcasts/{$id}/resume")->assertOk()->assertJsonPath('data.status', 'sending');
        $this->artisan('whatsapp:broadcasts')->assertExitCode(0);
        $offers = array_filter(array_slice($this->sentMessages(), $before), fn ($m) => ($m['template']['name'] ?? '') === 'promotion_v1');
        $this->assertCount(2, $offers, 'the second person; the third had an offer yesterday');

        $row = collect($this->getJson('/api/whatsapp/broadcasts')->assertOk()->json('data'))->firstWhere('id', $id);
        $this->assertSame('done', $row['status']);
        $this->assertSame(2, $row['report']['sent']);
        $this->assertSame(1, $row['report']['read']);
        $this->assertSame(1, $row['report']['replied']);
        $this->assertSame(1, $row['report']['skipped']);
        $this->assertSame('Got another offer in the last 3 days', $row['report']['reasons'][0]['reason']);
    }

    public function test_offers_pause_when_metas_quality_drops_and_a_person_who_turned_off_offers_is_dropped(): void
    {
        config(['whatsapp.broadcasts.pause_microseconds' => 0]);
        $admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        $this->postSignedText('919876500041', 'Hi', 'wamid.Q1');
        $conv = WhatsAppConversation::query()->sole();
        $conv->forceFill(['marketing_opt_in_at' => now()])->save();
        WhatsAppTemplateApproval::query()->create(['gateway_config_id' => $this->gateway->id, 'name' => 'promotion_v1', 'language' => 'en', 'category' => 'MARKETING', 'status' => 'approved']);
        \Illuminate\Support\Facades\Cache::put('wa-health-'.$this->gateway->id, ['quality' => 'YELLOW', 'quality_label' => 'Medium', 'limit' => '1,000 new people a day', 'checked_at' => now()->toIso8601String()], 600);

        Sanctum::actingAs($admin, ['*']);
        $id = $this->postJson('/api/whatsapp/broadcasts', ['name' => 'Offer', 'template_key' => 'promotion', 'values' => ['offer_title' => 'x off', 'offer_code' => 'X1']])->json('data.id');
        $this->postJson("/api/whatsapp/broadcasts/{$id}/start", ['confirm' => true])->assertOk();
        $before = count($this->sentMessages());
        $this->artisan('whatsapp:broadcasts')->assertExitCode(0);
        $this->assertCount(0, array_slice($this->sentMessages(), $before));
        $this->assertSame('paused', WhatsAppBroadcast::query()->find($id)->status);
        $this->postJson("/api/whatsapp/broadcasts/{$id}/resume")->assertStatus(422);
        $this->getJson('/api/whatsapp/broadcasts')->assertJsonPath('health.quality_label', 'Medium');

        // Meta says the person turned off offers from businesses: no more offers to them.
        $out = $conv->messages()->create(['tenant_id' => $conv->tenant_id, 'direction' => 'out', 'origin' => 'cloud', 'wa_message_id' => 'wamid.OFF1', 'type' => 'template', 'status' => 'sent']);
        $this->signed($this->change('messages', ['statuses' => [['id' => 'wamid.OFF1', 'status' => 'failed', 'recipient_id' => $conv->wa_id, 'errors' => [['code' => 131050, 'title' => 'User stopped marketing messages']]]]]));
        $this->assertNotNull($conv->fresh()->opted_out_at);
        $this->assertFalse($conv->fresh()->canReceiveMarketing());
    }

    protected function postSignedText(string $from, string $body, string $id)
    {
        return $this->signed($this->change('messages', [
            'contacts' => [['profile' => ['name' => 'Guest'], 'wa_id' => $from]],
            'messages' => [['from' => $from, 'id' => $id, 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => $body]]],
        ]));
    }

    /** What was posted to Meta's /messages. */
    protected function sentMessages(): array
    {
        return $this->sentToMeta();
    }
}
