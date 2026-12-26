<?php

namespace App\Http\Controllers\Api;

use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Google Analytics, Google Ads, Google Tag Manager and Meta (Facebook)
 * Pixel IDs, per website. Only IDs are stored (never script code). The
 * website (frontend/fmt-tracking.js) and the storefront load the standard tag
 * for each ID they are given, and report page views, searches, checkout,
 * enquiries and paid bookings.
 *
 * ask_consent (default on): tags load only after the visitor accepts them in
 * the cookie banner, as the Cookie Policy promises. A site that turns it off
 * takes on its own consent duty.
 */
class MarketingTagsController extends Controller
{
    public const RULES = [
        'ga4_id' => ['nullable', 'regex:/^G-[A-Z0-9]{4,15}$/'],
        'gtm_id' => ['nullable', 'regex:/^GTM-[A-Z0-9]{4,10}$/'],
        'google_ads_id' => ['nullable', 'regex:/^AW-\d{6,12}$/'],
        'google_ads_purchase_label' => ['nullable', 'regex:/^[A-Za-z0-9_-]{4,40}$/'],
        'google_ads_lead_label' => ['nullable', 'regex:/^[A-Za-z0-9_-]{4,40}$/'],
        'meta_pixel_id' => ['nullable', 'regex:/^\d{10,20}$/'],
        'ask_consent' => ['nullable', 'boolean'],
    ];

    /** The ID fields (everything but the consent switch). */
    public const IDS = ['ga4_id', 'gtm_id', 'google_ads_id', 'google_ads_purchase_label', 'google_ads_lead_label', 'meta_pixel_id'];

    public function show(Request $request)
    {
        $t = $this->tenant($request);

        $saved = (array) (($t->config ?? [])['marketing'] ?? []);
        $data = array_merge(array_fill_keys(self::IDS, null), $saved);
        $data['ask_consent'] = (bool) ($saved['ask_consent'] ?? true);

        return response()->json(['data' => $data, 'tenant' => ['id' => $t->id, 'name' => $t->name], 'live' => self::forSite($t)]);
    }

    public function update(Request $request)
    {
        $t = $this->tenant($request);
        $d = $request->validate(self::RULES, ['regex' => 'This does not look like a valid ID. Copy it exactly from the provider.']);
        $config = $t->config ?? [];
        $ids = array_intersect_key($d, array_flip(self::IDS));
        $config['marketing'] = array_filter(array_map(fn ($v) => $v ? trim($v) : null, $ids));
        if ($config['marketing']) {
            $config['marketing']['ask_consent'] = (bool) ($d['ask_consent'] ?? ($t->config['marketing']['ask_consent'] ?? true));
        }
        $t->forceFill(['config' => $config])->save();

        return response()->json(['data' => $config['marketing'], 'message' => 'Saved. Your website loads these tags from the next page visit.']);
    }

    /** Staff edit the main site (or any site with ?tenant_id); a partner edits their own. */
    protected function tenant(Request $request): Tenant
    {
        $u = $request->user();
        if ($u->isPlatformStaff()) {
            return $request->input('tenant_id') ? Tenant::query()->findOrFail($request->input('tenant_id')) : $u->tenant;
        }
        abort_unless($u->role === User::ROLE_PARTNER_ADMIN, 403);
        $id = (int) ($request->input('tenant_id') ?: $u->tenant_id);
        abort_unless($id === $u->tenant_id || in_array($id, app(TenantService::class)->getDescendantIdsRobust($u->tenant), true), 403);

        return Tenant::query()->findOrFail($id);
    }

    /** What the website needs: the nearest site in the chain that set tags (with its consent switch). */
    public static function forSite(?Tenant $tenant): array
    {
        $t = $tenant;
        while ($t) {
            $saved = (array) (($t->config ?? [])['marketing'] ?? []);
            $m = array_filter(array_intersect_key($saved, array_flip(self::IDS)));
            if ($m) {
                $m['ask_consent'] = (bool) ($saved['ask_consent'] ?? true);

                return $m;
            }
            $t = $t->parent;
        }

        return [];
    }
}
