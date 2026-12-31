<?php

namespace App\Domains\Suppliers\Services;

use App\Domains\Suppliers\Models\MarkupRule;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/**
 * Resolves and applies the margin (markup) for one priced item.
 *
 * Four rule types (Database Design Document §8.3): percentage of net fare,
 * a flat amount once per booking ("per PNR"), a flat amount per passenger,
 * and a flat amount that only applies on a matching origin/destination.
 * Types are never stacked — exactly one rule is applied.
 *
 * Which rule applies:
 *  1. Every active rule in the acting tenant's ancestor chain (self, parent,
 *     …, Master) that matches this booking is a candidate. A rule matches
 *     when its service (module or 'all'), audience (applies_to_role), user
 *     target, account target, route, domestic/international scope and
 *     supplier all fit.
 *  2. The NEAREST tenant in the chain with any candidate wins.
 *  3. Within that tenant the MOST SPECIFIC candidate wins: a rule for one
 *     chosen user beats one for a chosen account, which beats one for an
 *     airline / bus operator / hotel (product_codes), which beats one for a
 *     single service, which beats an audience-specific rule, then a
 *     supplier-specific one, then a domestic/international one.
 *  4. Ceiling (§8.3, "a child can never out-configure its parent"): the
 *     value is capped at the most specific same-type rule of every tenant
 *     ABOVE the winning rule's owner.
 *  5. Floor: when the winner is not FyndMyTrip's (Master's) own rule,
 *     Master's most specific matching rule is added on top, so FyndMyTrip's
 *     margin is never lost to a partner's or agent's lower rule.
 *
 * Audiences: rules for the acting user's own audience (see audienceFor())
 * and 'all' are used first. Only when the chain has none of those does it
 * fall back to the legacy role string the booking controllers pass in
 * ('agent'/'sub_agent'/'b2c'), so every rule that existed before the
 * white_label/api_partner/staff/admin audiences were added keeps pricing
 * those users exactly as before until a rule for their audience is created.
 */
class MarkupService
{
    public function __construct(protected TenantService $tenantService) {}

    /**
     * @param  array{passenger_count?: int, origin?: string, destination?: string, is_international?: bool, supplier_code?: string, user?: ?User}  $context
     * @return array{gross_amount: string, markup_amount: string}
     */
    public function applyMarkup(Tenant $tenant, string $module, string $role, string $netAmount, array $context = []): array
    {
        $resolved = $this->resolve($tenant, $module, $role, $netAmount, $context);

        return [
            'gross_amount' => $resolved['gross_amount'],
            'markup_amount' => $resolved['markup_amount'],
        ] + (isset($resolved['group_pricing']) ? ['group_pricing' => $resolved['group_pricing']] : []);
    }

