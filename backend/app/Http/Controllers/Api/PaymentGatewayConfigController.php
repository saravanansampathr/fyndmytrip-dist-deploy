<?php

namespace App\Http\Controllers\Api;

use App\Domains\Payments\Models\PaymentGatewayConfig;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * "Bring Your Own Gateway" admin screen (Database Design Document §6.1):
 * lets a tenant admin plug in their own Razorpay/PayU/Cashfree/CCAvenue/
 * Stripe keys — falling back to the platform default (tenant_id NULL) when
 * they haven't — and lets platform staff manage that platform default
 * itself. Mirrors SupplierConnectionController's masking/merge conventions
 * (never echo secrets back, merge credentials on update rather than
 * replace) adapted for a fixed gateway catalog instead of a suppliers
 * table, and for the extra NULL-tenant row only platform staff may touch.
 */
class PaymentGatewayConfigController extends Controller
{
    /**
     * One row per gateway in the catalog, annotated with the acting
     * tenant's own config (if any) and, for platform staff only, the
     * platform-default config too. Everyone else just sees whether a
     * platform default exists, never its credentials.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $this->authorizeConfigure($user);

        $own = PaymentGatewayConfig::query()
            ->where('tenant_id', $user->tenant_id)
            ->get()
            ->keyBy('gateway');

        $platform = PaymentGatewayConfig::query()
            ->whereNull('tenant_id')
            ->get()
            ->keyBy('gateway');

        $labels = config('payment_gateways.labels', []);
        $credentialFields = config('payment_gateways.credential_fields', []);

        $data = collect(PaymentGatewayConfig::GATEWAYS)->map(function (string $gateway) use ($own, $platform, $labels, $credentialFields, $user) {
            $ownConfig = $own->get($gateway);
            $platformConfig = $platform->get($gateway);

            return [
                'gateway' => $gateway,
                'label' => ($labels[$gateway] ?? ucfirst($gateway)).(in_array($gateway, \App\Domains\Payments\Services\GatewayClient::SUPPORTED, true) ? '' : ' (coming soon: cannot take payments yet)'),
                // Only these gateways have a working checkout (GatewayClient::SUPPORTED).
                'can_charge' => in_array($gateway, \App\Domains\Payments\Services\GatewayClient::SUPPORTED, true),
                'credential_fields' => $credentialFields[$gateway] ?? [],
                'own' => $ownConfig ? $this->masked($ownConfig) : null,
                'platform_configured' => (bool) $platformConfig,
                'platform_default' => $user->isPlatformStaff() && $platformConfig ? $this->masked($platformConfig) : null,
            ];
        });

        return response()->json(['data' => $data]);
    }

    /**
     * Connect (or reconnect) a gateway. 'target' picks which row: 'own'
     * (default) is the acting tenant's override; 'platform' is the
     * NULL-tenant platform default and is only permitted for platform
     * staff (App\Models\User::isPlatformStaff()).
     */
    public function store(Request $request)
    {
        $user = $request->user();
        $this->authorizeConfigure($user);

        $data = $request->validate([
            'gateway' => ['required', 'in:'.implode(',', PaymentGatewayConfig::GATEWAYS)],
            'target' => ['nullable', 'in:own,platform'],
            'credentials' => ['required', 'array', 'min:1'],
            'credentials.*' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
            'priority' => ['nullable', 'integer', 'min:1', 'max:255'],
        ]);

        $tenantId = $this->resolveTenantId($user, $data['target'] ?? 'own');
        $this->refuseLiveKeysOffLive($data['gateway'], array_filter($data['credentials'], fn ($v) => $v !== null && $v !== ''));

        $config = PaymentGatewayConfig::query()->updateOrCreate(
            ['tenant_id' => $tenantId, 'gateway' => $data['gateway']],
            [
                'credentials_encrypted' => array_filter($data['credentials'], fn ($v) => $v !== null && $v !== ''),
                'is_active' => $data['is_active'] ?? true,
                'priority' => $data['priority'] ?? 1,
            ],
        );

        return response()->json(['data' => $this->masked($config->fresh())], 201);
    }

