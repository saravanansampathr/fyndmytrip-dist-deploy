<?php

namespace App\Domains\WhatsApp\Services;

use RuntimeException;

/**
 * Reads config/whatsapp_templates.php: the Meta template for each booking
 * event, how to fill it, and what to send to Meta for approval.
 */
class TemplateCatalogue
{
    public const PLACEHOLDER = '/\{\{\s*([a-z_]+)\s*\}\}/';

    /** @return array<string, array> keyed by template key */
    public function all(): array
    {
        return (array) config('whatsapp_templates.templates', []);
    }

    public function forEvent(string $event): ?array
    {
        foreach ($this->all() as $key => $def) {
            if (($def['event'] ?? $key) === $event) {
                return $def + ['key' => $key];
            }
        }

        return null;
    }

    public function name(string $key): string
    {
        return $key.'_'.config('whatsapp_templates.version', 'v1');
    }

    public function language(): string
    {
        return (string) config('whatsapp_templates.language', 'en');
    }

    /** @return string[] placeholder names in the order they appear */
    public function placeholders(string $text): array
    {
        preg_match_all(self::PLACEHOLDER, $text, $m);

        return $m[1];
    }

    /**
     * What a send needs for one event: template name, language, the body
     * values in order and the button values.
     *
     * @return array{name: string, language: string, body: array<int, string>, buttons: array<int, array{type: string, value: string}>, category: string}|null
     */
    public function sendParts(string $event, array $vars, ?string $override = null): ?array
    {
        $def = $this->forEvent($event);
        if (! $def) {
            return null;
        }
        [$name, $language] = $this->splitOverride($override) ?? [$this->name($def['key']), $this->language()];

        $body = array_map(fn ($k) => (string) ($vars[$k] ?? ''), $this->placeholders($def['body']));
        $buttons = [];
        foreach (($def['buttons'] ?? []) as $i => $b) {
            if ($b['type'] === 'URL' && ! empty($b['url_placeholder'])) {
                $buttons[$i] = ['type' => 'url', 'value' => $this->urlSuffix((string) ($vars[$b['url_placeholder']] ?? ''), $vars)];
            } elseif ($b['type'] === 'QUICK_REPLY') {
                $payload = self::payloadFor($b['text']);
                // The ticket button names its booking; the bot still checks it was booked with this number.
                if ($payload === 'TICKET' && ! empty($vars['booking_code'])) {
                    $payload .= ':'.preg_replace('/[^A-Za-z0-9\-]/', '', (string) $vars['booking_code']);
                }
                $buttons[$i] = ['type' => 'payload', 'value' => $payload];
            }
        }

        return ['name' => $name, 'language' => $language, 'body' => $body, 'buttons' => $buttons, 'category' => $def['category']];
    }

    /** "name" or "name:lang" typed in Admin settings → Messages. */
    public function splitOverride(?string $override): ?array
    {
        $override = trim((string) $override);
        if ($override === '' || ! preg_match('/^([a-z0-9_]{1,512})(?::([A-Za-z_]{2,10}))?$/', $override, $m)) {
            return null;
        }

        return [$m[1], $m[2] ?? $this->language()];
    }

    /** The sample Meta needs with a template that has a picture or PDF on top: [path, mime]. */
    public static function headerExample(array $def): ?array
    {
        return match ($def['header'] ?? null) {
            'IMAGE' => [public_path((string) config('whatsapp.flyer_example')), 'image/png'],
            'DOCUMENT' => [public_path((string) config('whatsapp.document_example')), 'application/pdf'],
            default => null,
        };
    }

    /** The business number for "Call us" buttons, or '' when none is set. */
    public static function callNumber(): string
    {
        $saved = (string) (app(\App\Domains\Settings\Services\SettingsService::class)->get('whatsapp_settings')['call_number'] ?? '');
        $n = preg_replace('/[^\d+]/', '', $saved !== '' ? $saved : (string) config('whatsapp.call_number'));

        return preg_match('/^\+\d{8,15}$/', $n) ? $n : '';
    }

    /** The send-time buttons of a template: link suffixes and quick-reply payloads, by button index. */
    public function sendButtons(array $def, array $vars): array
    {
        $buttons = [];
        $i = 0;
        foreach (($def['buttons'] ?? []) as $b) {
            if ($b['type'] === 'PHONE_NUMBER' && self::callNumber() === '') {
                continue; // left out of the approved template too
            }
            if ($b['type'] === 'URL' && ! empty($b['url_placeholder'])) {
                $buttons[$i] = ['type' => 'url', 'value' => $this->urlSuffix((string) ($vars[$b['url_placeholder']] ?? ''), $vars)];
            } elseif ($b['type'] === 'QUICK_REPLY') {
                $buttons[$i] = ['type' => 'payload', 'value' => self::payloadFor($b['text'])];
            }
            $i++;
        }

        return $buttons;
    }

    /** Quick-reply buttons come back to the webhook with this payload. */
    public static function payloadFor(string $buttonText): string
    {
        return match (strtolower($buttonText)) {
            'stop offers' => 'STOP',
            'continue chat' => 'CONTINUE',
            'get my ticket here' => 'TICKET',
            default => 'HANDOVER',
        };
    }

    /**
     * Link buttons are approved as "https://<site>/{{1}}": the part after the
     * site is sent per message. A link to another host falls back to My Trips.
     */
    public function urlSuffix(string $url, array $vars): string
    {
        $base = self::siteBase($vars);
        if ($url !== '' && $base !== '' && str_starts_with($url, $base.'/')) {
            return substr($url, strlen($base) + 1) ?: 'my-trips';
        }

        return 'my-trips';
    }

