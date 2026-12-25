<?php

namespace App\Domains\WhatsApp\Services;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\WhatsApp\Models\WhatsAppConnection;
use App\Domains\WhatsApp\Models\WhatsAppContact;
use App\Domains\WhatsApp\Models\WhatsAppConversation;
use App\Domains\WhatsApp\Models\WhatsAppMessage;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Webhooks for a number that also stays on the WhatsApp Business app
 * (Meta "coexistence"), all already signature-checked:
 *
 *   history             the app's last 6 months of 1:1 chats, in chunks, once
 *   smb_app_state_sync  the app's contacts (names for the inbox and new pax)
 *   smb_message_echoes  a message someone typed on the phone app: shown in the
 *                       chat, and the bot steps back because a person is answering
 *   account_update      the number was disconnected in the app or by Meta
 *
 * Old messages never trigger the bot or unread counts. Meta may resend a chunk;
 * message ids are unique, so nothing is stored twice.
 */
class AppSyncHandler
{
    public function __construct(protected Conversations $conversations, protected ContactLinker $linker, protected InboundHandler $inbound)
    {
    }

    public function handle(NotificationGatewayConfig $gateway, string $field, array $value): void
    {
        match ($field) {
            'history' => $this->history($gateway, $value),
            'smb_app_state_sync' => $this->contacts($gateway, $value),
            'smb_message_echoes' => $this->echoes($gateway, $value),
            default => null,
        };
    }

    /** account_update carries the business account, not a phone number. */
    public function accountUpdate(array $value): void
    {
        $event = (string) ($value['event'] ?? '');
        $wabaId = preg_replace('/\D/', '', (string) ($value['waba_info']['waba_id'] ?? ''));
        if ($wabaId === '' || ! in_array($event, ['PARTNER_REMOVED', 'ACCOUNT_OFFBOARDED', 'ACCOUNT_RECONNECTED'], true)) {
            return;
        }
        foreach (WhatsAppConnection::query()->where('waba_id', $wabaId)->get() as $conn) {
            $reconnected = $event === 'ACCOUNT_RECONNECTED';
            $conn->forceFill(['status' => $reconnected ? WhatsAppConnection::STATUS_CONNECTED : WhatsAppConnection::STATUS_OFFBOARDED])->save();
            NotificationGatewayConfig::query()->whereKey($conn->gateway_config_id)->update(['is_active' => $reconnected]);
            Log::notice('WhatsApp number '.$conn->phone_number_id.': '.$event);
        }
    }

    protected function history(NotificationGatewayConfig $gateway, array $value): void
    {
        $conn = WhatsAppConnection::query()->where('gateway_config_id', $gateway->id)->first();
        $businessNumber = PhoneNumber::digits((string) ($value['metadata']['display_phone_number'] ?? $conn?->display_phone_number ?? ''));
        $imported = 0;

        foreach ((array) ($value['history'] ?? []) as $chunk) {
            if (! empty($chunk['errors'])) {
                // 2593109: the business chose not to share chat history in the app.
                $conn?->forceFill(['history_error' => Str::limit((string) ($chunk['errors'][0]['message'] ?? $chunk['errors'][0]['title'] ?? 'History was not shared'), 250), 'history_done_at' => now()])->save();

                continue;
            }
            foreach ((array) ($chunk['threads'] ?? []) as $thread) {
                $waId = PhoneNumber::digits((string) ($thread['id'] ?? $thread['context']['wa_id'] ?? ''));
                if (strlen($waId) < 8) {
                    continue;
                }
                $conv = $this->conversations->conversation($gateway, $waId);
                $imported += $this->storeThread($conv, (array) ($thread['messages'] ?? []), $waId, $businessNumber);
            }
            $progress = (int) ($chunk['metadata']['progress'] ?? 0);
            if ($conn && $progress > $conn->history_progress) {
                $conn->history_progress = min(100, $progress);
                if ($conn->history_progress >= 100) {
                    $conn->history_done_at = now();
                }
            }
        }
        if ($conn) {
            $conn->messages_imported += $imported;
            $conn->save();
        }
    }

