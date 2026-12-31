<?php

namespace Tests\Concerns;

use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;
use App\Domains\Wallet\Models\Wallet;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * Shared fixture builders for feature tests — mirrors the shape of
 * database/seeders/TenantHierarchySeeder.php but scoped to whatever a
 * single test needs, rather than the full demo hierarchy.
 */
trait InteractsWithTenants
{
    protected function createMasterTenant(): Tenant
    {
        return Tenant::query()->firstOrCreate(
            ['type' => Tenant::TYPE_MASTER],
            ['name' => 'Test Master', 'status' => Tenant::STATUS_ACTIVE, 'subdomain' => 'www']
        );
    }

    protected function createChildTenant(Tenant $parent, string $type, array $attributes = []): Tenant
    {
        $tenant = app(TenantService::class)->createTenant(array_merge([
            'type' => $type,
            'name' => 'Test '.str($type)->headline(),
            'status' => Tenant::STATUS_ACTIVE,
        ], $attributes), $parent);

        // A partner set up with its own domain stands for a live site, whose
        // DNS check has passed (only checked domains are trusted, SEC-12).
        // Pass dns_status explicitly to test an unchecked one.
        if ($tenant->custom_domain && ! array_key_exists('dns_status', $attributes)) {
            $tenant->forceFill(['dns_status' => Tenant::DNS_VERIFIED, 'dns_verified_at' => now()])->save();
        }

        return $tenant;
    }

    protected function createUserForTenant(Tenant $tenant, string $role, array $attributes = []): User
    {
        return User::query()->create(array_merge([
            'tenant_id' => $tenant->id,
            'name' => 'Test User',
            'email' => 'user-'.uniqid().'@example.test',
            'password_hash' => Hash::make('password'),
            'role' => $role,
            'status' => User::STATUS_ACTIVE,
        ], $attributes));
    }

    protected function walletFor(User $user): Wallet
    {
        return Wallet::query()->firstOrCreate([
            'tenant_id' => $user->tenant_id,
            'owner_type' => Wallet::OWNER_USER,
            'owner_id' => $user->id,
        ]);
    }

    /**
     * Confirm a held booking paying the full payable amount from the
     * caller's wallet. confirm() now takes an explicit `wallet_amount`
     * (anything left over goes to the payment gateway), so a bare POST
     * would hand off to the gateway instead of debiting the wallet.
     */
    protected function confirmViaWallet(string $url, int|string $bookingId): \Illuminate\Testing\TestResponse
    {
        $booking = \App\Domains\Booking\Models\Booking::withoutTenantScope()->findOrFail($bookingId);

        return $this->postJson($url, ['wallet_amount' => $booking->recalculateTotal()]);
    }
}
