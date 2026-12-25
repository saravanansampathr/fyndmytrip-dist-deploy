<?php

namespace App\Domains\WhatsApp\Services;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\WhatsApp\Models\WhatsAppConnection;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * "Connect WhatsApp" in the inbox: finishes Meta's Embedded Signup for a
 * business (FyndMyTrip itself or a white-label partner).
 *
 *  1. swap the 30-second code from Meta's window for the business's token;
 *  2. check the number really is in the business account Meta just shared;
 *  3. save it as the business's WhatsApp number (Notification gateway,
 *     provider meta_cloud) and send its webhooks to us;
 *  4. for a number that stays on the WhatsApp Business app, ask Meta for the
 *     app's contacts and last 6 months of chats (allowed once, within 24 hours).
 *
 * No number registration call: a number on the WhatsApp Business app is already
 * registered, and a new number finishes registration inside Meta's window.
 */
class NumberConnector
{
    public function __construct(protected MetaCloudClient $meta)
    {
    }

    /** @return array{connection: WhatsAppConnection, gateway: NotificationGatewayConfig, warnings: array<int, string>} */
    public function connect(User $by, ?int $tenantId, string $code, string $wabaId, ?string $phoneNumberId, bool $coexistence): array
    {
        $wabaId = preg_replace('/\D/', '', $wabaId);
        $phoneNumberId = $phoneNumberId !== null ? preg_replace('/\D/', '', $phoneNumberId) : null;
        if ($wabaId === '') {
            throw new RuntimeException('Meta did not send the WhatsApp Business Account. Please try Connect again.');
        }

        $token = $this->meta->exchangeCode($code);
        $numbers = $this->meta->phoneNumbers($wabaId, $token);
        $number = collect($numbers)->first(fn ($n) => $phoneNumberId ? (string) ($n['id'] ?? '') === $phoneNumberId : true);
        if (! $number || empty($number['id'])) {
            throw new RuntimeException('That WhatsApp number is not in the business account you shared with us. Please try Connect again and pick the number.');
        }
        $phoneNumberId = (string) $number['id'];

        $taken = WhatsAppConnection::query()->where('phone_number_id', $phoneNumberId)
            ->where('status', WhatsAppConnection::STATUS_CONNECTED)
            ->where(fn ($q) => $tenantId === null
                ? $q->whereNotNull('tenant_id')
                : $q->whereNull('tenant_id')->orWhere('tenant_id', '!=', $tenantId))
            ->exists();
        if ($taken) {
            throw new RuntimeException('This number is already connected to another business on this platform.');
        }

        $this->meta->subscribeApp($wabaId, $token);

        [$gateway, $connection] = DB::transaction(function () use ($tenantId, $wabaId, $phoneNumberId, $token, $number, $coexistence, $by) {
            $gateway = NotificationGatewayConfig::query()
                ->where('channel', NotificationGatewayConfig::CHANNEL_WHATSAPP)
                ->where('tenant_id', $tenantId)->first() ?? new NotificationGatewayConfig(['tenant_id' => $tenantId, 'channel' => NotificationGatewayConfig::CHANNEL_WHATSAPP]);
            $gateway->fill([
                'provider' => MetaCloudClient::PROVIDER,
                'sender_id' => $phoneNumberId,
                'credentials_encrypted' => [
                    'phone_number_id' => $phoneNumberId,
                    'waba_id' => $wabaId,
                    'access_token' => $token,
                    // The platform app's secret and verify token stay in .env (one Meta app for every business).
                    'app_secret' => '',
                    'verify_token' => '',
                ],
                'is_active' => true,
                'verified_at' => now(),
            ])->save();

            $connection = WhatsAppConnection::query()->updateOrCreate(['gateway_config_id' => $gateway->id], [
                'tenant_id' => $tenantId,
                'waba_id' => $wabaId,
                'phone_number_id' => $phoneNumberId,
                'display_phone_number' => substr((string) ($number['display_phone_number'] ?? ''), 0, 32) ?: null,
                'coexistence' => $coexistence,
                'status' => WhatsAppConnection::STATUS_CONNECTED,
                'connected_by_user_id' => $by->id,
                'connected_at' => now(),
            ]);

            return [$gateway, $connection];
        });

        $warnings = $coexistence ? $this->startAppSync($gateway, $connection) : [];

        return ['connection' => $connection->fresh(), 'gateway' => $gateway, 'warnings' => $warnings];
    }

    /** @return array<int, string> what could not be started */
    public function startAppSync(NotificationGatewayConfig $gateway, WhatsAppConnection $connection): array
    {
        $warnings = [];
        foreach (['smb_app_state_sync' => 'contacts_sync_request_id', 'history' => 'history_sync_request_id'] as $type => $column) {
            if ($connection->{$column}) {
                continue; // Meta allows each sync once
            }
            try {
                $connection->forceFill([$column => substr($this->meta->requestAppSync($gateway, $type), 0, 64) ?: 'requested'])->save();
            } catch (Throwable $e) {
                Log::warning("WhatsApp {$type} sync for number {$connection->phone_number_id} not started: ".$e->getMessage());
                $warnings[] = ($type === 'history' ? 'Chat history' : 'Contacts').' could not be copied yet: '.$e->getMessage();
            }
        }

        return $warnings;
    }
}
