<?php

namespace App\Domains\WhatsApp\Services;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Meta's WhatsApp Cloud API (graph.facebook.com), used directly with no
 * reseller in between. One business number = one Notification gateway row
 * (channel whatsapp, provider meta_cloud) holding:
 *
 *   phone_number_id  Meta's id of the business number (also in sender_id)
 *   waba_id          the WhatsApp Business Account id (for templates)
 *   access_token     a permanent System User token with whatsapp_business_messaging
 *                    and whatsapp_business_management
 *   app_secret       the Meta app's secret: checks that webhooks come from Meta
 *   verify_token     any long random text, typed in Meta's webhook settings too
 *
 * Every call throws on failure with Meta's own error text (the token is
 * never part of the message).
 */
class MetaCloudClient
{
    public const PROVIDER = 'meta_cloud';

    public static function creds(NotificationGatewayConfig $gateway): array
    {
        $c = $gateway->credentials_encrypted ?? [];
        $c['phone_number_id'] = (string) ($c['phone_number_id'] ?? $gateway->sender_id ?? '');

        return $c;
    }

    public static function verifySignature(string $rawBody, ?string $header, ?string $appSecret): bool
    {
        if (! $appSecret || ! $header || ! str_starts_with($header, 'sha256=')) {
            return false;
        }

        return hash_equals('sha256='.hash_hmac('sha256', $rawBody, $appSecret), $header);
    }

    /**
     * A Meta-approved template.
     *
     * @param  array<int, string>  $bodyParams  values in the order the placeholders appear
     * @param  array<int, array{type: string, value: string}>  $buttonParams  button index => url suffix or quick-reply payload
     */
    public function sendTemplate(NotificationGatewayConfig $gateway, string $to, string $name, string $language, array $bodyParams, array $buttonParams = [], bool $authentication = false, string|array|null $header = null): ?string
    {
        $components = [];
        if ($part = self::headerParameter($header)) {
            $components[] = ['type' => 'header', 'parameters' => [$part]];
        }
        if ($bodyParams) {
            $components[] = ['type' => 'body', 'parameters' => array_map(fn ($v) => ['type' => 'text', 'text' => self::param($v)], array_values($bodyParams))];
        }
        if ($authentication) {
            // The copy-code button carries the code too.
            $buttonParams = [0 => ['type' => 'url', 'value' => (string) ($bodyParams[0] ?? '')]];
        }
        foreach ($buttonParams as $index => $p) {
            $components[] = $p['type'] === 'url'
                ? ['type' => 'button', 'sub_type' => 'url', 'index' => (string) $index, 'parameters' => [['type' => 'text', 'text' => self::param($p['value'])]]]
                : ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => (string) $index, 'parameters' => [['type' => 'payload', 'payload' => substr($p['value'], 0, 128)]]];
        }

