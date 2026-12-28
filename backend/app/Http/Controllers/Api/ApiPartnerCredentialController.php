<?php

namespace App\Http\Controllers\Api;

use App\Domains\Auth\Models\ApiPartnerCredential;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiPartnerCredentialResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Credential management for an API Partner tenant's own "FyndMyTrip
 * Connect API" clients — the piece that was missing from
 * ApiPartnerCredential (scaffolded early with the table/model, never a
 * controller or UI): "For API users we will generate API for Specific
 * domain and they will integrate in their domain" (Platform Roadmap). A
 * White-Label Partner gets a storefront (WhiteLabelController); an API
 * Partner gets credentials instead — they never get a "White-label
 * settings" screen, because they have no storefront to theme (see
 * TenantsPage.tsx's per-type action link).
 *
 * This manages credentials only — issuing/listing/revoking a client_id +
 * client_secret pair bound to one domain, a set of allowed Product
 * Modules, and a requests-per-minute cap. The partner API that accepts
 * them is PartnerApiController (/api/partner/v1), guarded by
 * AuthenticatePartnerApi; what is still to build is in
 * docs/partner-api/ROADMAP.md.
 */
class ApiPartnerCredentialController extends Controller
{
    public function index(Request $request, Tenant $tenant)
    {
        $this->authorizeAccess($request->user(), $tenant);

        $credentials = ApiPartnerCredential::withoutTenantScope()
            ->where('tenant_id', $tenant->id)
            ->orderByDesc('created_at')
            ->get();

        return ApiPartnerCredentialResource::collection($credentials);
    }

    /**
     * Issues a new client_id/client_secret pair. The plaintext secret is
     * returned in THIS response only — only its bcrypt hash is ever
     * stored, so there is no "view secret again" later, only
     * regenerateSecret() (a new secret, same client_id).
     */
    public function store(Request $request, Tenant $tenant)
    {
        $this->authorizeAccess($request->user(), $tenant);

        $data = $request->validate([
            'label' => ['nullable', 'string', 'max:191'],
            'allowed_domain' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/i'],
            'allowed_scopes' => ['nullable', 'array'],
            'allowed_scopes.*' => ['in:'.implode(',', Tenant::ALL_MODULES)],
            'rate_limit_per_min' => ['nullable', 'integer', 'min:1', 'max:6000'],
            ...self::environmentAndIpRules(),
        ]);

        $plainSecret = Str::random(40);

        $credential = ApiPartnerCredential::create([
            'tenant_id' => $tenant->id,
            'label' => $data['label'] ?? null,
            'allowed_domain' => strtolower($data['allowed_domain']),
            'allowed_scopes' => $data['allowed_scopes'] ?? Tenant::ALL_MODULES,
            'rate_limit_per_min' => $data['rate_limit_per_min'] ?? 60,
            // A key made on the demo (test) server is a test key, one made on
            // the live server a live key, unless the admin picks otherwise.
            'environment' => $data['environment'] ?? config('partner_api.environment', ApiPartnerCredential::ENV_LIVE),
            'allowed_ips' => self::cleanIps($data['allowed_ips'] ?? []),
            'client_secret_hash' => Hash::make($plainSecret),
            'is_active' => true,
        ]);

        return response()->json([
            'data' => new ApiPartnerCredentialResource($credential),
            // Shown once, right now — the UI must tell the partner to copy
            // it immediately; it is unrecoverable after this response.
            'client_secret' => $plainSecret,
        ], 201);
    }

