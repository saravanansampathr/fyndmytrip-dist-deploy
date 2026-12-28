<?php

namespace App\Domains\WhatsApp\Services;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Payments\Services\GatewaySettlementService;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Wallet\Exceptions\InsufficientBalanceException;
use App\Domains\Wallet\Models\WalletLedgerEntry;
use App\Domains\Wallet\Services\WalletService;
use App\Domains\WhatsApp\Models\WhatsAppAddonCharge;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * WhatsApp as a paid add-on for tenants (Saravanan, Dec 28 2026: "While creating
 * the Tenant we need a option to choose the WhatsApp, As its a additional services
 * like paid to our tenants so we need a option to choose and use their numbers to
 * config").
 *
 * Kept in tenants.config.addons.whatsapp:
 *   enabled      bool     the tenant may use the WhatsApp inbox and link its own number
 *   monthly_fee  float    what we charge for it each month (INR)
 *   billing      string   "wallet" (taken from the tenant's wallet each month) or "invoice" (we bill by hand);
 *                         Saravanan, Dec 28: "Need a option on both, Sometimes we do case to case or viseversa too"
 *   since        string   when it was last switched on (ISO date)
 *   by           int      who switched it
 *   paused_gateway_ids    the tenant's own WhatsApp numbers we paused when it was switched off
 *
 * Wallet charging only runs while the platform switch whatsapp_settings.addon_wallet_charging
 * is on (off until Saravanan says yes on live). Each month gets one row in whatsapp_addon_charges.
 *
 * Only the platform's super admin switches it. The platform's own (master) account
 * always has WhatsApp. With the add-on off, the tenant's travellers still get booking
 * messages from the platform's number, as before; the tenant's own inbox and number
 * are what the add-on pays for.
 */
class WhatsAppAddon
{
    public const BILL_WALLET = 'wallet';

    public const BILL_INVOICE = 'invoice';

    public const BILLINGS = [self::BILL_WALLET, self::BILL_INVOICE];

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
     * @return array{enabled: bool, monthly_fee: float|null, billing: string, since: string|null, number: string|null, this_month: array|null}
     */
    public function info(Tenant $tenant): array
    {
        $a = (array) ($tenant->config['addons']['whatsapp'] ?? []);
        $on = $this->isOn($tenant);
        $partner = $tenant->type !== Tenant::TYPE_MASTER;
        $row = $on && $partner ? WhatsAppAddonCharge::query()->where('tenant_id', $tenant->id)->where('period', now()->format('Y-m'))->first() : null;

        return [
            'enabled' => $on,
            'monthly_fee' => isset($a['monthly_fee']) ? (float) $a['monthly_fee'] : null,
            'billing' => $this->billing($tenant),
            'since' => $a['since'] ?? null,
            'number' => $on && $partner ? $this->linkedNumber($tenant) : null,
            'this_month' => $row ? ['status' => $row->status, 'amount' => (float) $row->amount, 'note' => $row->note] : null,
        ];
    }

    public function billing(Tenant $tenant): string
    {
        $b = $tenant->config['addons']['whatsapp']['billing'] ?? self::BILL_INVOICE;

        return in_array($b, self::BILLINGS, true) ? $b : self::BILL_INVOICE;
    }

    /** The platform switch: wallets are only charged while it is on. */
    public function walletChargingOn(): bool
    {
        return (bool) app(SettingsService::class)->value('whatsapp_settings', 'addon_wallet_charging', false);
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
    public function set(Tenant $tenant, bool $enabled, ?float $monthlyFee, User $by, ?string $billing = null): array
    {
        abort_if($tenant->type === Tenant::TYPE_MASTER, 422, 'The platform account always has WhatsApp.');

        abort_if($billing !== null && ! in_array($billing, self::BILLINGS, true), 422, 'Billing is wallet or invoice.');

        return DB::transaction(function () use ($tenant, $enabled, $monthlyFee, $by, $billing) {
            $tenant = Tenant::query()->lockForUpdate()->findOrFail($tenant->id);
            $current = (array) ($tenant->config['addons']['whatsapp'] ?? []);
            $wasOn = (bool) ($current['enabled'] ?? false);
            $next = $current;
            $next['enabled'] = $enabled;
            if ($monthlyFee !== null) {
                $next['monthly_fee'] = round($monthlyFee, 2);
            }
            if ($billing !== null) {
                $next['billing'] = $billing;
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

    /**
     * The month's fee for every tenant with the add-on on and a price set. Runs
     * every day (routes/console.php), so a wallet that was too low is tried again;
     * each tenant has at most one row per month, so nobody is charged twice.
     *
     * @return array{charged: int, due: int, to_invoice: int, skipped: int}
     */
    public function chargeMonth(?Carbon $when = null): array
    {
        $when ??= now();
        $period = $when->format('Y-m');
        $out = ['charged' => 0, 'due' => 0, 'to_invoice' => 0, 'skipped' => 0];
        $walletOn = $this->walletChargingOn();

        Tenant::query()->where('type', '!=', Tenant::TYPE_MASTER)->orderBy('id')->each(function (Tenant $tenant) use ($period, $walletOn, &$out) {
            $a = (array) ($tenant->config['addons']['whatsapp'] ?? []);
            $fee = (float) ($a['monthly_fee'] ?? 0);
            if (! ($a['enabled'] ?? false) || $fee <= 0) {
                return;
            }
            $row = WhatsAppAddonCharge::query()->firstOrCreate(['tenant_id' => $tenant->id, 'period' => $period], [
                'amount' => round($fee, 2), 'billing' => $this->billing($tenant), 'status' => WhatsAppAddonCharge::TO_INVOICE,
            ]);
            if (in_array($row->status, [WhatsAppAddonCharge::CHARGED, WhatsAppAddonCharge::INVOICED], true)) {
                return;
            }
            // The billing choice can change during the month, either way.
            $billing = $this->billing($tenant);
            if ($billing === self::BILL_INVOICE || ! $walletOn) {
                $row->update(['billing' => $billing, 'status' => WhatsAppAddonCharge::TO_INVOICE,
                    'note' => $billing === self::BILL_WALLET ? 'Wallet charging is switched off for the platform.' : null]);
                $billing === self::BILL_WALLET ? $out['skipped']++ : $out['to_invoice']++;

                return;
            }
            $this->chargeWallet($tenant, $row) ? $out['charged']++ : $out['due']++;
        });

        return $out;
    }

    protected function chargeWallet(Tenant $tenant, WhatsAppAddonCharge $row): bool
    {
        $wallet = app(GatewaySettlementService::class)->walletOf($tenant);
        $label = Carbon::createFromFormat('Y-m-d', $row->period.'-01')->format('F Y');
        $problem = null;
        if (! $wallet) {
            $problem = 'No wallet for this account.';
        } elseif (strtoupper((string) ($wallet->currency ?: 'INR')) !== 'INR') {
            $problem = "Wallet is in {$wallet->currency}; the add-on is priced in INR.";
        } else {
            try {
                $entry = DB::transaction(function () use ($row, $wallet, $label) {
                    $locked = WhatsAppAddonCharge::query()->lockForUpdate()->findOrFail($row->id);
                    if ($locked->status === WhatsAppAddonCharge::CHARGED) {
                        return null;
                    }
                    $entry = app(WalletService::class)->debit($wallet, (string) $locked->amount, WalletLedgerEntry::REF_ADDON_FEE, $locked->id, "WhatsApp add-on for {$label}");
                    $locked->update(['billing' => self::BILL_WALLET, 'status' => WhatsAppAddonCharge::CHARGED, 'wallet_ledger_entry_id' => $entry->id, 'charged_at' => now(), 'note' => null]);

                    return $entry;
                });

                return $entry !== null || $row->fresh()->status === WhatsAppAddonCharge::CHARGED;
            } catch (InsufficientBalanceException) {
                $problem = 'Wallet balance was too low. Tried again each day.';
            } catch (Throwable $e) {
                $problem = 'Wallet could not be charged: '.mb_substr($e->getMessage(), 0, 150);
            }
        }
        $row->update(['billing' => self::BILL_WALLET, 'status' => WhatsAppAddonCharge::DUE, 'note' => $problem]);
        Log::warning("WhatsApp add-on fee {$row->period} for tenant {$tenant->id} left due: {$problem}");

        return false;
    }
}
