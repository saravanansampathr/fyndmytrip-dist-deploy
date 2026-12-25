<?php

namespace App\Domains\Assistant\Services;

use App\Domains\Settings\Services\SettingsService;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/** The 'assistant' settings group, with its secrets encrypted at rest. */
class AssistantSettings
{
    public const SECRETS = ['tool_secret', 'plivo_auth_token'];

    public function __construct(protected SettingsService $settings) {}

    public function all(): array
    {
        return $this->settings->get('assistant');
    }

    public function channelOn(string $channel): bool
    {
        $s = $this->all();

        return ! empty($s['enabled']) && ! empty($s['channels'][$channel]);
    }

    public function voice(string $key): string
    {
        $v = (string) data_get($this->all(), 'voice.'.$key, '');
        if (in_array($key, self::SECRETS, true) && $v !== '') {
            try {
                return Crypt::decryptString($v);
            } catch (Throwable) {
                return '';
            }
        }

        return $v;
    }

    /** For the admin screen: secrets are never sent back, only whether they are set. */
    public function publicView(): array
    {
        $s = $this->all();
        foreach (self::SECRETS as $k) {
            $s['voice'][$k.'_set'] = ($s['voice'][$k] ?? '') !== '';
            unset($s['voice'][$k]);
        }

        return $s;
    }

    public function save(array $data, ?int $userId): array
    {
        foreach (self::SECRETS as $k) {
            if (array_key_exists($k, $data['voice'] ?? [])) {
                $v = (string) ($data['voice'][$k] ?? '');
                $data['voice'][$k] = $v === '' ? '' : Crypt::encryptString($v);
            }
        }
        $this->settings->put('assistant', $data, $userId);

        return $this->publicView();
    }
}
