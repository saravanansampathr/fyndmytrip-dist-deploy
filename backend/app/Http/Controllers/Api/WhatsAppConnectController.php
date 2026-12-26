<?php

namespace App\Http\Controllers\Api;

use App\Domains\WhatsApp\Models\WhatsAppConnection;
use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\WhatsApp\Services\NumberConnector;
use App\Http\Controllers\Concerns\WhatsAppAccess;
use App\Http\Controllers\Controller;
use App\Support\Security\SecurityEvents;
use Illuminate\Http\Request;
use Throwable;

/**
 * "Connect WhatsApp" (inbox → Number): Meta's Embedded Signup window runs in
 * the browser; this finishes it on the server with the 30-second code.
 * Only a manager connects a number, and only for their own business.
 */
class WhatsAppConnectController extends Controller
{
    use WhatsAppAccess;

    /** Public ids the signup window needs, and the numbers already connected. */
    public function show(Request $request)
    {
        $user = $this->waManager($request);
        $tenantId = $this->waTenantId($user);

        return response()->json([
            'app_id' => (string) config('whatsapp.embedded_signup.app_id'),
            'config_id' => (string) config('whatsapp.embedded_signup.config_id'),
            'graph_version' => (string) config('whatsapp.graph_version'),
            'es_version' => (string) config('whatsapp.embedded_signup.version'),
            'es_feature' => (string) config('whatsapp.embedded_signup.feature_type'),
            'ready' => config('whatsapp.embedded_signup.app_id') && config('whatsapp.embedded_signup.config_id') && config('whatsapp.app_secret'),
            'connections' => WhatsAppConnection::query()->where('tenant_id', $tenantId)->orderByDesc('id')->get()->map(fn ($c) => $this->row($c))->values(),
        ]);
    }

    public function store(Request $request, NumberConnector $connector)
    {
        $user = $this->waManager($request);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:1024'],
            'waba_id' => ['required', 'string', 'regex:/^\d{3,32}$/'],
            'phone_number_id' => ['nullable', 'string', 'regex:/^\d{3,32}$/'],
            'coexistence' => ['required', 'boolean'], // the number stays on the WhatsApp Business app
        ]);

        try {
            $out = $connector->connect($user, $this->waTenantId($user), $data['code'], $data['waba_id'], $data['phone_number_id'] ?? null, (bool) $data['coexistence']);
        } catch (Throwable $e) {
            SecurityEvents::record('whatsapp_connect_failed', ['user' => $user->id]);

            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => $data['coexistence']
                ? 'Connected. Your contacts and the last 6 months of chats are being copied; this can take a while.'
                : 'Connected. New messages to this number now come to the inbox.',
            'warnings' => $out['warnings'],
            'connection' => $this->row($out['connection']),
        ], 201);
    }

    /**
     * Link a number added in WhatsApp Manager with a permanent key (system user
     * token) and, optionally, its 6-digit PIN. Neither is logged or sent back.
     */
    public function storeKey(Request $request, NumberConnector $connector)
    {
        $user = $this->waManager($request);
        $data = $request->validate([
            'access_token' => ['required', 'string', 'min:20', 'max:1024', 'regex:/^[A-Za-z0-9_\-|.]+$/'],
            'waba_id' => ['required', 'string', 'regex:/^\d{3,32}$/'],
            'phone_number_id' => ['nullable', 'string', 'regex:/^\d{3,32}$/'],
            'pin' => ['nullable', 'string', 'regex:/^\d{6}$/'],
        ]);

        try {
            $out = $connector->linkWithKey($user, $this->waTenantId($user), $data['access_token'], $data['waba_id'], $data['phone_number_id'] ?? null, $data['pin'] ?? null);
        } catch (Throwable $e) {
            SecurityEvents::record('whatsapp_connect_failed', ['user' => $user->id, 'via' => 'key']);

            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => empty($data['pin'])
                ? 'Linked. Add the PIN and link again if Meta still shows the number as pending.'
                : 'Linked and registered. New messages to this number now come to the inbox.',
            'warnings' => $out['warnings'],
            'connection' => $this->row($out['connection']),
        ], 201);
    }

    /** Ask Meta again for the app's contacts or history if the first request failed (allowed within 24 hours). */
    public function sync(Request $request, int $connection, NumberConnector $connector)
    {
        $user = $this->waManager($request);
        $conn = WhatsAppConnection::query()->where('tenant_id', $this->waTenantId($user))->whereKey($connection)->firstOrFail();
        abort_unless($conn->coexistence, 422, 'Only a number that stays on the WhatsApp Business app has history to copy.');
        $gateway = NotificationGatewayConfig::query()->findOrFail($conn->gateway_config_id);

        return response()->json(['warnings' => $connector->startAppSync($gateway, $conn), 'connection' => $this->row($conn->fresh())]);
    }

    protected function row(WhatsAppConnection $c): array
    {
        return [
            'id' => $c->id,
            'display_phone_number' => $c->display_phone_number,
            'coexistence' => $c->coexistence,
            'status' => $c->status,
            'connected_at' => $c->connected_at?->toIso8601String(),
            'history' => [
                'requested' => (bool) $c->history_sync_request_id,
                'progress' => $c->history_progress,
                'done_at' => $c->history_done_at?->toIso8601String(),
                'error' => $c->history_error,
                'messages' => $c->messages_imported,
            ],
            'contacts' => ['requested' => (bool) $c->contacts_sync_request_id, 'imported' => $c->contacts_imported],
        ];
    }
}
