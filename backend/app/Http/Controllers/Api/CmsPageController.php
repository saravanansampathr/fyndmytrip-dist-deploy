<?php

namespace App\Http\Controllers\Api;

use App\Domains\Cms\Models\CmsPage;
use App\Domains\Cms\Services\LegalDetails;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Website pages admins edit themselves: privacy, terms, refund and
 * cancellation policy, disclaimer, about us, and any extra page. A
 * white-label partner can publish its own version; otherwise the
 * platform's page is shown. Company details on the legal pages are
 * {{tokens}} filled from LegalDetails, so they are entered once.
 */
class CmsPageController extends Controller
{
    /** Public: the published page for this site, or 404 (the website then shows its built-in page). */
    public function show(Request $request, string $slug)
    {
        $tenant = $request->attributes->get('resolved_tenant') ?? app(TenantContext::class)->get();
        $page = CmsPage::query()->where('slug', $slug)->where('is_published', true)
            ->where(fn ($q) => $q->where('tenant_id', $tenant?->id ?? 0)->orWhereNull('tenant_id'))
            ->orderByDesc('tenant_id')->first();

        abort_if(! $page, 404, 'Page not found.');

        return response()->json(['data' => [
            'slug' => $page->slug,
            'title' => $page->title,
            // Cleaned again: pages saved before the allow-list cleaner too.
            'body' => self::clean(LegalDetails::fill((string) $page->body, LegalDetails::tenantFor($tenant))),
            'meta_description' => $page->meta_description !== null
                ? html_entity_decode(LegalDetails::fill($page->meta_description, LegalDetails::tenantFor($tenant)), ENT_QUOTES) : null,
            'updated_at' => $page->updated_at?->toDateString(),
        ]]);
    }

    /** Admin list: saved pages plus the starter pages not yet saved. */
    public function index(Request $request)
    {
        $tenantId = $this->scopeTenantId($request->user());
        $saved = CmsPage::query()->where('tenant_id', $tenantId)->get()->keyBy('slug');
        $rows = [];

        foreach (config('cms_pages') as $slug => $starter) {
            $page = $saved->pull($slug);
            $rows[] = $this->row($slug, $page, $starter);
        }
        foreach ($saved as $slug => $page) {
            $rows[] = $this->row($slug, $page, null);
        }

        return response()->json(['data' => $rows]);
    }

    public function upsert(Request $request, string $slug)
    {
        $user = $request->user();
        $tenantId = $this->scopeTenantId($user);
        abort_unless(preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug), 422, 'Use lowercase letters, numbers and hyphens for the page address.');

        $data = $request->validate([
            'title' => ['required', 'string', 'max:191'],
            'body' => ['required', 'string', 'max:200000'],
            'meta_description' => ['nullable', 'string', 'max:300'],
            'is_published' => ['required', 'boolean'],
        ]);

        $page = CmsPage::query()->updateOrCreate(
            ['tenant_id' => $tenantId, 'slug' => $slug],
            array_merge($data, ['body' => self::clean($data['body']), 'updated_by' => $user->id]),
        );

        return response()->json(['data' => $this->row($slug, $page, config("cms_pages.{$slug}"))]);
    }

    public function destroy(Request $request, string $slug)
    {
        $tenantId = $this->scopeTenantId($request->user());
        CmsPage::query()->where('tenant_id', $tenantId)->where('slug', $slug)->delete();

        return response()->json(['message' => 'Page removed.']);
    }

    /** Admin: the company details the legal pages fill in, for this admin's site. */
    public function legalDetails(Request $request)
    {
        return response()->json(['data' => $this->detailsPayload($this->detailsTenant($request->user()))]);
    }

    public function saveLegalDetails(Request $request)
    {
        $tenant = $this->detailsTenant($request->user());
        abort_unless($tenant, 422, 'The platform company record is missing.');
        $data = $request->validate([
            'legal_name' => ['nullable', 'string', 'max:255'],
            'business_address' => ['nullable', 'string', 'max:2000'],
            'business_registration_no' => ['nullable', 'string', 'max:100'],
            'support_email' => ['nullable', 'email', 'max:191'],
            'support_phone' => ['nullable', 'string', 'max:30'],
            'cin' => ['nullable', 'string', 'max:30'],
            'grievance_name' => ['nullable', 'string', 'max:191'],
            'grievance_designation' => ['nullable', 'string', 'max:191'],
            'grievance_email' => ['nullable', 'email', 'max:191'],
            'grievance_phone' => ['nullable', 'string', 'max:30'],
            'privacy_email' => ['nullable', 'email', 'max:191'],
        ]);

        // GSTIN must be real and carry the PAN; locked for the partner once verified (gaps-4).
        \App\Domains\Tenancy\Support\TaxIdentityGuard::check($request->user(), $tenant, $data);

        $columns = [];
        foreach (['legal_name', 'business_address', 'business_registration_no', 'support_email', 'support_phone'] as $f) {
            if (array_key_exists($f, $data)) {
                $columns[$f] = $data[$f] === null || trim($data[$f]) === '' ? null : trim($data[$f]);
            }
        }
        $legal = (array) ($tenant->config['legal'] ?? []);
        foreach (LegalDetails::CONFIG_FIELDS as $f) {
            if (array_key_exists($f, $data)) {
                $legal[$f] = trim((string) $data[$f]);
            }
        }
        $config = $tenant->config ?? [];
        $config['legal'] = $legal;
        $tenant->update($columns + ['config' => $config]);

        return response()->json(['data' => $this->detailsPayload($tenant->fresh())]);
    }

    protected function detailsPayload(?Tenant $tenant): array
    {
        $values = LegalDetails::values($tenant);

        return [
            'fields' => LegalDetails::editable($tenant),
            // What each {{token}} shows today, for the editor's preview.
            'values' => collect($values)->map(fn ($v, $k) => $v !== '' ? $v : '['.LegalDetails::TOKENS[$k].']')->all(),
            'tokens' => LegalDetails::TOKENS,
            'missing' => LegalDetails::missing($tenant),
        ];
    }

    /** Platform staff fill the platform's details; a partner admin fills its own site's. */
    protected function detailsTenant(User $user): ?Tenant
    {
        $tenantId = $this->scopeTenantId($user);

        return $tenantId === null ? LegalDetails::master() : Tenant::query()->find($tenantId);
    }

    /** Strips scripts and inline event handlers so a page can't run code on the site. */
    public static function clean(string $html): string
    {
        // Allow-list cleaner: see App\Support\Security\HtmlSanitizer.
        return \App\Support\Security\HtmlSanitizer::clean($html);
    }

    protected function row(string $slug, ?CmsPage $page, ?array $starter): array
    {
        return [
            'slug' => $slug,
            'title' => $page->title ?? $starter['title'] ?? $slug,
            'body' => $page->body ?? $starter['body'] ?? '',
            // FyndMyTrip's own text, so an admin can go back to it.
            'starter_body' => $starter['body'] ?? null,
            'meta_description' => $page?->meta_description ?? $starter['meta_description'] ?? null,
            'is_published' => (bool) ($page?->is_published),
            'is_saved' => (bool) $page,
            'is_starter' => $starter !== null,
            'updated_at' => $page?->updated_at?->toIso8601String(),
        ];
    }

    /** Platform staff edit the platform pages; a partner admin edits their own site's. */
    protected function scopeTenantId(User $user): ?int
    {
        if ($user->isPlatformStaff()) {
            return null;
        }
        abort_unless($user->role === User::ROLE_PARTNER_ADMIN, 403, 'Only admins can edit website pages.');

        return $user->tenant_id;
    }
}
