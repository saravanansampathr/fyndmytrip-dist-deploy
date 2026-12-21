<?php

namespace App\Domains\Notifications\Services;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Notifications\Models\WhatsAppTemplateStatus;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The Meta-approved WhatsApp templates in config/whatsapp_templates.php:
 * builds the send-time values for an event, the create request Meta needs
 * to approve a template, and keeps each template's approval status.
 */
class WhatsAppTemplates
{
    public static function all(): array
    {
        return (array) config('whatsapp_templates.templates', []);
    }

    public static function for(string $event): ?array
    {
        $def = self::all()[$event] ?? null;

        return $def ? $def + ['event' => $event] : null;
    }

    public static function name(string $event): string
    {
        return config('whatsapp_templates.prefix', 'fmt_').$event;
    }

    public static function language(): string
    {
        return (string) config('whatsapp_templates.language', 'en');
    }

    public static function isMarketing(string $event): bool
    {
        return (self::all()[$event]['category'] ?? null) === 'MARKETING';
    }

    /**
     * The values for one send, in the template's {{1}}, {{2}}… order, plus
     * the URL button's path. Empty values become "-" because Meta refuses
     * a send with a blank parameter.
     *
     * @return array{body: string[], button: ?string}
     */
    public static function values(array $def, array $vars): array
    {
        $body = [];
        foreach ($def['params'] ?? [] as $i => $key) {
            $v = trim(preg_replace('/\s+/u', ' ', (string) ($vars[$key] ?? '')));
            // Body values may not hold new lines, tabs or 4+ spaces, and are capped by Meta.
            $body[] = $v === '' ? '-' : mb_substr($v, 0, 1000);
        }

        $button = null;
        if (! empty($def['button'])) {
            $path = (string) ($vars[$def['button']['path_param']] ?? '') ?: (string) ($def['button']['example'] ?? 'my-trips');
            $button = WhatsAppLink::code(isset($vars['__tenant_id']) ? (int) $vars['__tenant_id'] : null, $path);
        }

        return ['body' => $body, 'button' => $button];
    }

