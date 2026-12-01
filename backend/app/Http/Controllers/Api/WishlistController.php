<?php

namespace App\Http\Controllers\Api;

use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Reviews\Models\Review;
use App\Domains\Reviews\Models\WishlistItem;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Wishlist: save holiday packages, hotels and routes for later. Packages are
 * priced from the catalogue and re-checked daily (wishlist:check-prices); the
 * traveller gets an email when the price drops.
 */
class WishlistController extends Controller
{
    public const MODULES = ['holiday', 'hotel', 'flight_route', 'bus_route', 'activity', 'cruise', 'other'];

    public function index(Request $request)
    {
        $items = WishlistItem::query()->where('user_id', $request->user()->id)->latest()->get();
        $ratings = Review::query()->whereIn('subject_key', $items->pluck('subject_key'))->where('status', 'approved')
            ->selectRaw('subject_key, AVG(rating) a, COUNT(*) c')->groupBy('subject_key')->get()->keyBy('subject_key');

        return response()->json(['data' => $items->map(fn (WishlistItem $w) => $w->toApi() + [
            'rating' => isset($ratings[$w->subject_key]) ? round($ratings[$w->subject_key]->a, 1) : null,
            'reviews' => (int) ($ratings[$w->subject_key]->c ?? 0),
        ])]);
    }

    public function store(Request $request)
    {
        $u = $request->user();
        $d = $request->validate([
            'module' => ['required', Rule::in(self::MODULES)],
            'slug' => ['required_if:module,holiday', 'nullable', 'string', 'max:160'],
            'subject_key' => ['required_unless:module,holiday', 'nullable', 'string', 'max:160'],
            'title' => ['required_unless:module,holiday', 'nullable', 'string', 'max:200'],
            'subtitle' => ['nullable', 'string', 'max:200'],
            'url' => ['nullable', 'string', 'max:300', 'regex:/^\//'],
            'image_url' => ['nullable', 'url', 'max:500'],
            'price' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3'],
            'notify_price_drop' => ['nullable', 'boolean'],
        ]);
        if ($d['module'] === 'holiday') {
            $p = HolidayPackage::query()->where('slug', $d['slug'])->where('status', HolidayPackage::STATUS_ACTIVE)->firstOrFail();
            $d = [
                'subject_key' => 'holiday:'.$p->slug, 'title' => $p->name,
                'subtitle' => trim("{$p->duration_nights}N/{$p->duration_days}D · ".($p->route_summary ?: $p->destination_city), ' ·'),
                'url' => '/packages/'.$p->slug, 'image_url' => $p->cover_image_url, 'price' => $p->sell_price, 'currency' => $p->currency ?: 'INR',
            ] + $d;
        }
        $existing = WishlistItem::query()->where('user_id', $u->id)->where('subject_key', $d['subject_key'])->first();
        if ($existing) {
            return response()->json(['data' => $existing->toApi(), 'message' => 'Already in your wishlist.']);
        }
        abort_if(WishlistItem::query()->where('user_id', $u->id)->count() >= WishlistItem::MAX_PER_USER, 422, 'Your wishlist is full. Remove something first.');
        $w = WishlistItem::query()->create([
            'user_id' => $u->id, 'tenant_id' => $u->tenant_id, 'module' => $d['module'], 'subject_key' => $d['subject_key'],
            'title' => $d['title'], 'subtitle' => $d['subtitle'] ?? null, 'url' => $d['url'] ?? null, 'image_url' => $d['image_url'] ?? null,
            'price_at_save' => $d['price'] ?? null, 'last_price' => $d['price'] ?? null, 'currency' => strtoupper($d['currency'] ?? 'INR'),
            'notify_price_drop' => $d['notify_price_drop'] ?? true, 'last_checked_at' => now(),
        ]);

        return response()->json(['data' => $w->toApi(), 'message' => 'Saved to your wishlist.'], 201);
    }

    public function update(Request $request, int $id)
    {
        $w = WishlistItem::query()->where('user_id', $request->user()->id)->findOrFail($id);
        $w->fill($request->validate(['notify_price_drop' => ['required', 'boolean']]))->save();

        return response()->json(['data' => $w->toApi(), 'message' => $w->notify_price_drop ? 'We will email you when the price drops.' : 'Price alerts off.']);
    }

    public function destroy(Request $request, int $id)
    {
        WishlistItem::query()->where('user_id', $request->user()->id)->whereKey($id)->delete();

        return response()->json(['message' => 'Removed from your wishlist.']);
    }
}