    /** @return int messages newly stored */
    protected function storeThread(WhatsAppConversation $conv, array $messages, string $waId, string $businessNumber): int
    {
        $count = 0;
        $latest = $conv->last_message_at;
        $latestPreview = null;
        $lastInbound = $conv->last_inbound_at;

        foreach ($messages as $m) {
            if (! is_array($m) || empty($m['id'])) {
                continue;
            }
            $id = substr((string) $m['id'], 0, 128);
            if (WhatsAppMessage::query()->where('wa_message_id', $id)->exists()) {
                continue;
            }
            $from = PhoneNumber::digits((string) ($m['from'] ?? ''));
            $incoming = $from === $waId || ($businessNumber !== '' && $from !== $businessNumber && ! isset($m['to']));
            $at = isset($m['timestamp']) && ctype_digit((string) $m['timestamp']) ? Carbon::createFromTimestamp((int) $m['timestamp'], config('app.timezone')) : now();
            $parsed = $this->inbound->parse(($m['type'] ?? '') === 'media_placeholder' ? ['type' => 'unsupported'] + $m : $m);
            if (($m['type'] ?? '') === 'media_placeholder') {
                $parsed['type'] = 'media';
                $parsed['body'] = '[photo or file from the phone app]';
            }

            $msg = $conv->messages()->create([
                'tenant_id' => $conv->tenant_id,
                'direction' => $incoming ? WhatsAppMessage::IN : WhatsAppMessage::OUT,
                'origin' => WhatsAppMessage::ORIGIN_HISTORY,
                'wa_message_id' => $id,
                'type' => $parsed['type'],
                'body' => $parsed['body'],
                'status' => $incoming ? 'received' : $this->historyStatus($m),
                'status_at' => $at,
                'sent_at' => $at,
            ]);
            $msg->forceFill(['created_at' => $at])->save();
            $count++;
            if (! $latest || $at->gt($latest)) {
                $latest = $at;
                $latestPreview = Str::limit($parsed['body'] ?: '['.$parsed['type'].']', 150);
            }
            if ($incoming && (! $lastInbound || $at->gt($lastInbound))) {
                $lastInbound = $at;
            }
        }

        if ($count) {
            $updates = ['last_inbound_at' => $lastInbound];
            if ($latestPreview !== null) {
                $updates['last_message_at'] = $latest;
                $updates['last_message_preview'] = $latestPreview;
            }
            // Old chats are already answered on the phone: no bot greeting when they write again soon.
            if (! $conv->messages()->where('origin', '!=', WhatsAppMessage::ORIGIN_HISTORY)->exists()) {
                $updates['status'] = WhatsAppConversation::STATUS_CLOSED;
            }
            $conv->forceFill($updates)->save();
            $this->linker->link($conv);
        }

        return $count;
    }

    protected function historyStatus(array $m): string
    {
        $s = strtolower((string) ($m['history_context']['status'] ?? 'sent'));

        return isset(WhatsAppMessage::STATUS_RANK[$s]) ? $s : 'sent';
    }

    protected function contacts(NotificationGatewayConfig $gateway, array $value): void
    {
        $tenantId = Conversations::tenantIdFor($gateway);
        $n = 0;
        foreach ((array) ($value['state_sync'] ?? []) as $item) {
            if (($item['type'] ?? '') !== 'contact') {
                continue;
            }
            $c = (array) ($item['contact'] ?? []);
            $waId = PhoneNumber::digits((string) ($c['phone_number'] ?? ''));
            if (strlen($waId) < 8) {
                continue;
            }
            $name = Str::limit(strip_tags((string) ($c['full_name'] ?? $c['first_name'] ?? '')), 110, '');
            try {
                if (($item['action'] ?? 'add') === 'remove') {
                    WhatsAppContact::query()->where('tenant_id', $tenantId)->where('wa_id', $waId)->update(['removed_at' => now()]);

                    continue;
                }
                WhatsAppContact::query()->updateOrCreate(['tenant_id' => $tenantId, 'wa_id' => $waId], ['name' => $name ?: null, 'removed_at' => null]);
                WhatsAppConversation::query()->where('tenant_id', $tenantId)->where('wa_id', $waId)->whereNull('profile_name')->update(['profile_name' => $name ?: null]);
                $n++;
            } catch (Throwable $e) {
                Log::warning('WhatsApp contact not saved: '.$e->getMessage());
            }
        }
        if ($n) {
            WhatsAppConnection::query()->where('gateway_config_id', $gateway->id)->increment('contacts_imported', $n);
        }
    }

    protected function echoes(NotificationGatewayConfig $gateway, array $value): void
    {
        foreach ((array) ($value['message_echoes'] ?? []) as $m) {
            if (! is_array($m) || empty($m['id']) || empty($m['to'])) {
                continue;
            }
            $id = substr((string) $m['id'], 0, 128);
            if (WhatsAppMessage::query()->where('wa_message_id', $id)->exists()) {
                continue;
            }
            $conv = $this->conversations->conversation($gateway, PhoneNumber::digits((string) $m['to']));
            $parsed = $this->inbound->parse($m);
            $at = isset($m['timestamp']) && ctype_digit((string) $m['timestamp']) ? Carbon::createFromTimestamp((int) $m['timestamp'], config('app.timezone')) : now();
            $conv->messages()->create([
                'tenant_id' => $conv->tenant_id,
                'direction' => WhatsAppMessage::OUT,
                'origin' => WhatsAppMessage::ORIGIN_PHONE,
                'wa_message_id' => $id,
                'type' => $parsed['type'],
                'body' => $parsed['body'],
                'media_id' => $parsed['media_id'],
                'media_mime' => $parsed['media_mime'],
                'status' => 'sent',
                'status_at' => $at,
                'sent_at' => $at,
                'event' => 'phone_reply',
            ]);
            // Someone is answering on the phone: the bot stays quiet in this chat.
            $conv->forceFill([
                'last_message_at' => $at,
                'last_message_preview' => Str::limit($parsed['body'] ?: '['.$parsed['type'].']', 150),
                'bot_active' => false,
                'bot_state' => null,
                'unread_count' => 0,
                'status' => $conv->status === WhatsAppConversation::STATUS_WAITING_AGENT ? WhatsAppConversation::STATUS_OPEN : $conv->status,
            ])->save();
            $this->linker->link($conv);
        }
    }
}
