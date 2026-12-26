<?php

namespace App\Domains\WhatsApp\Services;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\WhatsApp\Models\WhatsAppConversation;
use App\Domains\WhatsApp\Models\WhatsAppMessage;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Conversations and messages: finding the business number, keeping every
 * message in and out, and sending free text inside the 24-hour window.
 */
class Conversations
{
    public function __construct(protected MetaCloudClient $meta)
    {
    }

    /** Active Meta Cloud numbers. A handful of rows, so keys are compared after decrypting. */
    public function metaGateways(): \Illuminate\Support\Collection
    {
        return NotificationGatewayConfig::query()
            ->where('channel', NotificationGatewayConfig::CHANNEL_WHATSAPP)
            ->where('provider', MetaCloudClient::PROVIDER)
            ->where('is_active', true)->get();
    }

    public function gatewayForPhoneNumberId(string $phoneNumberId): ?NotificationGatewayConfig
    {
        if ($phoneNumberId === '') {
            return null;
        }

        return $this->metaGateways()->first(fn ($g) => hash_equals((string) MetaCloudClient::creds($g)['phone_number_id'], $phoneNumberId));
    }

    /** The tenant a business number belongs to (the platform's own number: the master tenant). */
    public static function tenantIdFor(?NotificationGatewayConfig $gateway): ?int
    {
        return $gateway?->tenant_id ?? Tenant::query()->where('type', Tenant::TYPE_MASTER)->value('id');
    }

    public function conversation(?NotificationGatewayConfig $gateway, string $waId, ?int $tenantId = null): WhatsAppConversation
    {
        $tenantId ??= self::tenantIdFor($gateway);
        $waId = PhoneNumber::digits($waId);
        $attrs = ['tenant_id' => $tenantId, 'wa_id' => $waId];

        try {
            $conv = WhatsAppConversation::query()->firstOrCreate($attrs, [
                'gateway_config_id' => $gateway?->id,
                'status' => WhatsAppConversation::STATUS_OPEN,
                'bot_active' => true,
                'user_id' => $this->userIdFor($waId, $tenantId),
            ]);
        } catch (QueryException) {
            // Two webhooks for the same new number at once.
            $conv = WhatsAppConversation::query()->where($attrs)->firstOrFail();
        }
        if ($gateway && $conv->gateway_config_id !== $gateway->id) {
            $conv->forceFill(['gateway_config_id' => $gateway->id])->save();
        }

        return $conv;
    }

    /** An account with this mobile number in the same tenant, if exactly one has it. */
    protected function userIdFor(string $waId, ?int $tenantId): ?int
    {
        $tail = PhoneNumber::tail($waId);
        if (strlen($tail) < 10) {
            return null;
        }
        $ids = User::query()->whereRaw(PhoneNumber::digitsSql('phone').' like ?', ['%'.$tail])
            ->when($tenantId, fn ($q) => $q->where('tenant_id', $tenantId))
            ->limit(5)->get(['id', 'phone'])
            ->filter(fn ($u) => PhoneNumber::same($u->phone, $waId))->pluck('id');

        return $ids->count() === 1 ? $ids->first() : null;
    }

    public function recordOutbound(WhatsAppConversation $conv, array $attrs): WhatsAppMessage
    {
        $msg = $conv->messages()->create($attrs + [
            'tenant_id' => $conv->tenant_id,
            'direction' => WhatsAppMessage::OUT,
            'status' => 'sent',
            'status_at' => now(),
        ]);
        $conv->forceFill([
            'last_message_at' => now(),
            'last_message_preview' => Str::limit((string) ($attrs['body'] ?? $attrs['template_name'] ?? ''), 150),
        ])->save();

        return $msg;
    }

    /**
     * A booking message that NotificationService sent on WhatsApp (any
     * provider), so the inbox shows the whole history. Never throws.
     */
    public function recordNotification(?NotificationGatewayConfig $gateway, string $to, string $event, string $body, ?string $templateName, ?string $messageId, ?int $bookingId): void
    {
        try {
            $conv = $this->conversation($gateway, $to);
            if ($messageId && WhatsAppMessage::query()->where('wa_message_id', $messageId)->exists()) {
                return;
            }
            $this->recordOutbound($conv, [
                'wa_message_id' => $messageId,
                'type' => 'template',
                'body' => $body,
                'template_name' => $templateName,
                'event' => $event,
                'booking_id' => $bookingId,
            ]);
            if ($bookingId && ! $conv->booking_id) {
                $conv->forceFill(['booking_id' => $bookingId])->save();
            }
        } catch (Throwable $e) {
            Log::warning('WhatsApp history for '.$event.' not saved: '.$e->getMessage());
        }
    }