    /** Cloud API "components" for a template send. */
    public static function sendComponents(array $def, array $values): array
    {
        if (($def['category'] ?? '') === 'AUTHENTICATION') {
            $code = $values['body'][0] ?? '';

            return [
                ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $code]]],
                ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $code]]],
            ];
        }

        $components = [];
        if ($values['body']) {
            $components[] = ['type' => 'body', 'parameters' => array_map(fn ($v) => ['type' => 'text', 'text' => $v], $values['body'])];
        }
        if ($values['button'] !== null) {
            $components[] = ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $values['button']]]];
        }

        return $components;
    }

    /**
     * The create request for Meta (POST /{waba-id}/message_templates).
     * Buttons open WhatsAppLink::base()/<signed code>, which forwards to
     * the right site (ours or the white-label partner's).
     */
    public static function createPayload(string $event, array $def, ?string $linkBase = null): array
    {
        $payload = [
            'name' => self::name($event),
            'language' => self::language(),
            'category' => $def['category'],
        ];

        if ($def['category'] === 'AUTHENTICATION') {
            $payload['components'] = [
                ['type' => 'BODY', 'add_security_recommendation' => true],
                ['type' => 'FOOTER', 'code_expiration_minutes' => (int) ($def['otp_expiry_minutes'] ?? 10)],
                ['type' => 'BUTTONS', 'buttons' => [['type' => 'OTP', 'otp_type' => 'COPY_CODE', 'text' => 'Copy code']]],
            ];

            return $payload;
        }

        $components = [];
        if (! empty($def['header'])) {
            $components[] = ['type' => 'HEADER', 'format' => 'TEXT', 'text' => $def['header']];
        }
        $components[] = ['type' => 'BODY', 'text' => $def['body'], 'example' => ['body_text' => [$def['example']]]];
        if (! empty($def['button'])) {
            $base = rtrim($linkBase ?? WhatsAppLink::base(), '/');
            $components[] = ['type' => 'BUTTONS', 'buttons' => [[
                'type' => 'URL',
                'text' => $def['button']['text'],
                'url' => $base.'/{{1}}',
                'example' => [$base.'/'.WhatsAppLink::code(null, $def['button']['example'])],
            ]]];
        }
        $payload['components'] = $components;

        return $payload;
    }

    /** The body as the customer reads it, with the example values. */
    public static function preview(array $def): string
    {
        if (($def['category'] ?? '') === 'AUTHENTICATION') {
            return ($def['example'][0] ?? '123456').' is your verification code. For your security, do not share this code. This code expires in '.($def['otp_expiry_minutes'] ?? 10).' minutes.';
        }

        $text = (string) $def['body'];
        foreach ($def['example'] ?? [] as $i => $v) {
            $text = str_replace('{{'.($i + 1).'}}', (string) $v, $text);
        }

        return $text;
    }

    /**
     * Checks a template against the rules Meta applies before review, so a
     * bad edit is caught here and not as a rejection a day later.
     *
     * @return string[] problems; empty when it looks fine
     */
    public static function lint(string $event, array $def): array
    {
        $problems = [];
        if (! in_array($def['category'] ?? null, ['UTILITY', 'MARKETING', 'AUTHENTICATION'], true)) {
            $problems[] = 'category must be UTILITY, MARKETING or AUTHENTICATION';
        }
        if (strlen(self::name($event)) > 512 || ! preg_match('/^[a-z0-9_]+$/', self::name($event))) {
            $problems[] = 'name may only use a-z, 0-9 and _';
        }
        if (($def['category'] ?? '') === 'AUTHENTICATION') {
            return $problems;
        }

        $body = (string) ($def['body'] ?? '');
        preg_match_all('/\{\{(\d+)\}\}/', $body, $m);
        $nums = array_map('intval', $m[1]);
        if ($nums !== range(1, count($nums))) {
            $problems[] = 'variables must be {{1}}, {{2}}… in order, each once';
        }
        if (count($nums) !== count($def['params'] ?? []) || count($nums) !== count($def['example'] ?? [])) {
            $problems[] = 'params and example must have one entry per variable';
        }
        if (preg_match('/^\s*\{\{/', $body) || preg_match('/\{\{\d+\}\}[\s.!]*$/', $body)) {
            $problems[] = 'body may not start or end with a variable';
        }
        if (preg_match('/\}\}\s*\{\{/', $body)) {
            $problems[] = 'two variables may not sit side by side';
        }
        if (mb_strlen($body) > 1024) {
            $problems[] = 'body is longer than 1024 characters';
        }
        if (! empty($def['header']) && (mb_strlen($def['header']) > 60 || str_contains($def['header'], '{{'))) {
            $problems[] = 'header must be fixed text up to 60 characters';
        }
        if (! empty($def['button']) && mb_strlen($def['button']['text']) > 25) {
            $problems[] = 'button text is longer than 25 characters';
        }
        $words = str_word_count(preg_replace('/\{\{\d+\}\}/', '', $body));
        if ($nums && $words < 3 * count($nums)) {
            $problems[] = 'too few fixed words for the number of variables';
        }
        if (($def['category'] ?? '') === 'UTILITY' && preg_match('/\b(offer|discount|coupon|sale|cashback offer|deal|% off|book now)\b/i', $body)) {
            $problems[] = 'utility text mentions an offer; Meta would re-file it as MARKETING';
        }

        return $problems;
    }

    /* ---------------- Talking to Meta ---------------- */

    protected function graph(array $c): string
    {
        return 'https://graph.facebook.com/'.config('whatsapp_templates.graph_version', 'v23.0');
    }

    /**
     * Creates every template that is not yet in the WhatsApp Business
     * Account. Already-submitted ones are left alone (Meta refuses a second
     * template with the same name and language).
     *
     * @return array<string, array{ok: bool, status: string, message: string}>
     */
    public function submitAll(NotificationGatewayConfig $gateway, ?array $only = null): array
    {
        $c = $gateway->credentials_encrypted ?? [];
        $this->assertCloud($gateway, $c);
        $existing = $this->remote($gateway);

        $out = [];
        foreach (self::all() as $event => $def) {
            if ($only && ! in_array($event, $only, true)) {
                continue;
            }
            $name = self::name($event);
            if (isset($existing[$name])) {
                $this->remember($gateway, $event, $existing[$name]);
                $out[$event] = ['ok' => true, 'status' => $existing[$name]['status'], 'message' => 'Already in your account.'];

                continue;
            }
            if ($problems = self::lint($event, $def)) {
                $out[$event] = ['ok' => false, 'status' => 'NOT_SENT', 'message' => implode('; ', $problems)];

                continue;
            }
            $res = Http::timeout(20)->withToken($c['access_token'])->acceptJson()
                ->post($this->graph($c).'/'.$c['waba_id'].'/message_templates', self::createPayload($event, $def));
            if ($res->successful()) {
                $row = ['id' => $res->json('id'), 'status' => (string) $res->json('status', 'PENDING'), 'category' => (string) $res->json('category', $def['category'])];
                $this->remember($gateway, $event, $row);
                $out[$event] = ['ok' => true, 'status' => $row['status'], 'message' => 'Sent to Meta for review.'];
            } else {
                $msg = (string) ($res->json('error.error_user_msg') ?: $res->json('error.message') ?: 'HTTP '.$res->status());
                $out[$event] = ['ok' => false, 'status' => 'NOT_SENT', 'message' => mb_substr($msg, 0, 300)];
            }
        }

        return $out;
    }

    /** Reads every template's status (APPROVED, PENDING, REJECTED…) from Meta. */
    public function sync(NotificationGatewayConfig $gateway): array
    {
        $this->assertCloud($gateway, $gateway->credentials_encrypted ?? []);
        $remote = $this->remote($gateway);
        $out = [];
        foreach (self::all() as $event => $def) {
            $row = $remote[self::name($event)] ?? null;
            if ($row) {
                $this->remember($gateway, $event, $row);
            }
            $out[$event] = $row['status'] ?? 'NOT_SUBMITTED';
        }

        return $out;
    }

    /** @return array<string, array{id: string, status: string, category: string, reason: ?string}> by name */
    protected function remote(NotificationGatewayConfig $gateway): array
    {
        $c = $gateway->credentials_encrypted ?? [];
        $url = $this->graph($c).'/'.$c['waba_id'].'/message_templates';
        $query = ['fields' => 'id,name,language,status,category,rejected_reason', 'limit' => 100];
        $out = [];
        for ($page = 0; $url && $page < 20; $page++) {
            $res = Http::timeout(20)->withToken($c['access_token'])->acceptJson()->get($url, $query);
            if ($res->failed()) {
                throw new RuntimeException('Meta refused the template list: '.mb_substr((string) ($res->json('error.message') ?: $res->status()), 0, 300));
            }
            foreach ((array) $res->json('data', []) as $t) {
                if (($t['language'] ?? self::language()) === self::language()) {
                    $out[$t['name']] = ['id' => (string) ($t['id'] ?? ''), 'status' => (string) ($t['status'] ?? ''), 'category' => (string) ($t['category'] ?? ''), 'reason' => $t['rejected_reason'] ?? null];
                }
            }
            $url = $res->json('paging.next');
            $query = [];
        }

        return $out;
    }

    protected function remember(NotificationGatewayConfig $gateway, string $event, array $row): void
    {
        WhatsAppTemplateStatus::query()->updateOrCreate(
            ['gateway_config_id' => $gateway->id, 'event' => $event],
            [
                'name' => self::name($event),
                'meta_template_id' => $row['id'] ?? null,
                'status' => strtoupper((string) ($row['status'] ?? 'PENDING')),
                'category' => $row['category'] ?? null,
                'rejected_reason' => ($row['reason'] ?? null) && $row['reason'] !== 'NONE' ? $row['reason'] : null,
                'synced_at' => now(),
            ],
        );
    }

    protected function assertCloud(NotificationGatewayConfig $gateway, array $c): void
    {
        if ($gateway->channel !== 'whatsapp' || ! in_array($gateway->provider, ['meta_cloud', 'wacrm'], true)) {
            throw new RuntimeException('Templates are created through the WhatsApp Cloud API: connect WhatsApp with the provider "meta_cloud" (or "wacrm" with the Business Account ID and token filled in) first.');
        }
        if (empty($c['access_token']) || empty($c['waba_id'])) {
            throw new RuntimeException('Enter the WhatsApp Business Account ID and the access token first.');
        }
    }
}
