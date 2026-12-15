<?php

namespace App\Domains\Tenancy\Services;

use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Which accounts may sign in on which site or app.
 *
 * A "brand" is the master account (FyndMyTrip) or a white-label partner,
 * together with the agents and sub-agents under it. Each brand's website and
 * phone app only accept that brand's own accounts: a FyndMyTrip customer
 * cannot sign in to Acme Travel's app, and the other way round.
 *
 * One exception: the shared back office (the portal, served on the master
 * host) also lets a partner's business users in (partner admins, their
 * staff, agents, API users), because that is where they manage their
 * account. It never lets another brand's customers in, and it does not
 * apply in the phone app, which sends X-Client: fyndmytrip-app.
 */
class BrandAccess
{
    /** @var array<int, Tenant> */
    protected array $brands = [];

    /** The brand a tenant belongs to: itself if it is master or white-label, else its nearest such ancestor. */
    public function brandOf(?Tenant $tenant): ?Tenant
    {
        if (! $tenant) {
            return null;
        }
        if (isset($this->brands[$tenant->id])) {
            return $this->brands[$tenant->id];
        }

        $t = $tenant;
        for ($depth = 0; $t && $depth < 12; $depth++) {
            if (in_array($t->type, [Tenant::TYPE_MASTER, Tenant::TYPE_WHITE_LABEL], true)) {
                return $this->brands[$tenant->id] = $t;
            }
            $t = $t->parent_tenant_id ? Tenant::query()->find($t->parent_tenant_id) : null;
        }

        // No master or white-label above it (should not happen): the platform.
        return $this->brands[$tenant->id] = Tenant::query()->where('type', Tenant::TYPE_MASTER)->first() ?? $tenant;
    }

    protected function master(): ?Tenant
    {
        return Tenant::query()->where('type', Tenant::TYPE_MASTER)->first();
    }

    public static function isAppRequest(Request $request): bool
    {
        return str_starts_with(strtolower((string) $request->header('X-Client')), 'fyndmytrip-app');
    }

    public function sameBrand(?Tenant $a, ?Tenant $b): bool
    {
        $x = $this->brandOf($a);
        $y = $this->brandOf($b);

        return $x && $y && $x->id === $y->id;
    }

    /** May this account sign in on the site (or app) whose tenant is $site? */
    public function canSignIn(User $user, ?Tenant $site, bool $app): bool
    {
        // A host that matches no site (e.g. an unknown subdomain) gets the
        // master brand's rules, never "anyone may sign in".
        $site ??= $this->master();
        if (! $site) {
            return true;
        }
        $userTenant = $user->tenant;
        if ($this->sameBrand($userTenant, $site)) {
            return true;
        }

        // Shared back office on the master host: business users of any brand.
        return ! $app
            && $user->role !== User::ROLE_CUSTOMER
            && $this->brandOf($site)?->type === Tenant::TYPE_MASTER;
    }

    /**
     * Accounts with this email that may sign in on $site, best match first:
     * the site's own tenant, then the rest of its brand, then (back office
     * only) business users of other brands.
     *
     * @return Collection<int, User>
     */
    public function candidates(string $email, ?Tenant $site, bool $app, ?int $onlyTenantId = null): Collection
    {
        return $this->rank(User::query()->with('tenant')->where('email', $email)
            ->when($onlyTenantId, fn ($q) => $q->where('tenant_id', $onlyTenantId))
            ->orderBy('id')->limit(20)->get(), $site, $app);
    }

    /**
     * Same as candidates(), found by mobile number (sign-in with a one-time
     * code). Numbers are stored as people typed them, so the common Indian
     * spellings of the same number all match: 98765 43210, 9876543210,
     * 09876543210, 919876543210, +919876543210.
     *
     * @return Collection<int, User>
     */
    public function candidatesByPhone(string $phone, ?Tenant $site, bool $app, ?int $onlyTenantId = null): Collection
    {
        $variants = self::phoneVariants($phone);
        if (! $variants) {
            return collect();
        }

        return $this->rank(User::query()->with('tenant')->whereIn('phone', $variants)
            ->when($onlyTenantId, fn ($q) => $q->where('tenant_id', $onlyTenantId))
            ->orderBy('id')->limit(20)->get(), $site, $app);
    }

    /** @return string[] the ways the same mobile number may have been saved */
    public static function phoneVariants(string $phone): array
    {
        $digits = preg_replace('/\D/', '', $phone);
        if (strlen($digits) < 8 || strlen($digits) > 15) {
            return [];
        }
        $out = [trim($phone), $digits, '+'.$digits];
        // An Indian mobile: 10 digits, optionally with 0, 91 or +91 in front.
        if (preg_match('/^(?:0|91)?([6-9]\d{9})$/', $digits, $m)) {
            $n = $m[1];
            $out = [...$out, $n, '0'.$n, '91'.$n, '+91'.$n, '+91 '.$n, '+91-'.$n,
                substr($n, 0, 5).' '.substr($n, 5), '+91 '.substr($n, 0, 5).' '.substr($n, 5)];
        }

        return array_values(array_unique(array_filter($out, fn ($v) => $v !== '')));
    }

    /** @param  Collection<int, User>  $users */
    protected function rank(Collection $users, ?Tenant $site, bool $app): Collection
    {
        $site ??= $this->master();
        $siteBrand = $this->brandOf($site);

        return $users
            ->filter(fn (User $u) => $this->canSignIn($u, $site, $app))
            ->sortBy(fn (User $u) => match (true) {
                $site && $u->tenant_id === $site->id => 0,
                $siteBrand && $this->brandOf($u->tenant)?->id === $siteBrand->id => 1,
                default => 2,
            })
            ->values();
    }
}
