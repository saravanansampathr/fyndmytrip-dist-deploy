<?php

namespace App\Domains\WhatsApp\Services;

use App\Domains\Settings\Services\SettingsService;

/**
 * The inbox's Automations tab: which automatic WhatsApp messages go out, and
 * whether the bot answers chats. Each business (the platform, or a partner on
 * its own number) switches its own; everything is on until switched off.
 *
 * Stored in the settings group "whatsapp_automations" as
 *   ['tenant_<conversation tenant id>' => ['off' => [events…], 'bot_off' => bool]].
 * NotificationService checks isOn() before a WhatsApp template goes out and
 * WhatsAppBot checks botOn() before it replies.
 */
class Automations
{
    /** Sent by a person or always needed: not switchable here. */
    public const NOT_AUTOMATIC = ['promotion', 'offer_flyer', 'offer_brochure', 'agent_followup', 'login_otp'];

    public function __construct(protected SettingsService $settings, protected TemplateCatalogue $catalogue)
    {
    }

    /** @return array<int, array{event: string, stage: string, when: string, category: string, on: bool}> */
    public function list(?int $tenantId): array
    {
        $off = $this->scope($tenantId)['off'];
        $rows = [];
        foreach ($this->catalogue->all() as $key => $def) {
            $event = (string) ($def['event'] ?? $key);
            if (in_array($event, self::NOT_AUTOMATIC, true) || ($def['category'] ?? '') === 'AUTHENTICATION') {
                continue;
            }
            $rows[] = [
                'event' => $event,
                'stage' => (string) ($def['stage'] ?? ''),
                'when' => (string) ($def['when'] ?? ''),
                'category' => (string) ($def['category'] ?? 'UTILITY'),
                'on' => ! in_array($event, $off, true),
            ];
        }

        return $rows;
    }

    public function isOn(?int $tenantId, string $event): bool
    {
        return in_array($event, self::NOT_AUTOMATIC, true) || ! in_array($event, $this->scope($tenantId)['off'], true);
    }

    public function botOn(?int $tenantId): bool
    {
        return ! $this->scope($tenantId)['bot_off'];
    }

    /** The travel assistant answers questions on WhatsApp (one setting for the platform, Admin settings → assistant). */
    public function aiOn(): bool
    {
        return (bool) $this->settings->value('assistant', 'enabled', false) && ! empty(((array) $this->settings->value('assistant', 'channels', []))['whatsapp']);
    }

    public function setAi(bool $on, ?int $userId): void
    {
        $this->settings->put('assistant', ['channels' => ['whatsapp' => $on]] + ($on ? ['enabled' => true] : []), $userId);
    }

    public function setEvent(?int $tenantId, string $event, bool $on, ?int $userId): void
    {
        $known = array_column($this->list($tenantId), 'event');
        abort_unless(in_array($event, $known, true), 422, 'There is no automatic message called '.$event.'.');
        $s = $this->scope($tenantId);
        $s['off'] = array_values(array_unique($on ? array_diff($s['off'], [$event]) : [...$s['off'], $event]));
        $this->save($tenantId, $s, $userId);
    }

    public function setBot(?int $tenantId, bool $on, ?int $userId): void
    {
        $s = $this->scope($tenantId);
        $s['bot_off'] = ! $on;
        $this->save($tenantId, $s, $userId);
    }

    /** @return array{off: array<int, string>, bot_off: bool} */
    protected function scope(?int $tenantId): array
    {
        $s = (array) $this->settings->value('whatsapp_automations', self::key($tenantId), []);

        return ['off' => array_values(array_filter((array) ($s['off'] ?? []), 'is_string')), 'bot_off' => (bool) ($s['bot_off'] ?? false)];
    }

    protected function save(?int $tenantId, array $scope, ?int $userId): void
    {
        $this->settings->put('whatsapp_automations', [self::key($tenantId) => $scope], $userId);
    }

    protected static function key(?int $tenantId): string
    {
        return 'tenant_'.($tenantId ?? 0);
    }
}
