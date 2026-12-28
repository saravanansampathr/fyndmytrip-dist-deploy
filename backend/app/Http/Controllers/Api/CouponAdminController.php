<?php

namespace App\Http\Controllers\Api;

use App\Support\Security\UploadGuard;

use App\Domains\Cms\Models\ContentItem;
use App\Domains\Coupons\Models\Coupon;
use App\Domains\Coupons\Services\OfferBannerRenderer;
use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * CRM coupon management (Dec 22 2026): create coupon codes, make an offer banner for each from the
 * coupon itself (or a photo the team uploads), preview it, and publish it to the website. A
 * published coupon becomes an "offer" content item, so it shows in the Offers section of its
 * service page and in the home page offers, from the coupon's first day to its last.
 * Platform staff manage the main site's coupons; a partner admin manages their own site's.
 */
class CouponAdminController extends Controller
{
    public function index(Request $request)
    {
        $tid = $this->scope($request->user());
        $coupons = Coupon::query()->where('tenant_id', $tid)->withCount('redemptions')->orderByDesc('id')->get();
        $offers = ContentItem::query()->where('tenant_id', $tid)->where('type', 'offer')->whereNotNull('data')->get()
            ->keyBy(fn ($i) => (int) data_get($i->data, 'coupon_id'));

        return response()->json(['data' => $coupons->map(fn ($c) => $this->present($c, $offers[$c->id] ?? null)),
            'modules' => Tenant::ALL_MODULES, 'styles' => OfferBannerRenderer::STYLES]);
    }

    public function store(Request $request)
    {
        $tid = $this->scope($request->user());
        $d = $this->validated($request, $tid);
        $d['code'] = strtoupper($d['code'] ?? '') ?: $this->newCode($tid, $d);
        $c = Coupon::query()->create($d + ['tenant_id' => $tid]);

        return response()->json(['data' => $this->present($c->loadCount('redemptions'), null)], 201);
    }

    public function update(Request $request, Coupon $coupon)
    {
        $tid = $this->own($request, $coupon);
        $coupon->update($this->validated($request, $tid, $coupon));
        $offer = $this->offerFor($coupon);
        if ($offer) {
            // keep the published offer's dates and code in step with the coupon
            $offer->update(['starts_at' => $coupon->valid_from, 'ends_at' => $coupon->valid_to, 'is_active' => $offer->is_active && $coupon->status === Coupon::STATUS_ACTIVE,
                'data' => array_merge((array) $offer->data, ['coupon_code' => $coupon->code])]);
        }

        return response()->json(['data' => $this->present($coupon->loadCount('redemptions'), $offer)]);
    }

    public function destroy(Request $request, Coupon $coupon)
    {
        $this->own($request, $coupon);
        if ($coupon->redemptions()->exists()) {
            // used coupons stay for the booking records; stop them instead
            $coupon->update(['status' => Coupon::STATUS_PAUSED]);
            $this->offerFor($coupon)?->update(['is_active' => false]);

            return response()->json(['message' => 'This coupon was used on bookings, so it is paused and taken off the website instead of deleted.']);
        }
        $this->offerFor($coupon)?->delete();
        $coupon->delete();

        return response()->json(['message' => 'Removed.']);
    }

    /** Make a banner image (preview); nothing is published yet. */
    public function banner(Request $request, Coupon $coupon, OfferBannerRenderer $renderer)
    {
        $this->own($request, $coupon);
        $d = $request->validate([
            'style' => ['nullable', Rule::in(OfferBannerRenderer::STYLES)],
            'headline' => ['nullable', 'string', 'max:28'],
            'photo' => ['nullable', 'file', 'max:5120', 'mimes:jpg,jpeg,png,webp', UploadGuard::rule(UploadGuard::IMAGES)],
        ]);
        $style = $d['style'] ?? 'pink';
        abort_if($style === 'photo' && ! $request->hasFile('photo'), 422, 'Choose a photo for this look.');

        return response()->json(['data' => ['image_url' => $renderer->render($coupon, $style, $d['headline'] ?? null, $request->file('photo')?->getRealPath())]]);
    }

    /** Show the coupon on the website as an offer, with the banner chosen. */
    public function publish(Request $request, Coupon $coupon)
    {
        $tid = $this->own($request, $coupon);
        $d = $request->validate([
            'image_url' => ['required', 'string', 'max:500', 'regex:#^(https?://|/(?![/\\\\]))#'],
            'title' => ['nullable', 'string', 'max:191'],
            'body' => ['nullable', 'string', 'max:500'],
        ]);
        abort_unless($coupon->status === Coupon::STATUS_ACTIVE, 422, 'Make the coupon active before publishing it.');
        abort_if($coupon->valid_to && $coupon->valid_to->isPast(), 422, 'This coupon has already ended.');
        $mods = (array) $coupon->applicable_modules;
        $module = count($mods) === 1 ? $mods[0] : null;
        $path = ['flight' => '/flights', 'hotel' => '/hotels', 'bus' => '/buses', 'cab' => '/cabs', 'holiday' => '/packages', 'cruise' => '/cruises',
            'activity' => '/activities', 'insurance' => '/insurance', 'visa' => '/visa'][$module] ?? '/';
        $values = ['type' => 'offer', 'module' => $module, 'title' => $d['title'] ?? OfferBannerRenderer::headline($coupon),
            'body' => $d['body'] ?? ucfirst(OfferBannerRenderer::subline($coupon)), 'image_url' => $d['image_url'], 'link_url' => $path,
            'data' => ['coupon_id' => $coupon->id, 'coupon_code' => $coupon->code], 'starts_at' => $coupon->valid_from, 'ends_at' => $coupon->valid_to,
            'is_active' => true, 'updated_by' => $request->user()->id];
        $offer = $this->offerFor($coupon);
        $offer ? $offer->update($values) : $offer = ContentItem::query()->create($values + ['tenant_id' => $tid, 'sort_order' => 0]);

        return response()->json(['data' => $this->present($coupon->loadCount('redemptions'), $offer)]);
    }