    /** Free text from an agent or the bot. Refused outside the 24-hour window. */
    public function sendText(WhatsAppConversation $conv, string $text, string $event, ?int $userId = null): WhatsAppMessage
    {
        $gateway = $this->gatewayOf($conv);
        if (! $conv->windowOpen()) {
            throw new RuntimeException('The customer last wrote more than 24 hours ago. WhatsApp only allows an approved template now: use "Send follow-up template".');
        }
        $id = $this->meta->sendText($gateway, $conv->wa_id, $text);

        return $this->recordOutbound($conv, ['wa_message_id' => $id, 'type' => 'text', 'body' => $text, 'event' => $event, 'sent_by_user_id' => $userId]);
    }

    /** @param array<string, string> $buttons id => title */
    public function sendButtons(WhatsAppConversation $conv, string $text, array $buttons, string $event): WhatsAppMessage
    {
        $id = $this->meta->sendButtons($this->gatewayOf($conv), $conv->wa_id, $text, $buttons);

        return $this->recordOutbound($conv, ['wa_message_id' => $id, 'type' => 'interactive', 'body' => $text."\n[".implode('] [', $buttons).']', 'event' => $event]);
    }

    /** @param array<string, array{0: string, 1?: string}> $rows */
    public function sendList(WhatsAppConversation $conv, string $text, string $button, array $rows, string $event): WhatsAppMessage
    {
        $id = $this->meta->sendList($this->gatewayOf($conv), $conv->wa_id, $text, $button, $rows);

        return $this->recordOutbound($conv, ['wa_message_id' => $id, 'type' => 'interactive', 'body' => $text."\n".implode("\n", array_map(fn ($r) => '• '.$r[0], $rows)), 'event' => $event]);
    }

    /** A file (ticket PDF) inside the 24-hour window. */
    public function sendDocument(WhatsAppConversation $conv, string $data, string $mime, string $filename, string $caption, string $event, ?int $bookingId = null, ?int $userId = null): WhatsAppMessage
    {
        $gateway = $this->gatewayOf($conv);
        if (! $conv->windowOpen()) {
            throw new RuntimeException('The customer last wrote more than 24 hours ago, so a file cannot be sent now.');
        }
        $mediaId = $this->meta->uploadMedia($gateway, $data, $mime, $filename);
        $id = $this->meta->sendDocument($gateway, $conv->wa_id, $mediaId, $filename, $caption);

        return $this->recordOutbound($conv, ['wa_message_id' => $id, 'type' => 'document', 'body' => '['.$filename.'] '.$caption, 'media_id' => $mediaId, 'media_mime' => $mime, 'event' => $event, 'booking_id' => $bookingId, 'sent_by_user_id' => $userId]);
    }

    /** A picture from an agent, inside the 24-hour window. */
    public function sendImage(WhatsAppConversation $conv, string $data, string $mime, string $filename, string $caption, string $event, ?int $userId = null): WhatsAppMessage
    {
        $gateway = $this->gatewayOf($conv);
        if (! $conv->windowOpen()) {
            throw new RuntimeException('The customer last wrote more than 24 hours ago, so a picture cannot be sent now. Send the follow-up template first.');
        }
        $mediaId = $this->meta->uploadMedia($gateway, $data, $mime, $filename);
        $id = $this->meta->sendImage($gateway, $conv->wa_id, $mediaId, $caption);

        return $this->recordOutbound($conv, ['wa_message_id' => $id, 'type' => 'image', 'body' => $caption, 'media_id' => $mediaId, 'media_mime' => $mime, 'event' => $event, 'sent_by_user_id' => $userId]);
    }

    public function gatewayOf(WhatsAppConversation $conv): NotificationGatewayConfig
    {
        $gateway = $conv->gateway_config_id ? NotificationGatewayConfig::query()->find($conv->gateway_config_id) : null;
        if (! $gateway || $gateway->provider !== MetaCloudClient::PROVIDER || ! $gateway->is_active) {
            throw new RuntimeException('This chat\'s WhatsApp number is not connected through the Meta WhatsApp Cloud API, so replies cannot be sent from here.');
        }

        return $gateway;
    }
}