    public function update(Request $request, PaymentGatewayConfig $paymentGatewayConfig)
    {
        $user = $request->user();
        $this->authorizeConfigure($user);
        $this->authorizeAccess($user, $paymentGatewayConfig);

        $data = $request->validate([
            'credentials' => ['nullable', 'array'],
            'credentials.*' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
            'priority' => ['nullable', 'integer', 'min:1', 'max:255'],
        ]);

        if (array_key_exists('credentials', $data) && $data['credentials'] !== null) {
            // Merge rather than replace so re-saving "Active"/"Priority"
            // alone (with masked/blank secret fields left untouched by the
            // frontend) never wipes previously-saved secrets.
            $existing = $paymentGatewayConfig->credentials_encrypted ?? [];
            $incoming = array_filter($data['credentials'], fn ($v) => $v !== null && $v !== '');
            $data['credentials_encrypted'] = array_merge($existing, $incoming);
            unset($data['credentials']);
            $this->refuseLiveKeysOffLive($paymentGatewayConfig->gateway, $data['credentials_encrypted']);
        }

        $paymentGatewayConfig->update($data);
        app(\App\Domains\Payments\Services\PartnerGatewaySettings::class)->fallBackIfBroken(\App\Domains\Tenancy\Models\Tenant::find($paymentGatewayConfig->tenant_id), 'payment');

        return response()->json(['data' => $this->masked($paymentGatewayConfig->fresh())]);
    }

    public function destroy(Request $request, PaymentGatewayConfig $paymentGatewayConfig)
    {
        $user = $request->user();
        $this->authorizeConfigure($user);
        $this->authorizeAccess($user, $paymentGatewayConfig);

        $paymentGatewayConfig->delete();
        app(\App\Domains\Payments\Services\PartnerGatewaySettings::class)->fallBackIfBroken(\App\Domains\Tenancy\Models\Tenant::find($paymentGatewayConfig->tenant_id), 'payment');

        return response()->json(null, 204);
    }

    protected function authorizeConfigure($user): void
    {
        if (! $user->hasPermission('payment_gateway.configure')) {
            abort(403, 'Missing required permission: payment_gateway.configure');
        }
    }

    protected function authorizeAccess($user, PaymentGatewayConfig $config): void
    {
        if ($config->tenant_id === null) {
            $this->requireSuperAdminForOwnMoney($user);

            return;
        }

        abort_if($config->tenant_id !== $user->tenant_id, 403, 'You cannot manage another tenant\'s gateway config.');
        if ($this->isMasterTenant($config->tenant_id)) {
            $this->requireSuperAdminForOwnMoney($user);
        }
    }

    protected function resolveTenantId($user, string $target): ?int
    {
        if ($target === 'platform') {
            $this->requireSuperAdminForOwnMoney($user);

            return null;
        }
        if ($this->isMasterTenant($user->tenant_id)) {
            $this->requireSuperAdminForOwnMoney($user);
        }

        return $user->tenant_id;
    }

    /**
     * FyndMyTrip's own gateway keys decide whose bank account customers pay
     * into. A staff login that could swap them would divert every payment, so
     * only a super admin changes them (staff still see them masked).
     */
    protected function requireSuperAdminForOwnMoney($user): void
    {
        abort_unless($user->isSuperAdmin(), 403, 'Only a super admin can change FyndMyTrip\'s own payment gateway keys.');
    }

    protected function isMasterTenant(?int $tenantId): bool
    {
        return $tenantId !== null && \App\Domains\Tenancy\Models\Tenant::query()->whereKey($tenantId)->where('type', \App\Domains\Tenancy\Models\Tenant::TYPE_MASTER)->exists();
    }

    protected function masked(PaymentGatewayConfig $config): array
    {
        return [
            'id' => $config->id,
            'gateway' => $config->gateway,
            'tenant_id' => $config->tenant_id,
            'is_platform_default' => $config->tenant_id === null,
            'is_active' => $config->is_active,
            'priority' => $config->priority,
            // Never echo credential values back — only which keys are
            // already on file, so the form can show "•••• saved" per field.
            'configured_keys' => array_keys($config->credentials_encrypted ?? []),
            'updated_at' => $config->updated_at,
        ];
    }

    /**
     * Demo and test servers take test keys only (Dec 29 2026): live keys there
     * would take real money for test bookings. The live API is the one place
     * live keys belong (config security.live_api_hosts).
     */
    protected function refuseLiveKeysOffLive(string $gateway, array $credentials): void
    {
        if (config('security.is_live_api')) {
            return;
        }
        $probe = new PaymentGatewayConfig(['gateway' => $gateway]);
        $probe->credentials_encrypted = $credentials;
        if (app(\App\Domains\Payments\Services\GatewayClient::class)->isLive($probe)) {
            abort(response()->json(['message' => 'This is a test server: enter test keys only (Razorpay rzp_test_..., Cashfree mode test). Live keys go on the live site.', 'errors' => ['credentials' => ['Test keys only on this server.']]], 422));
        }
    }
}
