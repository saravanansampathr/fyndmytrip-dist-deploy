<?php

namespace App\Console\Commands;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\WhatsApp\Services\Conversations;
use App\Domains\WhatsApp\Services\MetaCloudClient;
use App\Domains\WhatsApp\Services\TemplateCatalogue;
use App\Domains\WhatsApp\Services\TemplateManager;
use Illuminate\Console\Command;

/**
 * php artisan whatsapp:templates check            problems Meta would reject (no network)
 * php artisan whatsapp:templates export [--site=https://fyndmytrip.com] [--brand=FyndMyTrip]
 *                                                 the JSON Meta receives, to read or paste
 * php artisan whatsapp:templates submit --gateway=ID [--only=a,b] [--site=https://fyndmytrip.com] --yes
 *                                                 send to Meta for approval (owner's yes first)
 * php artisan whatsapp:templates sync [--gateway=ID]   read Meta's decisions (also runs daily)
 */
class WhatsAppTemplates extends Command
{
    protected $signature = 'whatsapp:templates {action : check|export|submit|sync} {--gateway=} {--only=} {--site=} {--brand=} {--yes}';

    protected $description = 'Check, export, submit or sync the WhatsApp message templates (config/whatsapp_templates.php)';

    public function handle(TemplateCatalogue $catalogue, TemplateManager $manager, Conversations $conversations): int
    {
        $action = (string) $this->argument('action');

        if ($action === 'check') {
            $bad = 0;
            foreach (array_keys($catalogue->all()) as $key) {
                $errors = $catalogue->lint($key);
                $bad += $errors ? 1 : 0;
                $this->line(($errors ? '✗ ' : '✓ ').$catalogue->name($key).($errors ? ': '.implode('; ', $errors) : ''));
            }

            return $bad ? self::FAILURE : self::SUCCESS;
        }

        if ($action === 'export') {
            $site = (string) ($this->option('site') ?: rtrim((string) config('app.frontend_url'), '/'));
            $brand = (string) ($this->option('brand') ?: 'FyndMyTrip');
            $all = array_map(fn ($k) => $catalogue->metaPayload($k, $site, $brand), array_keys($catalogue->all()));
            $this->line(json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $gateways = $this->option('gateway')
            ? NotificationGatewayConfig::query()->whereKey((int) $this->option('gateway'))->where('provider', MetaCloudClient::PROVIDER)->get()
            : $conversations->metaGateways();
        if ($gateways->isEmpty()) {
            $this->warn('No Meta WhatsApp Cloud API number is connected (Notification gateways).');

            return $action === 'sync' ? self::SUCCESS : self::FAILURE;
        }

        if ($action === 'submit') {
            if (! $this->option('gateway') || ! $this->option('yes')) {
                $this->error('Give --gateway=ID and --yes: this sends the templates to Meta for approval.');

                return self::FAILURE;
            }
            $only = $this->option('only') ? array_map('trim', explode(',', (string) $this->option('only'))) : null;
            $site = $this->option('site') ? (string) $this->option('site') : null;
            if ($site !== null && ! preg_match('#^https://[a-z0-9.-]+$#i', rtrim($site, '/'))) {
                $this->error('--site must look like https://example.com');

                return self::FAILURE;
            }
            foreach ($manager->submit($gateways->first(), $only, null, $site) as $r) {
                $this->line(($r['ok'] ? '✓ ' : '✗ ').$r['name'].': '.$r['message']);
            }

            return self::SUCCESS;
        }

        if ($action === 'sync') {
            foreach ($gateways as $g) {
                try {
                    $this->line("Number #{$g->id}: ".$manager->sync($g).' changed.');
                } catch (\Throwable $e) {
                    $this->warn("Number #{$g->id}: ".$e->getMessage());
                }
            }

            return self::SUCCESS;
        }

        $this->error('Unknown action. Use check, export, submit or sync.');

        return self::FAILURE;
    }
}
