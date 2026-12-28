<?php

namespace App\Domains\WhatsApp\Services;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Notifications\Models\NotificationLog;
use App\Domains\WhatsApp\Models\WhatsAppConversation;
use App\Domains\WhatsApp\Models\WhatsAppMessage;
use Illuminate\Support\Str;

/**
 * One "messages" change from Meta's webhook (already signature-checked):
 * customer messages go into the conversation, delivery updates move the
 * ticks forward. Meta may send the same event twice; the message id is
 * unique, so a repeat changes nothing.
 *
 * Returns the bot replies to run after the webhook has answered.
 *
 * @return array<int, callable>
 */
class InboundHandler
{
    public function __construct(protected Conversations $conversations, protected WhatsAppBot $bot, protected ContactLinker $linker)
    {
    }

    public function handle(NotificationGatewayConfig $gateway, array $value): array
    {
        $after = [];
        $names = [];
        foreach ((array) ($value['contacts'] ?? []) as $c) {
            if (isset($c['wa_id'])) {
                $names[PhoneNumber::digits((string) $c['wa_id'])] = Str::limit(strip_tags((string) ($c['profile']['name'] ?? '')), 110, '');
            }
        }

        foreach ((array) ($value['messages'] ?? []) as $m) {
            if (! is_array($m) || empty($m['id']) || empty($m['from'])) {
                continue;
            }
            $job = $this->inbound($gateway, $m, $names);
            if ($job) {
                $after[] = $job;
            }
        }

        foreach ((array) ($value['statuses'] ?? []) as $s) {
            if (is_array($s) && ! empty($s['id'])) {
                $this->status($s);
            }
        }

        return $after;
    }

    protected function inbound(NotificationGatewayConfig $gateway, array $m, array $names): ?callable
    {
        $waMessageId = substr((string) $m['id'], 0, 128);
        if (WhatsAppMessage::query()->where('wa_message_id', $waMessageId)->exists()) {
            return null; // Meta retried
        }

        $from = PhoneNumber::digits((string) $m['from']);
        $conv = $this->conversations->conversation($gateway, $from);
        $parsed = $this->parse($m);

        $msg = $conv->messages()->create([
            'tenant_id' => $conv->tenant_id,
            'direction' => WhatsAppMessage::IN,
            'wa_message_id' => $waMessageId,
            'type' => $parsed['type'],
            'body' => $parsed['body'],
            'media_id' => $parsed['media_id'],
            'media_mime' => $parsed['media_mime'],
            'status' => 'received',
            'status_at' => now(),
            'sent_at' => isset($m['timestamp']) && ctype_digit((string) $m['timestamp']) ? \Carbon\Carbon::createFromTimestamp((int) $m['timestamp'], config('app.timezone')) : now(),
        ]);

        $updates = [
            'last_inbound_at' => now(),
            'last_message_at' => now(),
            'last_message_preview' => Str::limit($parsed['body'] ?: '['.$parsed['type'].']', 150),
            'unread_count' => $conv->unread_count + 1,
        ];
        if (! empty($names[$from])) {
            $updates['profile_name'] = $names[$from];
        }
        // A closed chat opens again when the customer writes; the bot greets
        // again only after a long pause, otherwise the same agent keeps it.
        $idleHours = (int) config('whatsapp.bot.menu_again_after_hours', 12);
        if ($conv->status === WhatsAppConversation::STATUS_CLOSED) {
            $updates['status'] = WhatsAppConversation::STATUS_OPEN;
            if (! $conv->last_message_at || $conv->last_message_at->lt(now()->subHours($idleHours))) {
                $updates['bot_active'] = true;
                $updates['bot_state'] = null;
            }
        }
        $conv->forceFill($updates)->save();
        $this->linker->link($conv); // traveller or agent record, once per chat

        $input = ['text' => $parsed['text'], 'id' => $parsed['reply_id'], 'payload' => $parsed['payload']];
        $bot = $this->bot;

        return fn () => $bot->handle($conv->fresh(), $msg, $input);
    }