        return $this->message($gateway, $to, [
            'type' => 'template',
            'template' => array_filter([
                'name' => $name,
                'language' => ['code' => $language],
                'components' => $components ?: null,
            ]),
        ]);
    }

    /**
     * The header of a template with a picture or a file: an https link to a
     * picture (as before), or ['type' => image|document, 'link' => https…
     * or 'id' => uploaded media id, 'filename' => for documents].
     */
    public static function headerParameter(string|array|null $header): ?array
    {
        if (is_string($header)) {
            $header = ['type' => 'image', 'link' => $header];
        }
        if (! is_array($header) || ! in_array($header['type'] ?? '', ['image', 'document'], true)) {
            return null;
        }
        $media = [];
        if (! empty($header['id']) && preg_match('/^\d{3,40}$/', (string) $header['id'])) {
            $media['id'] = (string) $header['id'];
        } elseif (! empty($header['link']) && str_starts_with((string) $header['link'], 'https://')) {
            $media['link'] = (string) $header['link'];
        } else {
            return null;
        }
        if ($header['type'] === 'document') {
            $media['filename'] = mb_substr(preg_replace('/[^\w.\- ]/u', '', (string) ($header['filename'] ?? '')) ?: 'document.pdf', 0, 120);
        }

        return ['type' => $header['type'], $header['type'] => $media];
    }

    /** A picture (uploaded first with uploadMedia), inside the 24-hour window. */
    public function sendImage(NotificationGatewayConfig $gateway, string $to, string $mediaId, string $caption = ''): ?string
    {
        return $this->message($gateway, $to, ['type' => 'image', 'image' => array_filter([
            'id' => $mediaId,
            'caption' => $caption !== '' ? mb_substr($caption, 0, 1024) : null,
        ])]);
    }

    /* ---------- Settings page: the number's state and its WhatsApp profile ---------- */

    public const PROFILE_FIELDS = 'about,address,description,email,profile_picture_url,websites,vertical';

    /** Everything Meta reports about the number that a manager may want to see. */
    public function numberStatus(NotificationGatewayConfig $gateway): array
    {
        $c = self::creds($gateway);
        if ($c['phone_number_id'] === '') {
            throw new RuntimeException('Enter the phone number id from Meta (WhatsApp Manager → API setup).');
        }
        $res = $this->http($c)->get($this->url($c['phone_number_id']), ['fields' => 'display_phone_number,verified_name,name_status,new_name_status,quality_rating,messaging_limit_tier,code_verification_status,platform_type,throughput,is_official_business_account,account_mode,status']);
        $this->ok($res);

        return (array) $res->json();
    }

    public function businessProfile(NotificationGatewayConfig $gateway): array
    {
        $c = self::creds($gateway);
        $res = $this->http($c)->get($this->url($c['phone_number_id'].'/whatsapp_business_profile'), ['fields' => self::PROFILE_FIELDS]);
        $this->ok($res);

        return (array) ($res->json('data.0') ?? []);
    }

    /** @param array{about?: string, address?: string, description?: string, email?: string, websites?: string[], vertical?: string, profile_picture_handle?: string} $fields */
    public function updateBusinessProfile(NotificationGatewayConfig $gateway, array $fields): void
    {
        $c = self::creds($gateway);
        $this->ok($this->http($c)->post($this->url($c['phone_number_id'].'/whatsapp_business_profile'), ['messaging_product' => 'whatsapp'] + $fields));
    }

    /** Free text: only inside the 24 hours after the customer's last message. */
    public function sendText(NotificationGatewayConfig $gateway, string $to, string $text): ?string
    {
        return $this->message($gateway, $to, ['type' => 'text', 'text' => ['body' => mb_substr($text, 0, 4096), 'preview_url' => false]]);
    }

    /** Up to 3 reply buttons (titles up to 20 characters). */
    public function sendButtons(NotificationGatewayConfig $gateway, string $to, string $body, array $buttons): ?string
    {
        $out = [];
        foreach (array_slice($buttons, 0, 3, true) as $id => $title) {
            $out[] = ['type' => 'reply', 'reply' => ['id' => (string) $id, 'title' => mb_substr($title, 0, 20)]];
        }

        return $this->message($gateway, $to, ['type' => 'interactive', 'interactive' => [
            'type' => 'button', 'body' => ['text' => mb_substr($body, 0, 1024)], 'action' => ['buttons' => $out],
        ]]);
    }

    /** A menu of up to 10 rows (titles up to 24 characters, descriptions up to 72). */
    public function sendList(NotificationGatewayConfig $gateway, string $to, string $body, string $buttonText, array $rows): ?string
    {
        $out = [];
        foreach (array_slice($rows, 0, 10, true) as $id => $row) {
            $out[] = array_filter(['id' => (string) $id, 'title' => mb_substr($row[0], 0, 24), 'description' => isset($row[1]) ? mb_substr($row[1], 0, 72) : null]);
        }

        return $this->message($gateway, $to, ['type' => 'interactive', 'interactive' => [
            'type' => 'list',
            'body' => ['text' => mb_substr($body, 0, 1024)],
            'action' => ['button' => mb_substr($buttonText, 0, 20), 'sections' => [['title' => 'Menu', 'rows' => $out]]],
        ]]);
    }

    /** Blue ticks for the customer once an agent has opened the chat. */
    public function markRead(NotificationGatewayConfig $gateway, string $waMessageId): void
    {
        $c = self::creds($gateway);
        $this->ok($this->http($c)->post($this->url($c['phone_number_id'].'/messages'), [
            'messaging_product' => 'whatsapp', 'status' => 'read', 'message_id' => $waMessageId,
        ]));
    }

    /** Name and quality of the business number: proves the keys work without sending anything. */
    public function phoneInfo(NotificationGatewayConfig $gateway): array
    {
        $c = self::creds($gateway);
        if ($c['phone_number_id'] === '') {
            throw new RuntimeException('Enter the phone number id from Meta (WhatsApp Manager → API setup).');
        }
        $res = $this->http($c)->get($this->url($c['phone_number_id']), ['fields' => 'display_phone_number,verified_name,quality_rating,code_verification_status']);
        $this->ok($res);

        return (array) $res->json();
    }

    public function createTemplate(NotificationGatewayConfig $gateway, array $payload): array
    {
        $c = self::creds($gateway);
        $res = $this->http($c)->post($this->url($this->waba($c).'/message_templates'), $payload);
        $this->ok($res);

        return (array) $res->json();
    }

    /** @return array<int, array{name: string, language: string, status: string, category: string, id: string, rejected_reason?: string}> */
    public function listTemplates(NotificationGatewayConfig $gateway): array
    {
        $c = self::creds($gateway);
        $out = [];
        $url = $this->url($this->waba($c).'/message_templates');
        $query = ['fields' => 'name,language,status,category,id,rejected_reason', 'limit' => 200];
        for ($page = 0; $page < 20 && $url; $page++) {
            $res = $this->http($c)->get($url, $query);
            $this->ok($res);
            $out = array_merge($out, (array) $res->json('data', []));
            $url = $res->json('paging.next');
            $query = [];
            if ($url && ! str_starts_with($url, rtrim((string) config('whatsapp.graph_url'), '/').'/')) {
                break; // only ever follow Meta's own paging links
            }
        }

        return $out;
    }

    /** @return array{body: string, mime: string} */
    public function downloadMedia(NotificationGatewayConfig $gateway, string $mediaId): array
    {
        $c = self::creds($gateway);
        $meta = $this->http($c)->get($this->url(rawurlencode($mediaId)));
        $this->ok($meta);
        $url = (string) $meta->json('url');
        $mime = (string) $meta->json('mime_type');
        $size = (int) $meta->json('file_size');
        $host = parse_url($url, PHP_URL_HOST) ?: '';
        // Meta serves media from its own CDN hosts only.
        if (! str_starts_with($url, 'https://') || ! (str_ends_with($host, '.fbsbx.com') || str_ends_with($host, '.facebook.com') || str_ends_with($host, '.whatsapp.net'))) {
            throw new RuntimeException('Unexpected media address from Meta.');
        }
        if ($size > (int) config('whatsapp.media_max_bytes')) {
            throw new RuntimeException('This file is too large to open here.');
        }
        $file = $this->http($c)->withOptions(['stream' => false])->get($url);
        $this->ok($file);

        return ['body' => $file->body(), 'mime' => $mime ?: (string) $file->header('Content-Type')];
    }

    /** A PDF or other file (uploaded first with uploadMedia), inside the 24-hour window. */
    public function sendDocument(NotificationGatewayConfig $gateway, string $to, string $mediaId, string $filename, string $caption = ''): ?string
    {
        return $this->message($gateway, $to, ['type' => 'document', 'document' => array_filter([
            'id' => $mediaId,
            'filename' => mb_substr(preg_replace('/[^\w.\- ]/u', '', $filename) ?: 'document.pdf', 0, 120),
            'caption' => $caption !== '' ? mb_substr($caption, 0, 1024) : null,
        ])]);
    }

    /** Uploads a file to Meta for this number and returns its media id (kept by Meta for 30 days). */
    public function uploadMedia(NotificationGatewayConfig $gateway, string $data, string $mime, string $filename): string
    {
        $c = self::creds($gateway);
        $res = $this->http($c)->attach('file', $data, $filename, ['Content-Type' => $mime])
            ->post($this->url($c['phone_number_id'].'/media'), ['messaging_product' => 'whatsapp', 'type' => $mime]);
        $this->ok($res);
        $id = (string) $res->json('id');
        if ($id === '') {
            throw new RuntimeException('Meta did not return a media id.');
        }

        return $id;
    }

    /* ---------- Embedded Signup ("Connect WhatsApp") ---------- */

    /**
     * Swaps the one-time code from Meta's signup window (valid 30 seconds) for the
     * business's own access token. Uses the platform app's id and secret from .env.
     */
    public function exchangeCode(string $code): string
    {
        $appId = (string) config('whatsapp.embedded_signup.app_id');
        $secret = (string) config('whatsapp.app_secret');
        if ($appId === '' || $secret === '') {
            throw new RuntimeException('META_APP_ID and WHATSAPP_APP_SECRET must be set in .env to connect numbers.');
        }
        $res = Http::acceptJson()->timeout(20)->connectTimeout(8)
            ->get($this->url('oauth/access_token'), ['client_id' => $appId, 'client_secret' => $secret, 'code' => $code]);
        $this->ok($res);
        $token = (string) $res->json('access_token');
        if ($token === '') {
            throw new RuntimeException('Meta did not return an access token for this signup.');
        }

        return $token;
    }

    /** The numbers in a business account: id, display number, verified name. */
    public function phoneNumbers(string $wabaId, string $token): array
    {
        $res = $this->http(['access_token' => $token])->get($this->url(preg_replace('/\D/', '', $wabaId).'/phone_numbers'), ['fields' => 'id,display_phone_number,verified_name']);
        $this->ok($res);

        return (array) $res->json('data', []);
    }

    /**
     * Registers a number for the Cloud API with its 6-digit two-step PIN, so it
     * can send messages. The PIN is passed straight to Meta and never stored.
     */
    public function registerNumber(string $phoneNumberId, string $token, string $pin): void
    {
        if (! preg_match('/^\d{6}$/', $pin)) {
            throw new RuntimeException('The PIN must be 6 digits.');
        }
        $this->ok($this->http(['access_token' => $token])->post(
            $this->url(preg_replace('/\D/', '', $phoneNumberId).'/register'),
            ['messaging_product' => 'whatsapp', 'pin' => $pin],
        ));
    }

    /**
     * Uploads a sample file with Meta's Resumable Upload API and returns its
     * handle, which a template with a picture header needs for approval.
     */
    public function uploadExample(NotificationGatewayConfig $gateway, string $bytes, string $mime, string $filename): string
    {
        $appId = (string) config('whatsapp.embedded_signup.app_id');
        $c = self::creds($gateway);
        if ($appId === '' || empty($c['access_token'])) {
            throw new RuntimeException('META_APP_ID and the number\'s permanent key are needed to send a picture sample to Meta.');
        }
        $start = $this->http($c)->post($this->url($appId.'/uploads').'?'.http_build_query(['file_name' => $filename, 'file_length' => strlen($bytes), 'file_type' => $mime]));
        $this->ok($start);
        $session = (string) $start->json('id');
        $done = Http::withHeaders(['Authorization' => 'OAuth '.$c['access_token'], 'file_offset' => '0'])->timeout(30)
            ->withBody($bytes, 'application/octet-stream')->post($this->url($session));
        $this->ok($done);

        return (string) $done->json('h');
    }

    /** Sends this business account's webhooks (messages, history, echoes) to our app. */
    public function subscribeApp(string $wabaId, string $token): void
    {
        $this->ok($this->http(['access_token' => $token])->post(
            $this->url(preg_replace('/\D/', '', $wabaId).'/subscribed_apps'),
            self::webhookOverride(),
        ));
    }

    /**
     * The same, for one number. Meta can keep sending a number's messages to
     * the app's own URL when only the business account has our address, and
     * the customer then sees one grey tick; this sets it on the number too.
     */
    public function pointNumberWebhook(string $phoneNumberId, string $token): void
    {
        $override = self::webhookOverride();
        if (! $override) {
            Log::warning('WhatsApp webhook address not set on the number: WHATSAPP_VERIFY_TOKEN must be at least 16 characters and the address https.');

            return;
        }
        $this->ok($this->http(['access_token' => $token])->asJson()->post(
            $this->url(preg_replace('/\D/', '', $phoneNumberId)),
            ['webhook_configuration' => $override],
        ));
    }

    /**
     * Sends this business account's webhooks to our own endpoint instead of
     * the Meta app's callback URL, which other products on the same app use.
     * Meta checks the URL with the verify token before saving it. Returns no
     * override when either is missing, and then the app's URL is used.
     *
     * @return array{override_callback_uri?: string, verify_token?: string}
     */
    public static function webhookOverride(): array
    {
        $url = (string) config('whatsapp.webhook_url') ?: rtrim((string) config('app.url'), '/').'/api/whatsapp/webhook';
        $token = (string) config('whatsapp.verify_token');
        if (! str_starts_with($url, 'https://') || strlen($token) < 16) {
            return [];
        }

        return ['override_callback_uri' => $url, 'verify_token' => $token];
    }

    /**
     * Asks Meta to send the WhatsApp Business app's contacts ("smb_app_state_sync")
     * or its last 6 months of chats ("history") as webhooks. Allowed once each,
     * within 24 hours of connecting. Returns Meta's request id.
     */
    public function requestAppSync(NotificationGatewayConfig $gateway, string $type): string
    {
        if (! in_array($type, ['smb_app_state_sync', 'history'], true)) {
            throw new RuntimeException('Unknown sync type.');
        }
        $c = self::creds($gateway);
        $res = $this->http($c)->post($this->url($c['phone_number_id'].'/smb_app_data'), ['messaging_product' => 'whatsapp', 'sync_type' => $type]);
        $this->ok($res);

        return (string) $res->json('request_id');
    }

    protected function message(NotificationGatewayConfig $gateway, string $to, array $payload): ?string
    {
        $c = self::creds($gateway);
        if ($c['phone_number_id'] === '' || empty($c['access_token'])) {
            throw new RuntimeException('The WhatsApp number is not fully set up: phone number id and access token are needed.');
        }
        $res = $this->http($c)->post($this->url($c['phone_number_id'].'/messages'), [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => PhoneNumber::digits($to),
        ] + $payload);
        $this->ok($res);

        return $res->json('messages.0.id');
    }

    protected function http(array $c): PendingRequest
    {
        return Http::withToken((string) ($c['access_token'] ?? ''))->acceptJson()->timeout(20)->connectTimeout(8);
    }

    protected function url(string $path): string
    {
        return rtrim((string) config('whatsapp.graph_url'), '/').'/'.config('whatsapp.graph_version').'/'.ltrim($path, '/');
    }

    protected function waba(array $c): string
    {
        $id = preg_replace('/\D/', '', (string) ($c['waba_id'] ?? ''));
        if ($id === '') {
            throw new RuntimeException('Enter the WhatsApp Business Account id (WhatsApp Manager → Account tools) to manage templates.');
        }

        return $id;
    }

    protected function ok(Response $res): void
    {
        if ($res->failed()) {
            $err = $res->json('error');
            $text = is_array($err)
                ? trim(($err['message'] ?? 'Error').' '.($err['error_user_msg'] ?? '').(isset($err['code']) ? ' (code '.$err['code'].')' : ''))
                : mb_substr($res->body(), 0, 300);

            throw new RuntimeException('WhatsApp (Meta) returned HTTP '.$res->status().': '.$text);
        }
    }

    /** Template values may not contain new lines, tabs or more than 4 spaces in a row. */
    public static function param(mixed $v): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', (string) $v));

        return $s === '' ? '-' : mb_substr($s, 0, 1000);
    }
}
