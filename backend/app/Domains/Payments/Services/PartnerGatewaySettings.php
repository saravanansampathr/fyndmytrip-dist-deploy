<?php

namespace App\Domains\Payments\Services;

use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Domains\Tenancy\Models\Tenant;
use Illuminate\Validation\ValidationException;

/**
 * Per-partner choice, kept in tenants.config.gateways, of whose gateway is
 * used for each kind of traffic:
 *
 *   payment | sms | whatsapp | email  =>  mode "platform" (ours) or "own"
 *
 * Only platform staff decide whether a partner MAY use its own account
 * (allow_own), what we charge when the partner uses our payment gateway
 * (platform_fee_percent) and how a partner settles with us
 * (settlement: "wallet" = taken from its wallet at once, "invoice" =
 * recorded as due and billed later). A partner can only switch a kind to
 * "own" once keys for it have passed a live test call.
 *
 * The platform's own (master) tenant is not a partner: it keeps the old
 * behaviour (its own rows, then the platform default).
 */
class PartnerGatewaySettings
{
    public const KINDS = ['payment', 'sms', 'whatsapp', 'email'];

    public const MODE_PLATFORM = 'platform';

    public const MODE_OWN = 'own';

    public const SETTLE_WALLET = 'wallet';

    public const SETTLE_INVOICE = 'invoice';

    /** Payment gateways the checkout can really drive with a partner's own keys. */
    public const OWN_PAYMENT_GATEWAYS = GatewayClient::SUPPORTED;

    /** Messaging providers ChannelSender can really send through. */
    public const OWN_PROVIDERS = [
        'sms' => ['msg91', 'twilio'],
        'whatsapp' => ['meta_cloud', 'gupshup', 'twilio', 'interakt'],
        'email' => ['ses', 'sendgrid', 'smtp'],
    ];

    public static function defaults(): array
    {
        $out = [];
        foreach (self::KINDS as $kind) {
            $out[$kind] = ['mode' => self::MODE_PLATFORM, 'allow_own' => true];
        }
        $out['payment'] += ['platform_fee_percent' => 0.0, 'settlement' => self::SETTLE_WALLET];

        return $out;
    }

    public function isPartner(?Tenant $tenant): bool
    {
        return $tenant !== null && $tenant->type !== Tenant::TYPE_MASTER;
    }

    /** @return array<string, array<string, mixed>> */
    public function for(Tenant $tenant): array
    {
        $saved = (array) (($tenant->config ?? [])['gateways'] ?? []);
        $out = self::defaults();
        foreach (self::KINDS as $kind) {
            $out[$kind] = array_replace($out[$kind], array_intersect_key((array) ($saved[$kind] ?? []), $out[$kind]));
            $out[$kind]['allow_own'] = (bool) $out[$kind]['allow_own'];
            if (! $out[$kind]['allow_own']) {
                $out[$kind]['mode'] = self::MODE_PLATFORM;
            }
        }
        // A tenant without the WhatsApp add-on uses the platform's number only.
        if (! app(\App\Domains\WhatsApp\Services\WhatsAppAddon::class)->isOn($tenant)) {
            $out['whatsapp']['allow_own'] = false;
            $out['whatsapp']['mode'] = self::MODE_PLATFORM;
        }
        $out['payment']['platform_fee_percent'] = (float) $out['payment']['platform_fee_percent'];

        return $out;
    }

    /** True when this partner's own account must be used for $kind. */
    public function usesOwn(?Tenant $tenant, string $kind): bool
    {
        return $this->isPartner($tenant) && $this->for($tenant)[$kind]['mode'] === self::MODE_OWN;
    }

    /** The partner's own, tested, active payment keys (by priority). */
    public function ownPaymentConfigs(Tenant $tenant)
    {
        return PaymentGatewayConfig::query()->where('tenant_id', $tenant->id)->where('is_active', true)
            ->whereIn('gateway', self::OWN_PAYMENT_GATEWAYS)->whereNotNull('verified_at')
            ->orderBy('priority')->orderBy('id')->get()
            ->filter(fn ($c) => app(GatewayClient::class)->hasKeys($c))->values();
    }