    /**
     * What the customer sent, as plain text for the inbox and the bot.
     *
     * @return array{type: string, body: string, text: string, reply_id: ?string, payload: ?string, media_id: ?string, media_mime: ?string}
     */
    public function parse(array $m): array
    {
        $type = preg_replace('/[^a-z_]/', '', (string) ($m['type'] ?? 'unsupported')) ?: 'unsupported';
        $out = ['type' => $type, 'body' => '', 'text' => '', 'reply_id' => null, 'payload' => null, 'media_id' => null, 'media_mime' => null];

        switch ($type) {
            case 'text':
                $out['text'] = (string) ($m['text']['body'] ?? '');
                break;
            case 'button': // quick reply on a template
                $out['text'] = (string) ($m['button']['text'] ?? '');
                $out['payload'] = substr((string) ($m['button']['payload'] ?? ''), 0, 64) ?: null;
                break;
            case 'interactive':
                $reply = $m['interactive']['button_reply'] ?? $m['interactive']['list_reply'] ?? [];
                $out['text'] = (string) ($reply['title'] ?? '');
                $id = (string) ($reply['id'] ?? '');
                $out['reply_id'] = preg_match('/^[A-Z_]{2,40}$/', $id) ? $id : null;
                break;
            case 'image': case 'document': case 'audio': case 'video': case 'sticker':
                $media = (array) ($m[$type] ?? []);
                $out['media_id'] = substr((string) ($media['id'] ?? ''), 0, 128) ?: null;
                $out['media_mime'] = substr((string) ($media['mime_type'] ?? ''), 0, 100) ?: null;
                $out['text'] = (string) ($media['caption'] ?? '');
                $out['body'] = trim('['.$type.(isset($media['filename']) ? ': '.Str::limit((string) $media['filename'], 80) : '').'] '.$out['text']);
                break;
            case 'location':
                $l = (array) ($m['location'] ?? []);
                $out['body'] = '[location] '.trim(($l['name'] ?? '').' '.($l['address'] ?? '').' '.(float) ($l['latitude'] ?? 0).','.(float) ($l['longitude'] ?? 0));
                break;
            case 'contacts':
                $out['body'] = '[contact card] '.Str::limit((string) ($m['contacts'][0]['name']['formatted_name'] ?? ''), 80);
                break;
            case 'reaction':
                $out['body'] = '[reaction '.Str::limit((string) ($m['reaction']['emoji'] ?? ''), 8, '').']';
                break;
            default:
                $out['type'] = 'unsupported';
                $out['body'] = '[a message type WhatsApp does not pass on]';
        }

        $out['text'] = Str::limit(trim($out['text']), 4000, '');
        if ($out['body'] === '') {
            $out['body'] = $out['text'];
        }

        return $out;
    }

    protected function status(array $s): void
    {
        $state = (string) ($s['status'] ?? '');
        if (! isset(WhatsAppMessage::STATUS_RANK[$state])) {
            return;
        }
        $id = substr((string) $s['id'], 0, 128);
        $error = isset($s['errors'][0]) ? Str::limit(trim(($s['errors'][0]['title'] ?? '').' '.($s['errors'][0]['error_data']['details'] ?? $s['errors'][0]['message'] ?? '').' ('.($s['errors'][0]['code'] ?? '').')'), 480) : null;

        $msg = WhatsAppMessage::query()->where('wa_message_id', $id)->first();
        if ($msg && (WhatsAppMessage::STATUS_RANK[$state] > (WhatsAppMessage::STATUS_RANK[$msg->status] ?? -1))) {
            $msg->forceFill(['status' => $state, 'status_at' => now(), 'error' => $error ?? $msg->error])->save();
        }

        // Admin settings → Messages log shows failures that happen after sending.
        if ($state === 'failed') {
            NotificationLog::query()->where('provider_message_id', $id)->update(['status' => 'failed', 'error' => $error]);
            // The person turned off offers from businesses in WhatsApp: stop offering.
            if ($msg && (string) ($s['errors'][0]['code'] ?? '') === Broadcasts::META_USER_STOPPED_OFFERS) {
                WhatsAppConversation::query()->whereKey($msg->conversation_id)->update(['opted_out_at' => now(), 'marketing_opt_in_at' => null]);
            }
        } elseif (in_array($state, ['delivered', 'read'], true)) {
            NotificationLog::query()->where('provider_message_id', $id)->where('status', 'sent')->update(['status' => $state]);
        }
    }
}