    /**
     * Everything EXCEPT the secret: rename, change the bound domain/scopes/
     * rate limit, or flip is_active (the "Revoke" / "Reactivate" action —
     * a revoked credential's row is kept, not deleted, so past usage stays
     * attributable once the gateway that checks is_active exists).
     */
    public function update(Request $request, Tenant $tenant, ApiPartnerCredential $credential)
    {
        $this->authorizeAccess($request->user(), $tenant);
        $this->authorizeCredential($tenant, $credential);

        $data = $request->validate([
            'label' => ['nullable', 'string', 'max:191'],
            'allowed_domain' => ['sometimes', 'required', 'string', 'max:255', 'regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/i'],
            'allowed_scopes' => ['nullable', 'array'],
            'allowed_scopes.*' => ['in:'.implode(',', Tenant::ALL_MODULES)],
            'rate_limit_per_min' => ['nullable', 'integer', 'min:1', 'max:6000'],
            'is_active' => ['nullable', 'boolean'],
            ...self::environmentAndIpRules(),
        ]);

        if (array_key_exists('allowed_domain', $data)) {
            $data['allowed_domain'] = strtolower($data['allowed_domain']);
        }
        if (array_key_exists('allowed_ips', $data)) {
            $data['allowed_ips'] = self::cleanIps($data['allowed_ips'] ?? []);
        }

        $credential->update($data);
        // New limits (or a revoke) apply at once, not when old tokens expire.
        if ($credential->wasChanged(['is_active', 'allowed_domain', 'allowed_scopes', 'rate_limit_per_min', 'environment', 'allowed_ips'])) {
            $credential->revokeTokens();
        }

        return response()->json(['data' => new ApiPartnerCredentialResource($credential->fresh())]);
    }

    /** A new secret for the same client_id — for when a partner suspects theirs leaked, without having to re-integrate a new client_id on their end. */
    public function regenerateSecret(Request $request, Tenant $tenant, ApiPartnerCredential $credential)
    {
        $this->authorizeAccess($request->user(), $tenant);
        $this->authorizeCredential($tenant, $credential);

        $plainSecret = Str::random(40);
        $credential->update(['client_secret_hash' => Hash::make($plainSecret)]);
        $credential->revokeTokens();

        return response()->json([
            'data' => new ApiPartnerCredentialResource($credential->fresh()),
            'client_secret' => $plainSecret,
        ]);
    }

    public function destroy(Request $request, Tenant $tenant, ApiPartnerCredential $credential)
    {
        $this->authorizeAccess($request->user(), $tenant);
        $this->authorizeCredential($tenant, $credential);

        $credential->revokeTokens();
        $credential->delete();

        return response()->json(null, 204);
    }

    /**
     * environment: "test" (works only on the demo API) or "live" (only on the
     * live API). allowed_ips: the partner's server addresses, single IPs or
     * CIDR ranges; empty means any address.
     */
    protected static function environmentAndIpRules(): array
    {
        return [
            'environment' => ['nullable', 'in:'.implode(',', ApiPartnerCredential::ENVIRONMENTS)],
            'allowed_ips' => ['nullable', 'array', 'max:'.ApiPartnerCredential::MAX_IPS],
            'allowed_ips.*' => ['string', 'max:64', function (string $attribute, mixed $value, \Closure $fail) {
                if (! self::validIpOrRange((string) $value)) {
                    $fail('Each server address must be an IP address or a range like 203.0.113.0/24.');
                }
            }],
        ];
    }

    protected static function validIpOrRange(string $value): bool
    {
        $value = trim($value);
        if (str_contains($value, '/')) {
            [$ip, $bits] = explode('/', $value, 2);
            $max = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? 32 : (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? 128 : -1);

            return $max > 0 && ctype_digit($bits) && (int) $bits >= 1 && (int) $bits <= $max;
        }

        return filter_var($value, FILTER_VALIDATE_IP) !== false;
    }

    /** @return list<string> */
    protected static function cleanIps(array $ips): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($ip) => trim((string) $ip), $ips))));
    }

    /** Same rule as WhiteLabelController::authorizeAccess() — platform staff may manage any tenant's own credentials; otherwise only a user of that exact tenant (an api_partner tenant's only assignable role, api_user — see User::assignableRolesFor()). */
    protected function authorizeAccess($user, Tenant $tenant): void
    {
        if ($user->isPlatformStaff()) {
            return;
        }

        abort_if($tenant->id !== $user->tenant_id, 403, 'You cannot manage another tenant\'s API credentials.');
        // API keys book and pay from the account's wallet: account admins only.
        abort_unless(in_array($user->role, [\App\Models\User::ROLE_PARTNER_ADMIN, \App\Models\User::ROLE_AGENT], true), 403, 'Only the account admin can manage API keys.');
    }

    /** Route-model-bound {credential} could belong to any tenant — confirm it's actually this {tenant}'s before acting on it. */
    protected function authorizeCredential(Tenant $tenant, ApiPartnerCredential $credential): void
    {
        abort_if($credential->tenant_id !== $tenant->id, 404);
    }
}
