<?php

namespace App\Domains\WhatsApp\Services;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\WhatsApp\Models\WhatsAppTemplateApproval;
use App\Support\TenantMailBranding;
use RuntimeException;
use Throwable;

/**
 * Sends the template list to one business account for Meta's approval and
 * reads back where each one stands. Submitting is a deliberate step (the
 * owner's yes): Meta reviews each template, usually within minutes to a
 * day, and an approved name can't be reused for different text.
 */
class TemplateManager
{
    public function __construct(protected TemplateCatalogue $catalogue, protected MetaCloudClient $meta)
    {
    }

    /** Site address and brand name the templates are made for. */
    public function siteAndBrand(NotificationGatewayConfig $gateway, ?string $site = null): array
    {
        $tenant = $gateway->tenant_id ? Tenant::query()->find($gateway->tenant_id) : null;
        // Approved templates keep their button address, so a demo server can
        // submit them with the live website (WHATSAPP_TEMPLATE_SITE or --site).
        $site = rtrim((string) ($site ?: ($tenant?->custom_domain ? 'https://'.$tenant->custom_domain : (config('whatsapp.template_site') ?: config('app.frontend_url')))), '/');
        if (! str_starts_with($site, 'https://')) {
            throw new RuntimeException('The website address must start with https:// (APP_FRONTEND_URL or the partner\'s domain).');
        }

        return [$site, TenantMailBranding::resolve($tenant)['brand_name']];
    }

    /** @return array<int, array{key: string, name: string, ok: bool, message: string}> */
    public function submit(NotificationGatewayConfig $gateway, ?array $keys = null, ?int $userId = null, ?string $site = null): array
    {
        [$site, $brand] = $this->siteAndBrand($gateway, $site);
        $out = [];
        foreach ($this->catalogue->all() as $key => $def) {
            if ($keys !== null && ! in_array($key, $keys, true)) {
                continue;
            }
            $name = $this->catalogue->name($key);
            if ($errors = $this->catalogue->lint($key)) {
                $out[] = ['key' => $key, 'name' => $name, 'ok' => false, 'message' => 'Not sent: '.implode('; ', $errors)];

                continue;
            }
            $row = WhatsAppTemplateApproval::query()->firstOrNew(['gateway_config_id' => $gateway->id, 'name' => $name, 'language' => $this->catalogue->language()]);
            if (in_array($row->status, ['pending', 'approved'], true)) {
                $out[] = ['key' => $key, 'name' => $name, 'ok' => true, 'message' => 'Already '.$row->status.'.'];

                continue;
            }
            try {
                $handle = null;
                if ($example = TemplateCatalogue::headerExample($def)) {
                    // Meta wants a sample picture or PDF with such a template.
                    [$file, $mime] = $example;
                    $handle = $this->meta->uploadExample($gateway, (string) file_get_contents($file), $mime, basename($file));
                }
                $payload = $this->catalogue->metaPayload($key, $site, $brand, $handle);
                $res = $this->meta->createTemplate($gateway, $payload);
                $row->fill([
                    'tenant_id' => $gateway->tenant_id,
                    'category' => $def['category'],
                    'status' => strtolower((string) ($res['status'] ?? 'pending')),
                    'meta_template_id' => (string) ($res['id'] ?? ''),
                    'body_hash' => hash('sha256', json_encode($payload)),
                    'submitted_by_user_id' => $userId,
                    'submitted_at' => now(),
                    'rejected_reason' => null,
                ])->save();
                $out[] = ['key' => $key, 'name' => $name, 'ok' => true, 'message' => 'Sent to Meta ('.$row->status.').'];
            } catch (Throwable $e) {
                $out[] = ['key' => $key, 'name' => $name, 'ok' => false, 'message' => $e->getMessage()];
            }
        }

        return $out;
    }

    /** Reads every template's status from Meta and stores it. Returns how many changed. */
    public function sync(NotificationGatewayConfig $gateway): int
    {
        $changed = 0;
        $ours = collect($this->catalogue->all())->keys()->map(fn ($k) => $this->catalogue->name($k))->all();
        foreach ($this->meta->listTemplates($gateway) as $t) {
            if (! in_array($t['name'] ?? '', $ours, true)) {
                continue;
            }
            $row = WhatsAppTemplateApproval::query()->firstOrNew(['gateway_config_id' => $gateway->id, 'name' => $t['name'], 'language' => $t['language'] ?? 'en']);
            $status = strtolower((string) ($t['status'] ?? 'pending'));
            if ($row->status !== $status) {
                $changed++;
            }
            $row->fill([
                'tenant_id' => $gateway->tenant_id,
                'category' => (string) ($t['category'] ?? $row->category ?? ''),
                'status' => $status,
                'meta_template_id' => (string) ($t['id'] ?? $row->meta_template_id),
                'rejected_reason' => isset($t['rejected_reason']) && $t['rejected_reason'] !== 'NONE' ? mb_substr((string) $t['rejected_reason'], 0, 250) : null,
                'status_checked_at' => now(),
            ])->save();
        }

        return $changed;
    }

    /** The list with each template's approval for this account (for the inbox's Templates page). */
    public function overview(?NotificationGatewayConfig $gateway): array
    {
        $approvals = $gateway ? WhatsAppTemplateApproval::query()->where('gateway_config_id', $gateway->id)->get()->keyBy('name') : collect();

        $examples = (array) config('whatsapp_templates.examples', []);

        return collect($this->catalogue->all())->map(function ($def, $key) use ($approvals, $examples) {
            $name = $this->catalogue->name($key);
            $a = $approvals[$name] ?? null;

            return [
                'key' => $key,
                'name' => $name,
                'event' => $def['event'],
                'stage' => $def['stage'] ?? '',
                'when' => $def['when'] ?? '',
                'category' => $def['category'],
                'body' => $def['body'],
                'buttons' => array_map(fn ($b) => $b['text'], $def['buttons'] ?? []),
                // For the phone-style preview: the text with sample values, the picture or PDF on top, button kinds.
                'header' => $def['header'] ?? null,
                'sample' => $def['category'] === 'AUTHENTICATION'
                    ? str_replace('{{otp}}', (string) ($examples['otp'] ?? '482913'), $def['body']).' For your security, do not share this code.'
                    : preg_replace_callback(TemplateCatalogue::PLACEHOLDER, fn ($m) => (string) ($examples[$m[1]] ?? $m[1]), $def['body']),
                'button_kinds' => array_map(fn ($b) => ['type' => $b['type'], 'text' => $b['text']], $def['buttons'] ?? []),
                'problems' => $this->catalogue->lint($key),
                'status' => $a?->status ?? 'not_submitted',
                'rejected_reason' => $a?->rejected_reason,
            ];
        })->values()->all();
    }
}
