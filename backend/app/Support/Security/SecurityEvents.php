<?php

namespace App\Support\Security;

use App\Domains\Audit\Models\AuditLog;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Security audit trail: sign-ins, lock-outs, failed two-factor codes,
 * password resets, refused partner API keys, bad payment webhooks and
 * blocked requests. Stored in the same audit_logs table as Admin settings →
 * Change history (subject "Security", action = event name of at most 20
 * characters), and written to the
 * "security" log channel so a log shipper / SIEM can alert on it.
 * Never pass passwords, codes or tokens in $context.
 */
class SecurityEvents
{
    public static function record(string $event, array $context = [], ?int $userId = null, ?int $tenantId = null): void
    {
        $ip = app()->runningInConsole() ? null : request()?->ip();
        $context = array_filter($context + [
            'user_agent' => app()->runningInConsole() ? null : mb_substr((string) request()?->userAgent(), 0, 191),
        ], fn ($v) => $v !== null && $v !== '');

        try {
            Log::channel(config('logging.channels.security') ? 'security' : config('logging.default'))
                ->info('security.'.$event, $context + ['ip' => $ip, 'user_id' => $userId, 'tenant_id' => $tenantId]);
        } catch (Throwable) {
            // logging must never break the request
        }

        try {
            AuditLog::query()->create([
                'user_id' => $userId,
                'tenant_id' => $tenantId,
                'action' => mb_substr($event, 0, 20),
                'subject_type' => 'Security',
                'subject_id' => null,
                'label' => mb_substr((string) ($context['email'] ?? $context['label'] ?? $event), 0, 191),
                'changes' => $context ?: null,
                'ip' => $ip,
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
