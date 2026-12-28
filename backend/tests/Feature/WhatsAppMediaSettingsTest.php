<?php

namespace Tests\Feature;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Services\BookingTicketPdf;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletNotificationService;
use App\Domains\WhatsApp\Models\WhatsAppConversation;
use App\Domains\WhatsApp\Models\WhatsAppMessage;
use App\Domains\WhatsApp\Models\WhatsAppTemplateApproval;
use App\Domains\WhatsApp\Services\Broadcasts;
use App\Domains\WhatsApp\Services\TemplateCatalogue;
use App\Models\User;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/**
 * WhatsApp CRM, third part: what the samples from other travel brands do —
 * pictures and PDFs from a chat, the ticket PDF right after the booking,
 * wallet and brochure messages, saved replies — and the Settings tab.
 */
class WhatsAppMediaSettingsTest extends WhatsAppTestCase
{
    /** @var array<int, array{0: string, 1: string, 2: array}> method, path and data of every Meta call */
    protected array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['whatsapp.embedded_signup.app_id' => '123456']);
        Http::swap(new Factory);
        Http::fake(['graph.facebook.com/*' => function (HttpRequest $r) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            $this->calls[] = [$r->method(), $path, $r->data()];

            return match (true) {
                str_ends_with($path, '/media') => Http::response(['id' => '900100']),
                str_ends_with($path, '/uploads') => Http::response(['id' => 'upload:sess-1']),
                str_contains($path, 'upload:sess-1') => Http::response(['h' => 'handle-photo']),
                str_ends_with($path, '/whatsapp_business_profile') && $r->method() === 'GET' => Http::response(['data' => [['about' => 'Travel made simple', 'websites' => ['https://fyndmytrip.com/'], 'vertical' => 'TRAVEL']]]),
                str_ends_with($path, '/whatsapp_business_profile') => Http::response(['success' => true]),
                $r->method() === 'GET' && str_ends_with($path, '/1111') => Http::response(['display_phone_number' => '+91 98405 94820', 'verified_name' => 'FyndMyTrip', 'name_status' => 'PENDING_REVIEW', 'quality_rating' => 'GREEN', 'messaging_limit_tier' => 'TIER_250', 'code_verification_status' => 'VERIFIED']),
                default => Http::response(['messages' => [['id' => 'wamid.OUT'.(++$this->sent)]]]),
            };
        }]);
        $this->instance(BookingTicketPdf::class, new class extends BookingTicketPdf
        {
            public function forBooking(Booking $booking): ?array
            {
                return ['name' => $booking->booking_code.'-eticket.pdf', 'mime' => 'application/pdf', 'data' => '%PDF-1.4 test'];
            }
        });
    }

    public function test_the_ticket_pdf_follows_the_confirmation_as_a_file_to_download(): void
    {
        // No chat in the last 24 hours: the approved template with the PDF on top.
        $booking = $this->booking($this->master, ['booking_code' => 'FMTFL26122701']);
        app(NotificationService::class)->sendForBooking('booking_confirmed', $booking);

        $sent = collect($this->sentToMeta());
        $this->assertSame(['booking_confirmed_v1', 'document_ready_v1'], $sent->pluck('template.name')->filter()->values()->all());
        $header = collect($sent->last()['template']['components'])->firstWhere('type', 'header')['parameters'][0];
        $this->assertSame(['type' => 'document', 'document' => ['id' => '900100', 'filename' => 'FMTFL26122701-eticket.pdf']], $header);
        $body = collect($sent->last()['template']['components'])->firstWhere('type', 'body')['parameters'];
        $this->assertSame('e-ticket', $body[1]['text']);
        $msg = WhatsAppMessage::query()->where('event', 'document_ready')->sole();
        $this->assertSame('900100', $msg->media_id);
        $this->assertSame($booking->id, $msg->booking_id);

        // Inside the window it is a plain document; switched off in Automations, nothing.
        WhatsAppConversation::query()->sole()->forceFill(['last_inbound_at' => now()])->save();
        app(NotificationService::class)->sendForBooking('booking_confirmed', $booking);
        $this->assertSame('document', collect($this->sentToMeta())->last()['type']);

        $admin = $this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN);
        Sanctum::actingAs($admin, ['*']);
        $this->putJson('/api/whatsapp/automations', ['event' => 'document_ready', 'on' => false])->assertOk();
        $before = count($this->sentToMeta());
        app(NotificationService::class)->sendForBooking('booking_confirmed', $booking);
        $this->assertCount($before + 1, $this->sentToMeta(), 'only the confirmation, no PDF');

        // What Meta approves: a PDF header with a sample.
        $payload = app(TemplateCatalogue::class)->metaPayload('document_ready', 'https://fyndmytrip.com', 'FyndMyTrip', 'h-1');
        $this->assertSame(['type' => 'HEADER', 'format' => 'DOCUMENT', 'example' => ['header_handle' => ['h-1']]], $payload['components'][0]);
        $this->assertFileExists(public_path((string) config('whatsapp.document_example')));
    }

    public function test_agents_send_pictures_and_pdfs_inside_the_window_and_pick_saved_replies(): void
    {
        $this->webhook([$this->text('Hi, please send the hotel photos', 'wamid.IN1')]);
        $conv = WhatsAppConversation::query()->sole();
        $staff = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        Sanctum::actingAs($staff, ['*']);

        $this->post("/api/whatsapp/conversations/{$conv->id}/attachments", ['file' => UploadedFile::fake()->image('pool.png', 600, 400), 'caption' => 'The pool'], ['Accept' => 'application/json'])->assertCreated();
        $img = collect($this->sentToMeta())->last();
        $this->assertSame('image', $img['type']);
        $this->assertSame(['id' => '900100', 'caption' => 'The pool'], $img['image']);

        $pdf = UploadedFile::fake()->createWithContent('itinerary.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        $this->post("/api/whatsapp/conversations/{$conv->id}/attachments", ['file' => $pdf], ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame('itinerary.pdf', collect($this->sentToMeta())->last()['document']['filename']);

        $this->post("/api/whatsapp/conversations/{$conv->id}/attachments", ['file' => UploadedFile::fake()->createWithContent('x.html', '<script>alert(1)</script>')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->assertSame(['image', 'document'], WhatsAppMessage::query()->where('event', 'agent_file')->orderBy('id')->pluck('type')->all());

        $conv->forceFill(['last_inbound_at' => now()->subHours(25)])->save();
        $this->post("/api/whatsapp/conversations/{$conv->id}/attachments", ['file' => UploadedFile::fake()->image('late.png', 100, 100)], ['Accept' => 'application/json'])->assertStatus(422);

        // Saved replies: defaults for everyone, only a manager changes them.
        $this->getJson('/api/whatsapp/quick-replies')->assertOk()->assertJsonPath('data.0.title', 'Greeting')->assertJsonPath('can_manage', false);
        $this->putJson('/api/whatsapp/quick-replies', ['replies' => [['title' => 'Hi', 'text' => 'Hello!']]])->assertForbidden();
        Sanctum::actingAs($this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN), ['*']);
        $this->putJson('/api/whatsapp/quick-replies', ['replies' => [['title' => 'Hi', 'text' => 'Hello!']]])->assertOk();
        $this->getJson('/api/whatsapp/quick-replies')->assertJsonPath('data', [['title' => 'Hi', 'text' => 'Hello!']]);
    }

    public function test_money_added_to_a_wallet_goes_on_whatsapp_with_the_new_balance(): void
    {
        $user = $this->createUserForTenant($this->master, User::ROLE_CUSTOMER);
        $user->forceFill(['phone' => '+91 98765 43210'])->save();
        $wallet = \App\Domains\Wallet\Models\Wallet::query()->create(['tenant_id' => $this->master->id, 'owner_type' => \App\Domains\Wallet\Models\Wallet::OWNER_USER, 'owner_id' => $user->id, 'balance' => '0', 'currency' => 'INR']);
        $entry = new WalletLedgerEntry(['wallet_id' => $wallet->id, 'entry_type' => WalletLedgerEntry::CREDIT, 'amount' => '500.00', 'running_balance' => '1250.00', 'reference_type' => 'refund']);
        $entry->setRelation('wallet', $wallet);
        app(WalletNotificationService::class)->notifyLedgerEntry($entry);

        $sent = collect($this->sentToMeta())->last();
        $this->assertSame('wallet_credited_v1', $sent['template']['name']);
        $body = collect($sent['template']['components'])->firstWhere('type', 'body')['parameters'];
        $this->assertSame(['INR 500.00', 'refund', 'INR 1,250.00'], [$body[1]['text'], $body[3]['text'], $body[4]['text']]);
        $this->assertSame('wallet', collect($sent['template']['components'])->firstWhere('type', 'button')['parameters'][0]['text']);
    }

    public function test_a_brochure_offer_carries_its_pdf_to_download(): void
    {
        Storage::fake('public');
        config(['app.url' => 'https://api-demo.example.com', 'app.frontend_url' => 'https://demo.example.com', 'whatsapp.broadcasts.pause_microseconds' => 0]);
        $this->webhook([$this->text('Hi', 'wamid.IN1')]);
        WhatsAppConversation::query()->sole()->forceFill(['marketing_opt_in_at' => now()])->save();
        Sanctum::actingAs($this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN), ['*']);

        $pdf = UploadedFile::fake()->createWithContent('dubai.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        $url = $this->post('/api/whatsapp/broadcasts/brochure', ['file' => $pdf], ['Accept' => 'application/json'])->assertCreated()->json('url');
        $this->assertStringStartsWith(Broadcasts::brochureBase(), $url);
        $this->post('/api/whatsapp/broadcasts/brochure', ['file' => UploadedFile::fake()->image('x.png')], ['Accept' => 'application/json'])->assertStatus(422);

        $values = ['brochure_title' => 'Dubai holidays', 'offer_details' => 'Packages from INR 45,000.', 'offer_url' => 'https://demo.example.com/holidays'];
        $this->postJson('/api/whatsapp/broadcasts', ['name' => 'Bad', 'template_key' => 'offer_brochure', 'values' => $values + ['brochure_url' => 'https://elsewhere.example.org/a.pdf']])->assertStatus(422);
        $id = $this->postJson('/api/whatsapp/broadcasts', ['name' => 'Dubai', 'template_key' => 'offer_brochure', 'values' => $values + ['brochure_url' => $url]])->assertCreated()->json('data.id');
        WhatsAppTemplateApproval::query()->create(['gateway_config_id' => $this->gateway->id, 'name' => 'offer_brochure_v1', 'language' => 'en', 'category' => 'MARKETING', 'status' => 'approved']);
        $this->postJson("/api/whatsapp/broadcasts/{$id}/start", ['confirm' => true])->assertOk();
        $this->artisan('whatsapp:broadcasts')->assertExitCode(0);

        $header = collect(collect($this->sentToMeta())->last()['template']['components'])->firstWhere('type', 'header')['parameters'][0];
        $this->assertSame(['type' => 'document', 'document' => ['link' => $url, 'filename' => 'dubai-holidays.pdf']], $header);
    }

    public function test_settings_show_the_numbers_setup_and_edit_its_whatsapp_profile_without_showing_keys(): void
    {
        $staff = $this->createUserForTenant($this->master, User::ROLE_STAFF);
        Sanctum::actingAs($staff, ['*']);
        $this->getJson('/api/whatsapp/settings')->assertForbidden();

        Sanctum::actingAs($this->createUserForTenant($this->master, User::ROLE_SUPER_ADMIN), ['*']);
        $res = $this->getJson('/api/whatsapp/settings')->assertOk();
        $res->assertJsonPath('setup.phone_number_id', '1111')->assertJsonPath('setup.waba_id', '2222')
            ->assertJsonPath('setup.access_token_saved', true)->assertJsonPath('status.name_status', 'PENDING_REVIEW')
            ->assertJsonPath('status.quality_rating', 'GREEN')->assertJsonPath('profile.about', 'Travel made simple');
        $this->assertStringNotContainsString('EAAG-token', $res->getContent());
        $this->assertStringNotContainsString(self::SECRET, $res->getContent());

        $this->putJson('/api/whatsapp/settings/profile', ['gateway_config_id' => $this->gateway->id, 'description' => 'Flights, hotels and holidays.', 'websites' => ['https://fyndmytrip.com/', 'https://fyndmytrip.com/'], 'vertical' => 'TRAVEL'])->assertOk();
        $posted = collect($this->calls)->last(fn ($c) => $c[0] === 'POST' && str_ends_with($c[1], '/whatsapp_business_profile'))[2];
        $this->assertSame(['https://fyndmytrip.com/'], $posted['websites']);
        $this->assertSame('TRAVEL', $posted['vertical']);
        $this->putJson('/api/whatsapp/settings/profile', ['gateway_config_id' => $this->gateway->id, 'websites' => ['javascript:alert(1)']])->assertStatus(422);

        $this->post('/api/whatsapp/settings/photo', ['gateway_config_id' => $this->gateway->id, 'file' => UploadedFile::fake()->image('logo.png', 880, 160)], ['Accept' => 'application/json'])->assertOk();
        $posted = collect($this->calls)->last(fn ($c) => $c[0] === 'POST' && str_ends_with($c[1], '/whatsapp_business_profile'))[2];
        $this->assertSame('handle-photo', $posted['profile_picture_handle']);

        $this->putJson('/api/whatsapp/settings', ['call_number' => '98405'])->assertStatus(422);
        $this->putJson('/api/whatsapp/settings', ['call_number' => '+919840594820'])->assertOk()->assertJsonPath('call_number', '+919840594820');
        $this->assertSame('+919840594820', TemplateCatalogue::callNumber());
    }
}