    /**
     * Same as applyMarkup() but also reports which rule won and whether a
     * parent's ceiling capped it — used by the margin preview endpoint.
     *
     * @return array{gross_amount: string, markup_amount: string, rule: ?MarkupRule, audience: string, value: ?string, capped: bool}
     */
    public function resolve(Tenant $tenant, string $module, string $role, string $netAmount, array $context = []): array
    {
        $net = BigDecimal::of($netAmount);
        $passengerCount = max(1, (int) ($context['passenger_count'] ?? 1));
        $user = array_key_exists('user', $context) ? $context['user'] : $this->actingUser();
        $audience = $this->audienceFor($user, $role);

        $ancestorIds = $this->tenantService->getAncestorIds($tenant); // near -> far
        $candidates = $this->candidates($ancestorIds, $tenant, $module, $role, $audience, $user, $context);

        $rule = null;
        $ownerIndex = null;

        foreach ($ancestorIds as $index => $id) {
            $best = $this->mostSpecific($candidates->where('tenant_id', $id), $audience);
            if ($best) {
                $rule = $best;
                $ownerIndex = $index;
                break;
            }
        }

        if ($rule === null) {
            return [
                'gross_amount' => (string) $net->toScale(2, RoundingMode::HALF_UP),
                'markup_amount' => '0.00',
                'rule' => null,
                'audience' => $audience,
                'value' => null,
                'capped' => false,
                'platform_markup' => '0.00',
            ];
        }

        $value = BigDecimal::of($rule->value());
        $capped = false;

        // Ceiling from every tenant strictly above the winning rule's owner.
        foreach (array_slice($ancestorIds, $ownerIndex + 1) as $id) {
            $sameType = $candidates->where('tenant_id', $id)->where('rule_type', $rule->rule_type);
            $cap = $this->mostSpecific($sameType, $audience);

            if ($cap && BigDecimal::of($cap->value())->isLessThan($value)) {
                $value = BigDecimal::of($cap->value());
                $capped = true;
            }
        }

        $markup = $this->amountFor($rule->rule_type, $value, $net, $passengerCount, $context, $rule);

        // FyndMyTrip's own margin always stays (Saravanan, 2026-12-02): when
        // a partner's or agent's rule wins, FyndMyTrip's (Master's) matching
        // rule is added on top, so a 0% partner rule can no longer sell at
        // supplier cost. The partner's markup is their own, added to it.
        $platform = BigDecimal::zero();
        $rootIndex = count($ancestorIds) - 1;
        if ($ownerIndex < $rootIndex) {
            $root = $this->mostSpecific($candidates->where('tenant_id', $ancestorIds[$rootIndex]), $audience);
            if ($root) {
                $platform = $this->amountFor($root->rule_type, BigDecimal::of($root->value()), $net, $passengerCount, $context, $root);
                $markup = $markup->plus($platform);
            }
        }

        // Group price (Admin → Group pricing): a group of N gets a saving
        // that comes out of this margin, never below the supplier's cost.
        // Holidays and visas apply theirs on the catalogue price instead.
        $group = null;
        if (empty($context['skip_group']) && ! in_array($module, \App\Domains\Pricing\Models\GroupPriceSlab::CATALOG_MODULES, true)) {
            $groupSize = (int) ($context['group_size'] ?? max($passengerCount, (int) ($context['share_booking_fee_over'] ?? 1)));
            $grouping = app(\App\Domains\Pricing\Services\GroupPricingService::class);
            $slab = $grouping->resolve($tenant, $module, $groupSize, [
                'user' => $user, 'role' => $role, 'is_international' => ! empty($context['is_international']),
                'travel_date' => $context['travel_date'] ?? null,
            ]);
            if ($slab) {
                $gross = $net->plus($markup);
                $saving = BigDecimal::of($grouping->discount($slab, (string) $gross->toScale(2, RoundingMode::HALF_UP), (string) $net, $passengerCount, $groupSize));
                if ($saving->isGreaterThan(BigDecimal::zero())) {
                    $markup = $markup->minus($saving);
                    $group = $grouping->describe($slab, (string) $saving->toScale(2, RoundingMode::HALF_UP), $groupSize, $context['currency'] ?? 'INR');
                }
            }
        }

        return [
            'gross_amount' => (string) $net->plus($markup)->toScale(2, RoundingMode::HALF_UP),
            'markup_amount' => (string) $markup->toScale(2, RoundingMode::HALF_UP),
        ] + ($group ? ['group_pricing' => $group] : []) + [
            'rule' => $rule,
            'audience' => $audience,
            'value' => (string) $value,
            'capped' => $capped,
            'platform_markup' => (string) $platform->toScale(2, RoundingMode::HALF_UP),
        ];
    }