    public function unpublish(Request $request, Coupon $coupon)
    {
        $this->own($request, $coupon);
        $offer = $this->offerFor($coupon);
        $offer?->update(['is_active' => false]);

        return response()->json(['data' => $this->present($coupon->loadCount('redemptions'), $offer)]);
    }

    private function validated(Request $request, ?int $tid, ?Coupon $coupon = null): array
    {
        $d = $request->validate([
            'code' => ['nullable', 'string', 'max:30', 'regex:/^[A-Za-z0-9_-]+$/', Rule::unique('coupons', 'code')->where('tenant_id', $tid)->ignore($coupon?->id)],
            'discount_type' => ['required', Rule::in([Coupon::DISCOUNT_FLAT, Coupon::DISCOUNT_PERCENTAGE])],
            'value' => ['required', 'numeric', 'gt:0', Rule::when($request->input('discount_type') === Coupon::DISCOUNT_PERCENTAGE, ['max:90'])],
            'min_booking_amount' => ['nullable', 'numeric', 'min:0'],
            'applicable_modules' => ['nullable', 'array'],
            'applicable_modules.*' => [Rule::in(Tenant::ALL_MODULES)],
            'max_uses_total' => ['nullable', 'integer', 'min:1'],
            'max_uses_per_user' => ['nullable', 'integer', 'min:1', 'max:100'],
            'valid_from' => ['required', 'date'],
            'valid_to' => ['required', 'date', 'after:valid_from'],
            'is_stackable_with_wallet' => ['nullable', 'boolean'],
            'status' => ['nullable', Rule::in([Coupon::STATUS_DRAFT, Coupon::STATUS_ACTIVE, Coupon::STATUS_PAUSED])],
        ]);
        if (isset($d['code'])) {
            $d['code'] = strtoupper($d['code']);
        }
        $d['applicable_modules'] = array_values($d['applicable_modules'] ?? []);
        $d['min_booking_amount'] = $d['min_booking_amount'] ?? 0;

        return $d;
    }

    /** A short readable code, e.g. FLY500 or HOL10, made unique. */
    private function newCode(?int $tid, array $d): string
    {
        $pre = ['flight' => 'FLY', 'hotel' => 'STAY', 'bus' => 'BUS', 'cab' => 'CAB', 'holiday' => 'HOL', 'insurance' => 'SAFE', 'visa' => 'VISA', 'cruise' => 'SAIL', 'activity' => 'FUN'][$d['applicable_modules'][0] ?? ''] ?? 'FMT';
        $base = $pre.(int) $d['value'];
        $code = $base;
        while (Coupon::query()->where('tenant_id', $tid)->where('code', $code)->exists()) {
            $code = $base.strtoupper(Str::random(3));
        }

        return $code;
    }

    private function offerFor(Coupon $c): ?ContentItem
    {
        return ContentItem::query()->where('tenant_id', $c->tenant_id)->where('type', 'offer')->get()
            ->first(fn ($i) => (int) data_get($i->data, 'coupon_id') === $c->id);
    }

    private function present(Coupon $c, ?ContentItem $offer): array
    {
        return [
            'id' => $c->id, 'code' => $c->code, 'discount_type' => $c->discount_type, 'value' => (float) $c->value,
            'min_booking_amount' => (float) $c->min_booking_amount, 'applicable_modules' => (array) $c->applicable_modules,
            'max_uses_total' => $c->max_uses_total, 'max_uses_per_user' => $c->max_uses_per_user,
            'valid_from' => $c->valid_from?->toDateString(), 'valid_to' => $c->valid_to?->toDateString(),
            'is_stackable_with_wallet' => (bool) $c->is_stackable_with_wallet, 'status' => $c->status, 'used' => (int) ($c->redemptions_count ?? 0),
            'headline' => OfferBannerRenderer::headline($c), 'subline' => OfferBannerRenderer::subline($c),
            'offer' => $offer ? ['id' => $offer->id, 'image_url' => $offer->image_url, 'is_live' => (bool) $offer->is_active, 'title' => $offer->title] : null,
        ];
    }

    private function scope(User $user): ?int
    {
        if ($user->isPlatformStaff()) {
            return null;
        }
        abort_unless($user->role === User::ROLE_PARTNER_ADMIN, 403, 'Only admins can manage coupons.');

        return $user->tenant_id;
    }

    private function own(Request $request, Coupon $coupon): ?int
    {
        $tid = $this->scope($request->user());
        abort_unless($coupon->tenant_id === $tid, 404);

        return $tid;
    }
}
