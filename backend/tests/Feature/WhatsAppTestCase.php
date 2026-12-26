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
 * Shared set-up for the WhatsApp CRM tests: a platform Meta number, a faked
 * Meta API, and helpers to post signed webhooks.
 */
abstract class WhatsAppTestCase extends TestCase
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
}