    protected function amountFor(string $type, BigDecimal $value, BigDecimal $net, int $passengerCount, array $context, ?MarkupRule $rule = null): BigDecimal
    {
        // A per-traveller amount can differ by type (config child_amount / infant_amount, gaps-4,
        // like TripJack's markup by traveller type). Without them, or without the party's types
        // (search results price one adult), every traveller gets the rule's amount.
        if ($type === MarkupRule::TYPE_FLAT_PER_PAX && $rule && ! empty($context['pax_types'])
            && (isset($rule->config['child_amount']) || isset($rule->config['infant_amount']))) {
            $t = (array) $context['pax_types'];
            $child = BigDecimal::of((string) ($rule->config['child_amount'] ?? $value));
            $infant = BigDecimal::of((string) ($rule->config['infant_amount'] ?? $value));
            $adults = max(0, (int) ($t['adult'] ?? 0));

            return $value->multipliedBy($adults)->plus($child->multipliedBy(max(0, (int) ($t['child'] ?? 0))))
                ->plus($infant->multipliedBy(max(0, (int) ($t['infant'] ?? 0))));
        }

        return match ($type) {
            MarkupRule::TYPE_PERCENTAGE => $net->multipliedBy($value)->dividedBy(100, 4, RoundingMode::HALF_UP),
            // 'share_booking_fee_over' => N: a per-person display price
            // (flight results "per adult") carries 1/N of a once-per-booking
            // amount, so N people add up to what the booking is charged.
            MarkupRule::TYPE_FLAT_PER_PNR, MarkupRule::TYPE_FLAT_PER_DESTINATION => $value->dividedBy(max(1, (int) ($context['share_booking_fee_over'] ?? 1)), 4, RoundingMode::HALF_UP),
            MarkupRule::TYPE_FLAT_PER_PAX => $value->multipliedBy($passengerCount),
            default => BigDecimal::of('0.00'),
        };
    }

    /**
     * The fine-grained audience a user prices as. $legacyRole is the
     * controller's own agent/sub_agent/b2c classification, used for guests.
     */
    public function audienceFor(?User $user, string $legacyRole = MarkupRule::ROLE_B2C): string
    {
        if (! $user) {
            return in_array($legacyRole, MarkupRule::ROLES, true) ? $legacyRole : MarkupRule::ROLE_B2C;
        }

        return match ($user->role) {
            User::ROLE_SUPER_ADMIN, User::ROLE_STAFF => MarkupRule::ROLE_ADMIN,
            User::ROLE_PARTNER_ADMIN => MarkupRule::ROLE_WHITE_LABEL,
            User::ROLE_AGENT => MarkupRule::ROLE_AGENT,
            User::ROLE_SUB_AGENT => MarkupRule::ROLE_SUB_AGENT,
            User::ROLE_STAFF_USER => MarkupRule::ROLE_STAFF,
            User::ROLE_API_USER => MarkupRule::ROLE_API_PARTNER,
            default => MarkupRule::ROLE_B2C,
        };
    }

    /** The legacy role string the booking controllers pass for a user. */
    public function legacyRoleFor(?User $user): string
    {
        return match ($user?->role) {
            User::ROLE_AGENT, User::ROLE_PARTNER_ADMIN => MarkupRule::ROLE_AGENT,
            User::ROLE_SUB_AGENT => MarkupRule::ROLE_SUB_AGENT,
            default => MarkupRule::ROLE_B2C,
        };
    }

    protected function actingUser(): ?User
    {
        if (! app()->bound('request')) {
            return null;
        }

        try {
            $user = request()->user() ?? auth('sanctum')->user();
        } catch (\Throwable) {
            return null;
        }

        return $user instanceof User ? $user : null;
    }

    /** @return Collection<int, MarkupRule> */
    protected function candidates(array $ancestorIds, Tenant $tenant, string $module, string $role, string $audience, ?User $user, array $context): Collection
    {
        $roles = array_values(array_unique([$audience, $role, MarkupRule::ROLE_ALL]));

        $matching = MarkupRule::withoutTenantScope()
            ->whereIn('tenant_id', $ancestorIds)
            ->whereIn('module', [$module, MarkupRule::MODULE_ALL])
            ->whereIn('applies_to_role', $roles)
            ->where('is_active', true)
            // Seasonal rules only apply between their start and end dates.
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', now()))
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', now()))
            ->get()
            ->filter(fn (MarkupRule $r) => $this->matchesTarget($r, $tenant, $user)
                && $this->matchesDestination($r, $context)
                && $this->matchesScope($r, $context)
                && \App\Domains\Pricing\Services\ProductMatch::matches($r->product_codes, $context))
            ->values();

        if ($role === $audience) {
            return $matching;
        }

        // Rules written for this user's own audience (or 'all') take over
        // completely once any exist in the chain; the legacy agent/b2c rules
        // are only a fallback so pre-existing setups keep pricing the same.
        // Without this, e.g. an old "b2c · flights 6%" rule would beat a new
        // "Admins · all services 1%" rule just for naming a single service.
        $own = $matching->filter(fn (MarkupRule $r) => $r->applies_to_role !== $role)->values();

        return $own->isNotEmpty() ? $own : $matching;
    }

