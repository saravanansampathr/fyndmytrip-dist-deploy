<?php

namespace App\Domains\WhatsApp\Services;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Payments\Services\PartnerGatewaySettings;
use App\Domains\Tenancy\Models\Tenant;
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
 * Embedded Signup needs no registration call: a number on the WhatsApp Business
 * app is already registered, and a new number finishes registration inside
 * Meta's window. A number linked with a permanent key is registered with its PIN.
 */
class NumberConnector
{
    public function __construct(protected MetaCloudClient $meta)
    {
    }

    /** @return array{connection: WhatsAppConnection, gateway: NotificationGatewayConfig, warnings: array<int, string>} */
    public function connect(User $by, ?int $tenantId, string $code, string $wabaId, ?string $phoneNumberId, bool $coexistence): array
    {
        if (preg_replace('/\D/', '', $wabaId) === '') {
            throw new RuntimeException('Meta did not send the WhatsApp Business Account. Please try Connect again.');
        }

        return $this->link($by, $tenantId, $this->meta->exchangeCode($code), $wabaId, $phoneNumberId, $coexistence);
    }

    /**
     * Links a number with a permanent key (a Meta system user's token) that the
     * business made for its own WhatsApp account, for numbers added in
     * WhatsApp Manager instead of through Embedded Signup. With the number's
     * 6-digit PIN it also finishes registration, so the number can send.
     *
     * @return array{connection: WhatsAppConnection, gateway: NotificationGatewayConfig, warnings: array<int, string>}
     */
    public function linkWithKey(User $by, ?int $tenantId, string $token, string $wabaId, ?string $phoneNumberId, ?string $pin): array
    {
        if (preg_replace('/\D/', '', $wabaId) === '') {
            throw new RuntimeException('Enter the WhatsApp account id from WhatsApp Manager.');
        }
        $out = $this->link($by, $tenantId, $token, $wabaId, $phoneNumberId, false);
        if ($pin !== null && $pin !== '') {
            $this->meta->registerNumber($out['connection']->phone_number_id, $token, $pin);
        }

        return $out;
    }

    /** @return array{connection: WhatsAppConnection, gateway: NotificationGatewayConfig, warnings: array<int, string>} */
    protected function link(User $by, ?int $tenantId, string $token, string $wabaId, ?string $phoneNumberId, bool $coexistence): array
    {
        $wabaId = preg_replace('/\D/', '', $wabaId);
        $phoneNumberId = $phoneNumberId !== null && $phoneNumberId !== '' ? preg_replace('/\D/', '', $phoneNumberId) : null;

        $numbers = $this->meta->phoneNumbers($wabaId, $token);
        $number = collect($numbers)->first(fn ($n) => $phoneNumberId ? (string) ($n['id'] ?? '') === $phoneNumberId : true);
        if (! $number || empty($number['id'])) {
            throw new RuntimeException('That WhatsApp number is not in the business account you shared with us. Please check the ids and try again.');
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
        $this->meta->pointNumberWebhook($phoneNumberId, $token);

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

            // A tenant's own number sends its travellers' booking messages from then on.
            if ($tenantId !== null && ($tenant = Tenant::query()->lockForUpdate()->find($tenantId)) && $tenant->type !== Tenant::TYPE_MASTER) {
                $tenant->config = $tenant->withMergedConfig(['gateways' => ['whatsapp' => ['mode' => PartnerGatewaySettings::MODE_OWN]]]);
                $tenant->save();
            }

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
