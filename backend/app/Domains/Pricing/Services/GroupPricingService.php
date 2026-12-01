<?php

namespace App\Domains\Pricing\Services;

use App\Domains\Pricing\Models\GroupPriceSlab;
use App\Domains\Suppliers\Models\MarkupRule;
use App\Domains\Suppliers\Services\MarkupService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Finds and applies the group price (GroupPriceSlab) for a booking.
 *
 * Which slab: every active slab in the booking account's chain (self,
 * parent, …, Master) for this service (or all services), this audience
 * (or all), this product (or any), the booking/travel dates and the
 * domestic/international scope, whose size range holds the group. The
 * NEAREST account with a match wins; inside it a product slab beats a
 * service slab beats an all-services slab, then the newest.
 */
class GroupPricingService
{
    public function __construct(protected TenantService $tenants) {}

    /**
     * @param  array{user?: ?User, role?: string, product_id?: ?int, is_international?: bool, travel_date?: ?string}  $ctx
     */
    public function resolve(Tenant $tenant, string $module, int $groupSize, array $ctx = []): ?GroupPriceSlab
    {
        if ($groupSize < 2) {
            return null;
        }

        foreach ($this->candidates($tenant, $module, $ctx) as $tenantSlabs) {
            $fit = $tenantSlabs->filter(fn (GroupPriceSlab $s) => $groupSize >= $s->min_pax && ($s->max_pax === null || $groupSize <= $s->max_pax));
            if ($fit->isNotEmpty()) {
                return $fit->sortByDesc(fn (GroupPriceSlab $s) => [$this->specificity($s), $s->min_pax, $s->id])->first();
            }
        }

        return null;
    }

    /**
     * All slabs the viewer could reach for this service/product, from the
     * nearest account that has any — shown as "group offers".
     *
     * @return Collection<int, GroupPriceSlab>
     */
    public function offers(Tenant $tenant, string $module, array $ctx = []): Collection
    {
        foreach ($this->candidates($tenant, $module, $ctx) as $tenantSlabs) {
            if ($tenantSlabs->isNotEmpty()) {
                // One slab per size range: the most specific.
                return $tenantSlabs->groupBy(fn ($s) => $s->min_pax.'-'.$s->max_pax)
                    ->map(fn ($g) => $g->sortByDesc(fn ($s) => [$this->specificity($s), $s->id])->first())
                    ->sortBy('min_pax')->values();
            }
        }

        return collect();
    }

    /**
     * Saving on $base for a group: never below $floor (supplier cost).
     *
     * $paxPriced is how many travellers $base is for (1 when a per-person
     * price is shown in results, the whole party at booking); $groupSize
     * is the party size the slab was chosen for.
     */
    public function discount(GroupPriceSlab $slab, string $base, string $floor, int $paxPriced, int $groupSize): string
    {
        $base = BigDecimal::of($base);
        $value = BigDecimal::of((string) $slab->value);
        $paxPriced = max(1, $paxPriced);
        $share = BigDecimal::of($paxPriced)->dividedBy(max(1, $groupSize), 6, RoundingMode::HALF_UP);

        $off = match ($slab->price_type) {
            GroupPriceSlab::TYPE_PERCENT => $base->multipliedBy($value)->dividedBy(100, 4, RoundingMode::HALF_UP),
            GroupPriceSlab::TYPE_FLAT_PER_PAX => $value->multipliedBy($paxPriced),
            GroupPriceSlab::TYPE_FLAT_TOTAL => $value->multipliedBy($share),
            GroupPriceSlab::TYPE_FIXED_PER_PAX => $base->minus($value->multipliedBy($paxPriced)),
            GroupPriceSlab::TYPE_FIXED_TOTAL => $base->minus($value->multipliedBy($share)),
            default => BigDecimal::zero(),
        };

        $max = $base->minus(BigDecimal::of($floor));
        if ($off->isGreaterThan($max)) {
            $off = $max;
        }
        if ($off->isNegative()) {
            $off = BigDecimal::zero();
        }

        return (string) $off->toScale(2, RoundingMode::HALF_UP);
    }

    /** What a booking stores (metadata.group_pricing) and shows: "Group price 10–19 travellers: you save ₹X". */
    public function describe(GroupPriceSlab $slab, string $saving, int $groupSize, string $currency = 'INR'): array
    {
        return [
            'slab_id' => $slab->id,
            'name' => $slab->name,
            'size_label' => $slab->sizeLabel(),
            'offer' => $slab->offerLabel($currency),
            'group_size' => $groupSize,
            'saving' => $saving,
        ];
    }

    /** Public view of a slab list. */
    public function present(Collection $slabs, string $currency = 'INR'): array
    {
        return $slabs->map(fn (GroupPriceSlab $s) => [
            'id' => $s->id,
            'name' => $s->name,
            'min_pax' => $s->min_pax,
            'max_pax' => $s->max_pax,
            'size_label' => $s->sizeLabel(),
            'offer' => $s->offerLabel($currency),
            'price_type' => $s->price_type,
            'value' => (string) $s->value,
        ])->values()->all();
    }

    /** @return iterable<int, Collection<int, GroupPriceSlab>> near -> far, one collection per account */
    protected function candidates(Tenant $tenant, string $module, array $ctx): iterable
    {
        $user = array_key_exists('user', $ctx) ? $ctx['user'] : null;
        $markup = app(MarkupService::class);
        $legacy = $ctx['role'] ?? $markup->legacyRoleFor($user);
        $roles = array_values(array_unique([$markup->audienceFor($user, $legacy), $legacy, MarkupRule::ROLE_ALL]));
        $ancestors = $this->tenants->getAncestorIds($tenant);
        $travel = ! empty($ctx['travel_date']) ? Carbon::parse($ctx['travel_date'])->toDateString() : null;
        $productId = $ctx['product_id'] ?? null;
        $intl = ! empty($ctx['is_international']);

        $all = GroupPriceSlab::query()
            ->whereIn('tenant_id', $ancestors)
            ->whereIn('module', [$module, GroupPriceSlab::MODULE_ALL])
            ->whereIn('applies_to_role', $roles)
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', now()))
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', now()))
            ->get()
            ->filter(function (GroupPriceSlab $s) use ($productId, $intl, $travel, $module) {
                if ($s->product_id !== null && (int) $s->product_id !== (int) $productId) {
                    return false;
                }
                if ($s->booking_scope === MarkupRule::SCOPE_DOMESTIC && $intl) {
                    return false;
                }
                if ($s->booking_scope === MarkupRule::SCOPE_INTERNATIONAL && ! $intl) {
                    return false;
                }
                if ($travel && $s->travel_from && $travel < $s->travel_from->toDateString()) {
                    return false;
                }
                if ($travel && $s->travel_until && $travel > $s->travel_until->toDateString()) {
                    return false;
                }
                // A set price only makes sense where we set the price.
                if (in_array($s->price_type, [GroupPriceSlab::TYPE_FIXED_PER_PAX, GroupPriceSlab::TYPE_FIXED_TOTAL], true)
                    && ! in_array($module, GroupPriceSlab::CATALOG_MODULES, true)) {
                    return false;
                }

                return true;
            });

        foreach ($ancestors as $id) {
            yield $all->where('tenant_id', $id)->values();
        }
    }

    protected function specificity(GroupPriceSlab $s): int
    {
        return ($s->product_id !== null ? 4 : 0) + ($s->module !== GroupPriceSlab::MODULE_ALL ? 2 : 0) + ($s->applies_to_role !== MarkupRule::ROLE_ALL ? 1 : 0);
    }
}
