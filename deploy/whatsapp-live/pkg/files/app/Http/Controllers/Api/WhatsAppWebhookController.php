<?php

namespace App\Http\Controllers\Api;

use App\Domains\WhatsApp\Services\AppSyncHandler;
use App\Domains\WhatsApp\Services\Conversations;
use App\Domains\WhatsApp\Services\InboundHandler;
use App\Domains\WhatsApp\Services\MetaCloudClient;
use App\Http\Controllers\Controller;
use App\Support\Security\SecurityEvents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Meta's WhatsApp webhook: https://wa.fyndmytrip.com/api/whatsapp/webhook
 * (any API host works; the path is what Meta is given).
 *
 * GET  Meta's one-time check when the webhook is saved (verify token).
 * POST customer messages and delivery updates. Nothing in a POST is used
 *      until its X-Hub-Signature-256 matches the business number's app
 *      secret, so nobody else can post fake messages or ticks.
 */
class WhatsAppWebhookController extends Controller
{
    // History chunks from the WhatsApp Business app can be large.
    public const MAX_BYTES = 5_000_000;

    /** messages: live chats; the rest come from a number that also stays on the WhatsApp Business app. */
    public const FIELDS = ['messages', 'history', 'smb_app_state_sync', 'smb_message_echoes', 'account_update'];

    public function verify(Request $request, Conversations $conversations)
    {
        $token = (string) $request->query('hub_verify_token', $request->query('hub.verify_token', ''));
        $challenge = (string) $request->query('hub_challenge', $request->query('hub.challenge', ''));
        $mode = (string) $request->query('hub_mode', $request->query('hub.mode', ''));

        $tokens = $conversations->metaGateways()->map(fn ($g) => (string) (MetaCloudClient::creds($g)['verify_token'] ?? ''))->push((string) config('whatsapp.verify_token'))->filter(fn ($t) => strlen($t) >= 16);
        $ok = $mode === 'subscribe' && $token !== '' && $tokens->contains(fn ($t) => hash_equals($t, $token));

        if (! $ok || ! preg_match('/^[A-Za-z0-9_\-]{1,200}$/', $challenge)) {
            SecurityEvents::record('whatsapp_webhook_verify_failed', ['ip' => $request->ip()]);

            return response('Forbidden', 403);
        }

        return response($challenge, 200)->header('Content-Type', 'text/plain');
    }

    public function receive(Request $request, Conversations $conversations, InboundHandler $handler, AppSyncHandler $sync)
    {
        $raw = $request->getContent();
        if (strlen($raw) > self::MAX_BYTES) {
            return response()->json(['ok' => false], 413);
        }
        $payload = json_decode($raw, true);
        if (! is_array($payload) || ($payload['object'] ?? null) !== 'whatsapp_business_account') {
            return response()->json(['ok' => true]); // not ours; Meta only needs a 200
        }

        $signature = (string) $request->header('X-Hub-Signature-256', '');
        $after = [];
        $verified = false;

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $field = (string) ($change['field'] ?? '');
                if (! in_array($field, self::FIELDS, true) || ! is_array($change['value'] ?? null)) {
                    continue;
                }

                // account_update names the business account, not a number: the platform app's secret checks it.
                if ($field === 'account_update') {
                    if (! MetaCloudClient::verifySignature($raw, $signature, (string) config('whatsapp.app_secret'))) {
                        SecurityEvents::record('whatsapp_webhook_bad_signature', ['ip' => $request->ip(), 'field' => $field]);

                        return response()->json(['ok' => false], 403);
                    }
                    $verified = true;
                    $sync->accountUpdate($change['value']);

                    continue;
                }

                $phoneNumberId = (string) ($change['value']['metadata']['phone_number_id'] ?? '');
                $gateway = $conversations->gatewayForPhoneNumberId($phoneNumberId);
                if (! $gateway) {
                    Log::info('WhatsApp webhook for a number that is not connected here: '.substr(preg_replace('/\D/', '', $phoneNumberId), 0, 20));

                    continue;
                }
                $secret = (string) (MetaCloudClient::creds($gateway)['app_secret'] ?? '') ?: (string) config('whatsapp.app_secret');
                if (! MetaCloudClient::verifySignature($raw, $signature, $secret)) {
                    SecurityEvents::record('whatsapp_webhook_bad_signature', ['ip' => $request->ip(), 'gateway' => $gateway->id]);

                    return response()->json(['ok' => false], 403);
                }
                $verified = true;
                try {
                    if ($field === 'messages') {
                        $after = array_merge($after, $handler->handle($gateway, $change['value']));
                    } else {
                        $sync->handle($gateway, $field, $change['value']);
                    }
                } catch (Throwable $e) {
                    Log::error("WhatsApp webhook {$field} change failed: ".$e->getMessage());
                }
            }
        }

        // Bot replies call Meta, so they run after Meta has its 200.
        if ($verified && $after) {
            $run = function () use ($after) {
                foreach ($after as $job) {
                    $job();
                }
            };
            app()->runningInConsole() ? $run() : app()->terminating($run);
        }

        return response()->json(['ok' => true]);
    }
}