    public function ownMessagingConfig(Tenant $tenant, string $channel): ?NotificationGatewayConfig
    {
        return NotificationGatewayConfig::query()->where('tenant_id', $tenant->id)->where('channel', $channel)
            ->where('is_active', true)->whereNotNull('verified_at')
            ->whereIn('provider', self::OWN_PROVIDERS[$channel] ?? [])->first();
    }

    public function hasVerifiedOwn(Tenant $tenant, string $kind): bool
    {
        return $kind === 'payment' ? $this->ownPaymentConfigs($tenant)->isNotEmpty() : $this->ownMessagingConfig($tenant, $kind) !== null;
    }

    /**
     * Saves a change. $asStaff = platform staff (may change everything);
     * otherwise only "mode", and only where the partner is allowed its own.
     *
     * @param  array<string, array<string, mixed>>  $patch
     * @return array<string, array<string, mixed>> the settings now in force
     */
    public function update(Tenant $tenant, array $patch, bool $asStaff): array
    {
        abort_unless($this->isPartner($tenant), 422, 'The platform account always uses the platform gateways.');
        $current = $this->for($tenant);
        $next = $current;

        foreach ($patch as $kind => $values) {
            if (! in_array($kind, self::KINDS, true) || ! is_array($values)) {
                continue;
            }
            foreach ($values as $key => $value) {
                if (! array_key_exists($key, $current[$kind])) {
                    continue;
                }
                if ($key !== 'mode' && ! $asStaff) {
                    abort_if($value != $current[$kind][$key], 403, 'Only FyndMyTrip staff can change this setting.');

                    continue;
                }
                $next[$kind][$key] = $value;
            }
        }

        $errors = [];
        foreach (self::KINDS as $kind) {
            $s = &$next[$kind];
            $s['allow_own'] = (bool) $s['allow_own'];
            if (! in_array($s['mode'], [self::MODE_PLATFORM, self::MODE_OWN], true)) {
                $errors["{$kind}.mode"] = 'Choose platform or own.';
            }
            if (! $s['allow_own']) {
                if ($s['mode'] === self::MODE_OWN && ! $asStaff) {
                    $errors["{$kind}.mode"] = 'FyndMyTrip has not enabled your own '.$this->label($kind).' for this account.';
                }
                $s['mode'] = self::MODE_PLATFORM;
            }
            // Switching ON own keys needs keys that passed a test call.
            if ($s['mode'] === self::MODE_OWN && $current[$kind]['mode'] !== self::MODE_OWN && ! $this->hasVerifiedOwn($tenant, $kind)) {
                $errors["{$kind}.mode"] = 'Add your '.$this->label($kind).' keys and pass "Test connection" before switching to your own.';
            }
            unset($s);
        }
        $fee = $next['payment']['platform_fee_percent'];
        if (! is_numeric($fee) || $fee < 0 || $fee > 10) {
            $errors['payment.platform_fee_percent'] = 'Enter a fee between 0 and 10 percent.';
        }
        if (! in_array($next['payment']['settlement'], [self::SETTLE_WALLET, self::SETTLE_INVOICE], true)) {
            $errors['payment.settlement'] = 'Choose wallet or invoice.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        $next['payment']['platform_fee_percent'] = round((float) $fee, 3);

        $config = $tenant->config ?? [];
        $config['gateways'] = $next;
        $tenant->forceFill(['config' => $config])->save();

        return $this->for($tenant->fresh());
    }

    public function label(string $kind): string
    {
        return match ($kind) {
            'payment' => 'payment gateway',
            'sms' => 'SMS gateway',
            'whatsapp' => 'WhatsApp provider',
            'email' => 'email provider',
            default => $kind,
        };
    }

    /**
     * After keys were removed, switched off or failed a test: if this kind
     * runs on the partner's own account but no working keys are left, move
     * it back to ours so customers can still pay / get messages.
     */
    public function fallBackIfBroken(?Tenant $tenant, string $kind): bool
    {
        if (! $tenant || ! $this->usesOwn($tenant, $kind) || $this->hasVerifiedOwn($tenant, $kind)) {
            return false;
        }
        $config = $tenant->config ?? [];
        $config['gateways'][$kind]['mode'] = self::MODE_PLATFORM;
        $tenant->forceFill(['config' => $config])->save();
        \App\Support\Security\SecurityEvents::record('gateway_fallback', ['kind' => $kind], request()?->user()?->id, $tenant->id);

        return true;
    }
}