    /** https://host of the tenant's website, taken from its My Trips link. */
    public static function siteBase(array $vars): string
    {
        $parts = parse_url((string) ($vars['manage_url'] ?? ''));
        if (empty($parts['host']) || ($parts['scheme'] ?? '') !== 'https') {
            return '';
        }

        return 'https://'.$parts['host'];
    }

    /**
     * The template exactly as Meta's message_templates API takes it, for one
     * business account. $site is its website (https://...), $brand its name.
     */
    public function metaPayload(string $key, string $site, string $brand, ?string $headerHandle = null): array
    {
        $def = $this->all()[$key] ?? throw new RuntimeException("Unknown WhatsApp template {$key}.");
        $examples = (array) config('whatsapp_templates.examples', []);
        $examples['brand_name'] = $brand;
        $site = rtrim($site, '/');

        if ($def['category'] === 'AUTHENTICATION') {
            return [
                'name' => $this->name($key),
                'language' => $this->language(),
                'category' => 'AUTHENTICATION',
                'components' => [
                    ['type' => 'BODY', 'add_security_recommendation' => (bool) ($def['authentication']['add_security_recommendation'] ?? true)],
                    ['type' => 'FOOTER', 'code_expiration_minutes' => (int) ($def['authentication']['code_expiration_minutes'] ?? 10)],
                    ['type' => 'BUTTONS', 'buttons' => [['type' => 'OTP', 'otp_type' => 'COPY_CODE', 'text' => 'Copy code']]],
                ],
            ];
        }

        $names = $this->placeholders($def['body']);
        $n = 0;
        $text = preg_replace_callback(self::PLACEHOLDER, function () use (&$n) {
            return '{{'.(++$n).'}}';
        }, $def['body']);

        $components = [[
            'type' => 'BODY',
            'text' => $text,
            'example' => $names ? ['body_text' => [array_map(fn ($k) => (string) ($examples[$k] ?? $k), $names)]] : null,
        ]];
        $components[0] = array_filter($components[0]);
        if (in_array($def['header'] ?? null, ['IMAGE', 'DOCUMENT'], true)) {
            // A picture (flyer) or a PDF (ticket, brochure) on top; Meta needs a
            // sample of it, uploaded first (TemplateManager).
            array_unshift($components, ['type' => 'HEADER', 'format' => $def['header'], 'example' => ['header_handle' => [(string) $headerHandle]]]);
        }
        $components[] = ['type' => 'FOOTER', 'text' => mb_substr($brand, 0, 60)];

        $buttons = [];
        foreach (($def['buttons'] ?? []) as $b) {
            if ($b['type'] === 'URL') {
                $buttons[] = ['type' => 'URL', 'text' => $b['text'], 'url' => $site.'/{{1}}', 'example' => [$site.'/'.($examples['url_suffix'] ?? 'my-trips')]];
            } elseif ($b['type'] === 'QUICK_REPLY') {
                $buttons[] = ['type' => 'QUICK_REPLY', 'text' => $b['text']];
            } elseif ($b['type'] === 'PHONE_NUMBER' && self::callNumber() !== '') {
                $buttons[] = ['type' => 'PHONE_NUMBER', 'text' => $b['text'], 'phone_number' => self::callNumber()];
            }
        }
        if ($buttons) {
            $components[] = ['type' => 'BUTTONS', 'buttons' => $buttons];
        }

        return [
            'name' => $this->name($key),
            'language' => $this->language(),
            'category' => $def['category'],
            'components' => $components,
        ];
    }

    /**
     * Problems Meta would reject a template for, found before sending it.
     *
     * @return string[]
     */
    public function lint(string $key): array
    {
        $def = $this->all()[$key];
        $errors = [];
        if (! preg_match('/^[a-z0-9_]{1,512}$/', $this->name($key))) {
            $errors[] = 'name must be lower case letters, digits and _';
        }
        if ($def['category'] === 'AUTHENTICATION') {
            return $errors;
        }
        $body = $def['body'];
        if (mb_strlen($body) > 1024) {
            $errors[] = 'body is longer than 1024 characters';
        }
        if (preg_match('/^\s*\{\{/', $body) || preg_match('/\}\}\s*[.!?]?\s*$/', $body)) {
            $errors[] = 'body starts or ends with a placeholder';
        }
        if (preg_match('/\}\}\s*\{\{/', $body)) {
            $errors[] = 'two placeholders side by side';
        }
        $examples = (array) config('whatsapp_templates.examples', []);
        foreach ($this->placeholders($body) as $p) {
            if (! array_key_exists($p, $examples)) {
                $errors[] = "no example for {{{$p}}}";
            }
        }
        $words = str_word_count(preg_replace(self::PLACEHOLDER, '', $body));
        if (count($this->placeholders($body)) * 3 > $words) {
            $errors[] = 'too many placeholders for the length of the text';
        }
        $urls = array_filter($def['buttons'] ?? [], fn ($b) => $b['type'] === 'URL');
        $quick = array_filter($def['buttons'] ?? [], fn ($b) => $b['type'] === 'QUICK_REPLY');
        $phones = array_filter($def['buttons'] ?? [], fn ($b) => $b['type'] === 'PHONE_NUMBER');
        if (count($urls) > 2 || count($quick) > 3 || count($phones) > 1 || count($def['buttons'] ?? []) > 10) {
            $errors[] = 'too many buttons';
        }
        foreach ($def['buttons'] ?? [] as $b) {
            if (mb_strlen($b['text']) > 25) {
                $errors[] = "button text \"{$b['text']}\" is longer than 25 characters";
            }
        }
        if (! in_array($def['category'], ['UTILITY', 'MARKETING'], true)) {
            $errors[] = 'category must be UTILITY, MARKETING or AUTHENTICATION';
        }

        return $errors;
    }
}
