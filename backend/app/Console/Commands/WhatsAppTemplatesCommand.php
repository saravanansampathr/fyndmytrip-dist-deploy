<?php

namespace App\Console\Commands;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Notifications\Services\WhatsAppTemplates;
use Illuminate\Console\Command;

/**
 * The Meta WhatsApp templates in config/whatsapp_templates.php.
 *   php artisan whatsapp:templates list            text, category and rule check
 *   php artisan whatsapp:templates export          the JSON Meta's API takes (to review or paste)
 *   php artisan whatsapp:templates submit          create the missing ones in the WhatsApp account
 *   php artisan whatsapp:templates sync            read back APPROVED / PENDING / REJECTED
 *   --tenant=ID   a partner's own WhatsApp account instead of the platform's
 */
class WhatsAppTemplatesCommand extends Command
{
    protected $signature = 'whatsapp:templates {action=list : list|export|submit|sync} {--tenant= : Partner tenant id (default: the platform account)} {--only=* : Only these events}';

    protected $description = 'List, export, submit to Meta and sync the WhatsApp message templates';

    public function handle(WhatsAppTemplates $templates): int
    {
        $action = (string) $this->argument('action');
        $only = $this->option('only') ?: null;

        if ($action === 'list') {
            $bad = 0;
            foreach (WhatsAppTemplates::all() as $event => $def) {
                $problems = WhatsAppTemplates::lint($event, $def);
                $bad += $problems ? 1 : 0;
                $this->line(sprintf('<info>%-34s</info> %-14s %s', WhatsAppTemplates::name($event), $def['category'], $problems ? '<error>'.implode('; ', $problems).'</error>' : 'ok'));
            }
            $this->line(count(WhatsAppTemplates::all()).' templates, '.$bad.' with problems.');

            return $bad ? self::FAILURE : self::SUCCESS;
        }

        if ($action === 'export') {
            $out = [];
            foreach (WhatsAppTemplates::all() as $event => $def) {
                if (! $only || in_array($event, $only, true)) {
                    $out[] = WhatsAppTemplates::createPayload($event, $def);
                }
            }
            $this->line(json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $gateway = NotificationGatewayConfig::query()->where('channel', 'whatsapp')
            ->where(fn ($q) => $this->option('tenant') ? $q->where('tenant_id', (int) $this->option('tenant')) : $q->whereNull('tenant_id'))->first();
        if (! $gateway) {
            $this->error('No WhatsApp connection found. Add it in Admin → Notification gateways first.');

            return self::FAILURE;
        }

        try {
            if ($action === 'submit') {
                foreach ($templates->submitAll($gateway, $only) as $event => $r) {
                    $this->line(sprintf('%-34s %-10s %s', WhatsAppTemplates::name($event), $r['status'], $r['message']));
                }
            } elseif ($action === 'sync') {
                foreach ($templates->sync($gateway) as $event => $status) {
                    $this->line(sprintf('%-34s %s', WhatsAppTemplates::name($event), $status));
                }
            } else {
                $this->error('Unknown action. Use list, export, submit or sync.');

                return self::FAILURE;
            }
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
