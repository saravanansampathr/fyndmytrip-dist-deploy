<?php

namespace App\Domains\WhatsApp\Services;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * WhatsApp as a paid add-on for tenants (Saravanan, Dec 28 2026: "While creating
 * the Tenant we need a option to choose the WhatsApp, As its a additional services
 * like paid to our tenants so we need a option to choose and use their numbers to
 * config").
 *
 * Kept in tenants.config.addons.whatsapp:
 *   enabled      bool     the tenant may use the WhatsApp inbox and link its own number
 *   monthly_fee  float    what we charge for it each month (INR, for the record and invoices)
 *   since        string   when it was last switched on (ISO date)
 *   by           int      who switched it
 *   paused_gateway_ids    the tenant's own WhatsApp numbers we paused when it was switched off
 *
 * Only the platform's super admin switches it. The platform's own (master) account
 * always has WhatsApp. With the add-on off, the tenant's travellers still get booking
 * messages from the platform's number, as before; the tenant's own inbox and number
 * are what the add-on pays for.
 */
class WhatsAppAddon
{
    /** Is WhatsApp switched on for this business? null (the platform itself) and the master tenant always are. */
    public function isOn(?Tenant $tenant): bool
    {
        if ($tenant === null || $tenant->type === Tenant::TYPE_MASTER) {
            return true;
        }

        return (bool) (($tenant->config['addons']['whatsapp']['enabled'] ?? false));
    }

    public function isOnForTenantId(?int $tenantId): bool
    {
        return $tenantId === null || $this->isOn(Tenant::query()->find($tenantId));
    }

    /**
     * What the Tenants page shows.
     *
     * @return array{enabled: bool, monthly_fee: float|null, since: string|null, number: string|null}
     */
    public function info(Tenant $tenant): array
    {
        $a = (array) ($tenant->config['addons']['whatsapp'] ?? []);
        $on = $this->isOn($tenant);

        return [
            'enabled' => $on,
            'monthly_fee' => isset($a['monthly_fee']) ? (float) $a['monthly_fee'] : null,
            'since' => $a['since'] ?? null,
            'number' => $on && $tenant->type !== Tenant::TYPE_MASTER ? $this->linkedNumber($tenant) : null,
        ];
    }

    /** The tenant's own linked number, as Meta shows it (e.g. "+91 98405 94820"), or null. */
    protected function linkedNumber(Tenant $tenant): ?string
    {
        $c = \App\Domains\WhatsApp\Models\WhatsAppConnection::query()->where('tenant_id', $tenant->id)
            ->where('status', \App\Domains\WhatsApp\Models\WhatsAppConnection::STATUS_CONNECTED)
            ->whereIn('gateway_config_id', NotificationGatewayConfig::query()->where('tenant_id', $tenant->id)->where('is_active', true)->select('id'))
            ->latest('connected_at')->first();

        return $c ? ($c->display_phone_number ?: 'Linked') : null;
    }

    /**
     * Switch the add-on on or off. Off pauses the tenant's own WhatsApp numbers
     * (they stop sending and receiving through us); on again brings back the
     * ones we paused. Nothing is deleted.
     */
    public function set(Tenant $tenant, bool $enabled, ?float $monthlyFee, User $by): array
    {
        abort_if($tenant->type === Tenant::TYPE_MASTER, 422, 'The platform account always has WhatsApp.');

        return DB::transaction(function () use ($tenant, $enabled, $monthlyFee, $by) {
            $tenant = Tenant::query()->lockForUpdate()->findOrFail($tenant->id);
            $current = (array) ($tenant->config['addons']['whatsapp'] ?? []);
            $wasOn = (bool) ($current['enabled'] ?? false);
            $next = $current;
            $next['enabled'] = $enabled;
            if ($monthlyFee !== null) {
                $next['monthly_fee'] = round($monthlyFee, 2);
            }
            $next['by'] = $by->id;

            $own = NotificationGatewayConfig::query()->where('tenant_id', $tenant->id)
                ->where('channel', NotificationGatewayConfig::CHANNEL_WHATSAPP);

            if ($enabled && ! $wasOn) {
                $next['since'] = now()->toDateString();
                $paused = array_map('intval', (array) ($current['paused_gateway_ids'] ?? []));
                if ($paused) {
                    (clone $own)->whereIn('id', $paused)->update(['is_active' => true]);
                }
                $next['paused_gateway_ids'] = [];
            } elseif (! $enabled && $wasOn) {
                $ids = (clone $own)->where('is_active', true)->pluck('id')->all();
                if ($ids) {
                    (clone $own)->whereIn('id', $ids)->update(['is_active' => false]);
                }
                $next['paused_gateway_ids'] = $ids;
            }

            // array_replace_recursive would keep old list entries, so the add-on key is replaced whole.
            $config = $tenant->config ?? [];
            $config['addons'] = (array) ($config['addons'] ?? []);
            $config['addons']['whatsapp'] = $next;
            $tenant->config = $config;
            $tenant->save();

            return $this->info($tenant);
        });
    }
}