    protected function mostSpecific(Collection $rules, string $audience): ?MarkupRule
    {
        $best = null;
        $bestScore = -1;

        foreach ($rules as $rule) {
            $score = $this->specificity($rule, $audience);
            // Ties: the most recently created rule wins.
            if ($score > $bestScore || ($score === $bestScore && $rule->id > $best->id)) {
                $best = $rule;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /**
     * How narrowly a rule is scoped — picks between several matching rules
     * of the same tenant: user > account > airline/operator/hotel > service >
     * audience > supplier > domestic/international.
     */
    public function specificity(MarkupRule $rule, ?string $audience = null): int
    {
        $roleScore = match (true) {
            $rule->applies_to_role === MarkupRule::ROLE_ALL => 0,
            $audience !== null && $rule->applies_to_role === $audience => 8,
            default => 4, // matched through the legacy agent/sub_agent/b2c role
        };

        return ($rule->user_id !== null ? 128 : 0)
            + ($rule->target_tenant_id !== null ? 64 : 0)
            + (! empty($rule->product_codes) ? 32 : 0)
            + ($rule->module !== MarkupRule::MODULE_ALL ? 16 : 0)
            + $roleScore
            + ($rule->supplier_code !== null ? 2 : 0)
            + ($rule->booking_scope !== MarkupRule::SCOPE_BOTH ? 1 : 0);
    }

    protected function matchesTarget(MarkupRule $rule, Tenant $tenant, ?User $user): bool
    {
        if ($rule->user_id !== null && (int) $rule->user_id !== (int) $user?->id) {
            return false;
        }

        if ($rule->target_tenant_id !== null && (int) $rule->target_tenant_id !== (int) $tenant->id) {
            return false;
        }

        return true;
    }

    /**
     * Domestic/international + specific-supplier matching — applies to
     * every rule type. A rule left at booking_scope=both / no supplier_code
     * matches anything on that dimension.
     */
    protected function matchesScope(MarkupRule $rule, array $context): bool
    {
        if ($rule->booking_scope === MarkupRule::SCOPE_DOMESTIC && ! empty($context['is_international'])) {
            return false;
        }

        if ($rule->booking_scope === MarkupRule::SCOPE_INTERNATIONAL && empty($context['is_international'])) {
            return false;
        }

        if ($rule->supplier_code !== null) {
            $contextSupplier = strtoupper((string) ($context['supplier_code'] ?? ''));

            if ($contextSupplier === '' || strtoupper($rule->supplier_code) !== $contextSupplier) {
                return false;
            }
        }

        return true;
    }

    protected function matchesDestination(MarkupRule $rule, array $context): bool
    {
        if ($rule->rule_type !== MarkupRule::TYPE_FLAT_PER_DESTINATION) {
            return true;
        }

        $destination = strtoupper((string) ($context['destination'] ?? ''));
        $origin = strtoupper((string) ($context['origin'] ?? ''));

        if ($rule->destination && strtoupper($rule->destination) !== $destination) {
            return false;
        }

        if ($rule->origin && strtoupper($rule->origin) !== $origin) {
            return false;
        }

        // A flat_per_destination rule with neither origin nor destination
        // set never matches — it would otherwise silently behave like
        // flat_per_pnr, which is a distinct, explicitly-chosen type.
        return (bool) ($rule->destination || $rule->origin);
    }
}
