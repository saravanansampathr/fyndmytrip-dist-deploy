<?php

namespace App\Http\Controllers\Api;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Notifications\Models\NotificationLog;
use App\Domains\Notifications\Models\WhatsAppOptOut;
use App\Domains\Notifications\Services\WhatsAppLink;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What WhatsApp tells us after a message goes out:
 *  - delivery receipts (sent / delivered / read / failed) onto notification_logs
 *  - a customer replying STOP (offers off), STOP ALL (everything off) or
 *    START (back on), or pressing Meta's "Stop promotions" button.
 *
 * Two sources, each signed so nobody else can post here:
 *  - Meta itself (provider meta_cloud): X-Hub-Signature-256 with the App secret.
 *  - a self-hosted wacrm inbox (provider wacrm), which owns Meta's webhook
 *    and forwards events: X-Wacrm-Signature with its signing secret.
 *
 * And GET /api/wa/{code}: the button links in our templates.
 */
class WhatsAppWebhookController extends Controller
{
    /** Meta's one-time check when the callback URL is saved in the Meta App. */
    public function verify(Request $request)
    {
        $token = (string) $request->query('hub_verify_token', $request->query('hub.verify_token', ''));
        $mode = (string) $request->query('hub_mode', $request->query('hub.mode', ''));
        if ($mode === 'subscribe' && $token !== '') {
            foreach ($this->configs('meta_cloud') as $c) {
                if (! empty($c['verify_token']) && hash_equals((string) $c['verify_token'], $token)) {
                    return response((string) $request->query('hub_challenge', $request->query('hub.challenge', '')), 200)->header('Content-Type', 'text/plain');
                }
            }
        }

        return response('Forbidden', 403);
    }

    public function meta(Request $request)
    {
        $raw = $request->getContent();
        $header = (string) $request->header('X-Hub-Signature-256', '');
        $ok = false;
        foreach ($this->configs('meta_cloud') as $c) {
            if (! empty($c['app_secret']) && hash_equals('sha256='.hash_hmac('sha256', $raw, (string) $c['app_secret']), $header)) {
                $ok = true;
                break;
            }
        }
        if (! $ok) {
            return response()->json(['message' => 'Bad signature.'], 401);
        }

        $data = json_decode($raw, true) ?: [];
        foreach ((array) ($data['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $value = $change['value'] ?? [];
                foreach ((array) ($value['statuses'] ?? []) as $st) {
                    $this->status((string) ($st['id'] ?? ''), (string) ($st['status'] ?? ''), $st['errors'][0]['title'] ?? $st['errors'][0]['message'] ?? null);
                }
                foreach ((array) ($value['messages'] ?? []) as $msg) {
                    $text = $msg['text']['body'] ?? $msg['button']['text'] ?? $msg['interactive']['button_reply']['title'] ?? '';
                    $this->inbound((string) ($msg['from'] ?? ''), (string) $text);
                }
            }
        }

        return response()->json(['ok' => true]);
    }

    public function wacrm(Request $request)
    {
        $raw = $request->getContent();
        if (! preg_match('/t=(\d+),v1=([0-9a-f]{64})/', (string) $request->header('X-Wacrm-Signature', ''), $m) || abs(time() - (int) $m[1]) > 300) {
            return response()->json(['message' => 'Bad signature.'], 401);
        }
        $creds = null;
        foreach ($this->configs('wacrm') as $c) {
            if (! empty($c['webhook_secret']) && hash_equals(hash_hmac('sha256', $m[1].'.'.$raw, (string) $c['webhook_secret']), $m[2])) {
                $creds = $c;
                break;
            }
        }
        if (! $creds) {
            return response()->json(['message' => 'Bad signature.'], 401);
        }

        $data = json_decode($raw, true) ?: [];
        $d = $data['data'] ?? [];
        if (($data['event'] ?? '') === 'message.status_updated') {
            $this->status((string) ($d['whatsapp_message_id'] ?? ''), (string) ($d['status'] ?? ''), null);
        } elseif (($data['event'] ?? '') === 'message.received' && ! empty($d['contact_id']) && $this->keyword((string) ($d['text'] ?? ''))) {
            // wacrm's event names the contact, not the number: look it up
            // (needs the contacts:read scope on the API key).
            try {
                $res = Http::timeout(10)->withToken((string) ($creds['api_key'] ?? ''))->acceptJson()
                    ->get(rtrim((string) $creds['base_url'], '/').'/api/v1/contacts/'.rawurlencode((string) $d['contact_id']));
                if ($res->successful() && ($phone = $res->json('data.phone'))) {
                    $this->inbound((string) $phone, (string) $d['text']);
                }
            } catch (Throwable $e) {
                Log::warning('wacrm contact lookup for STOP failed: '.$e->getMessage());
            }
        }

        return response()->json(['ok' => true]);
    }

    /** Button links: forward to the right site and page. */
    public function link(string $code)
    {
        $hit = WhatsAppLink::resolve($code);
        $site = WhatsAppLink::site($hit[0] ?? null);

        return redirect()->away($site.'/'.($hit[1] ?? 'my-trips'), 302);
    }

    protected function status(string $messageId, string $status, ?string $error): void
    {
        if ($messageId === '') {
            return;
        }
        $log = NotificationLog::withoutGlobalScopes()->where('provider_message_id', mb_substr($messageId, 0, 100))->where('channel', 'whatsapp')->first();
        if (! $log) {
            return;
        }
        $now = now();
        match ($status) {
            'delivered' => $log->forceFill(['status' => NotificationLog::STATUS_DELIVERED, 'delivered_at' => $log->delivered_at ?? $now]),
            'read' => $log->forceFill(['status' => NotificationLog::STATUS_DELIVERED, 'delivered_at' => $log->delivered_at ?? $now, 'read_at' => $log->read_at ?? $now]),
            'failed' => $log->read_at || $log->delivered_at ? $log : $log->forceFill(['status' => NotificationLog::STATUS_FAILED, 'error' => mb_substr('WhatsApp: '.($error ?: 'not delivered'), 0, 2000)]),
            default => $log,
        };
        $log->save();
    }

    /** @return 'marketing'|'all'|'start'|null */
    protected function keyword(string $text): ?string
    {
        $t = strtoupper(trim(preg_replace('/[^\pL\s]/u', '', $text)));

        return match (true) {
            in_array($t, ['STOP ALL', 'UNSUBSCRIBE ALL'], true) => 'all',
            in_array($t, ['STOP', 'UNSUBSCRIBE', 'STOP PROMOTIONS', 'STOP OFFERS', 'OPT OUT'], true) => 'marketing',
            in_array($t, ['START', 'SUBSCRIBE', 'OPT IN'], true) => 'start',
            default => null,
        };
    }

    protected function inbound(string $from, string $text): void
    {
        if ($from === '' || ! ($k = $this->keyword($text))) {
            return;
        }
        $k === 'start' ? WhatsAppOptOut::optIn($from) : WhatsAppOptOut::optOut($from, $k);
    }

    /** Decrypted keys of every active connection of this provider. */
    protected function configs(string $provider): array
    {
        return NotificationGatewayConfig::query()->where('channel', 'whatsapp')->where('provider', $provider)->where('is_active', true)
            ->get()->map(fn ($g) => $g->credentials_encrypted ?? [])->all();
    }
}
