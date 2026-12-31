<?php

namespace App\Http\Controllers\Api;

use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Tenancy\Services\TenantContext;
use App\Http\Controllers\Controller;
use App\Domains\Holiday\Services\HolidayDestinations;
use Illuminate\Http\Request;

/**
 * The customer-facing (in-portal) package browsing/search endpoints —
 * separate from HolidayPackageController (the admin CRM) because the
 * filters, sort options, and visibility rules are different: any
 * authenticated user browses the shared *active* catalog (their own
 * tenant's packages plus the platform-wide ones), matching the filter set
 * on reference DMC sites (destination, package type, category, name
 * search, sort by price/name).
 *
 * Visibility follows the tenant_id-NULL-is-platform-wide convention plus
 * two opt-in distribution flags a tenant sets on their own packages
 * (HolidayPackageController): share_on_platform_site widens a tenant's
 * package to FyndMyTrip's own direct (no-tenant) storefront, and
 * share_with_network widens it to every tenant — which, since every
 * partner/agent/white-label/API/B2B consumer reads this same endpoint
 * under their own tenant context, is equivalent to "list it everywhere".
 */
class HolidayPackageSearchController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();

        $packages = HolidayPackage::query()
            ->where('status', HolidayPackage::STATUS_ACTIVE)
            ->where(fn ($q) => $this->scopeVisibleTo($q, $user))
            ->when($request->filled('destination_country'), fn ($q) => $q->where('destination_country', strtoupper($request->string('destination_country'))))
            ->when($request->filled('destination_city'), fn ($q) => $q->where('destination_city', $request->string('destination_city')))
            ->when($request->filled('package_type'), fn ($q) => $q->where('package_type', $request->string('package_type')))
            ->when($request->filled('booking_scope'), fn ($q) => $q->where('booking_scope', $request->string('booking_scope')))
            // A package's category reads "Type · themes" ("Honeymoon · Beach,
            // Family with Kids"), so a type or a theme matches anywhere in it.
            ->when($request->filled('category'), fn ($q) => $q->where('category', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $request->string('category'))).'%'))
            ->when($request->filled('q'), fn ($q) => $this->searchText($q, (string) $request->string('q')))
            ->when($request->filled('destination'), fn ($q) => ($d = HolidayDestinations::forText((string) $request->string('destination'))) ? HolidayDestinations::constrain($q, $d) : $q->whereRaw('1 = 0'))
            ->when($request->filled('fixed_departure'), fn ($q) => $q->where('is_fixed_departure', $request->boolean('fixed_departure')))
            // Search card (Dec 25): trip length ("4-6" nights, "10+") and hotel stars.
            ->when($this->nightsRange($request), fn ($q, array $r) => $q->whereBetween('duration_nights', $r))
            ->when($request->filled('hotel_category'), fn ($q) => $q->where('hotel_category', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $request->string('hotel_category'))).'%'))
            // Packages whose booking window has closed are no longer listed.
            ->where(fn ($q) => $q->whereNull('book_until')->orWhereDate('book_until', '>=', now()->toDateString()))
            ->when($this->travelWindow($request), function ($q, array $w) {
                [$from, $to] = $w;
                // Fixed departures: a departure on sale between the dates.
                // Other packages: travel period overlapping the dates.
                $q->where(function ($q) use ($from, $to) {
                    $q->where(function ($d) use ($from, $to) {
                        $d->where('pricing_mode', HolidayPackage::PRICING_DEPARTURES)
                            ->whereHas('rates', fn ($r) => $r->where('rate_type', \App\Domains\Holiday\Models\HolidayPackageRate::TYPE_DEPARTURE)
                                ->where('is_active', true)->where('stop_sale', false)
                                ->whereDate('start_date', '>=', $from)->whereDate('start_date', '<=', $to));
                    })->orWhere(function ($o) use ($from, $to) {
                        $o->where('pricing_mode', '!=', HolidayPackage::PRICING_DEPARTURES)
                            ->where(fn ($v) => $v->whereNull('valid_from')->orWhereDate('valid_from', '<=', $to))
                            ->where(fn ($v) => $v->whereNull('valid_to')->orWhereDate('valid_to', '>=', $from));
                    });
                });
            })
            ->when($request->string('sort') === 'price_low', fn ($q) => $q->orderBy('sell_price'))
            ->when($request->string('sort') === 'price_high', fn ($q) => $q->orderByDesc('sell_price'))
            ->when($request->string('sort') === 'name', fn ($q) => $q->orderBy('name'))
            // Default order: packages with a photo we can show first (a cover that needs a credit is
            // not shown, the card draws artwork), then newest.
            ->when(! $request->filled('sort'), fn ($q) => $q
                ->orderByRaw("exists (select 1 from holiday_package_media m where m.holiday_package_id = holiday_packages.id and m.url = holiday_packages.cover_image_url and m.caption like 'Photo: %')")
                ->orderByDesc('created_at'))
            ->with(['rates', 'priceTiers'])
            ->paginate(max(1, min(96, $request->integer('per_page', 12))));

        $packages->getCollection()->each(function (HolidayPackage $p) use ($request) {
            $this->presentPrices($request, $p, withTiers: false, listing: true);
            $this->hideCost($request, $p);
        });
        $this->addCardPhotos($packages->getCollection());

        return response()->json($packages);
    }

    /**
     * card_photo: the photo a package card shows. FyndMyTrip shows no photo that needs a credit
     * (gallery caption "Photo: ..., via Wikimedia Commons"), the same rule as the package page,
     * so the card takes the cover, or else the first gallery photo, that needs none. Null when every
     * photo needs a credit: the card then shows a drawing until the package gets its own photos.
     */
    private function addCardPhotos($packages): void
    {
        $ids = $packages->pluck('id')->all();
        if (! $ids) {
            return;
        }
        $media = \Illuminate\Support\Facades\DB::table('holiday_package_media')->whereIn('holiday_package_id', $ids)
            ->where('media_type', 'image')->orderBy('sort_order')->orderBy('id')
            ->get(['holiday_package_id', 'url', 'caption'])->groupBy('holiday_package_id');
        foreach ($packages as $p) {
            $rows = $media[$p->id] ?? collect();
            $credited = $rows->filter(fn ($m) => str_starts_with((string) $m->caption, 'Photo: '))->pluck('url')->all();
            $photo = collect([$p->cover_image_url])->merge($rows->pluck('url'))
                ->first(fn ($u) => $u && ! in_array($u, $credited, true));
            $p->setAttribute('card_photo', $photo);
        }
    }

    public function show(Request $request, string $slug)
    {
        $user = $request->user();

        $package = HolidayPackage::query()
            ->where('slug', $slug)
            ->where('status', HolidayPackage::STATUS_ACTIVE)
            ->where(fn ($q) => $this->scopeVisibleTo($q, $user))
            ->with(['itineraryDays', 'priceTiers', 'media', 'rates'])
            ->firstOrFail();

        $this->presentPrices($request, $package, withTiers: true, detail: true);
        $this->hideCost($request, $package);

        return response()->json(['data' => $package]);
    }

    /**
     * Filter facets for the browse page's dropdowns — "destinations need
     * to list in dropdown like country and location based. If they choose
     * international then show filter on international then country to
     * select... if domestic select then show the locations". Built from
     * whatever's actually in the visible catalog rather than a hardcoded
     * list, so it only ever offers choices that return real results, and
     * a newly-added package's country/city/category shows up here with no
     * code change.
     */
    public function filters(Request $request)
    {
        $user = $request->user();

        $base = HolidayPackage::query()
            ->where('status', HolidayPackage::STATUS_ACTIVE)
            ->where(fn ($q) => $this->scopeVisibleTo($q, $user));

        $domesticCities = (clone $base)
            ->where('booking_scope', HolidayPackage::SCOPE_DOMESTIC)
            ->whereNotNull('destination_city')
            ->distinct()
            ->orderBy('destination_city')
            ->pluck('destination_city');

        $internationalCountries = (clone $base)
            ->where('booking_scope', HolidayPackage::SCOPE_INTERNATIONAL)
            ->whereNotNull('destination_country')
            ->distinct()
            ->orderBy('destination_country')
            ->pluck('destination_country');

        $categories = self::packageTypes((clone $base)
            ->whereNotNull('category')
            ->distinct()
            ->pluck('category'));

        return response()->json([
            'domestic_cities' => $domesticCities,
            'international_countries' => $internationalCountries,
            'categories' => $categories,
        ]);
    }

    /**
     * The "Package types" dropdown: one clean entry per type. Stored
     * categories carry the type first and themes or places after a dot
     * ("Honeymoon · Beach, Family with Kids", "Tour · Argentina",
     * "City Breaks ·"), which listed as ~130 near-duplicate choices.
     */
    public static function packageTypes(iterable $raw): array
    {
        $types = [];
        foreach ($raw as $c) {
            $t = trim(preg_split('/\s*[·|]\s*/u', (string) $c)[0] ?? '');
            $t = trim($t, " \t,;-");
            if ($t === '') {
                continue;
            }
            // "City Break" and "City Breaks" are one type.
            $types[rtrim(mb_strtolower($t), 's')] ??= $t;
        }
        $out = array_values($types);
        natcasesort($out);

        return array_values($out);
    }

    /**
     * "Once customers enquired email need to go with details ... they
     * need to get complete package with contact details and all
     * information via email" — a public "email me this itinerary" action,
     * separate from booking (no travel date/travelers required). Sends
     * the full brochure — route, duration, category, inclusions/
     * exclusions, per-occupancy pricing, terms — plus the operating
     * tenant's own contact details, straight to whatever email the
     * customer gave. Like forgotPassword()/HolidayPackagePdfController,
     * this goes through Laravel's configured mail driver — currently
     * that means storage/logs/laravel.log until a real mail
     * gateway/notification config is wired up, at which point this starts
     * delivering for real with no code change here.
     */
    public function enquire(Request $request, string $slug)
    {
        $user = $request->user();

        $package = HolidayPackage::query()
            ->where('slug', $slug)
            ->where('status', HolidayPackage::STATUS_ACTIVE)
            ->where(fn ($q) => $this->scopeVisibleTo($q, $user))
            ->with(['itineraryDays', 'priceTiers', 'rates'])
            ->firstOrFail();
        $this->presentPrices($request, $package, withTiers: true, detail: true);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', \App\Support\Security\SafeText::PERSON],
            'email' => ['required', 'email', 'max:191'],
            'phone' => ['nullable', 'string', 'max:20'],
            'message' => ['nullable', 'string', 'max:1000'],
            // "Download itinerary" from the package page: the PDF goes by email too.
            'itinerary_pdf' => ['nullable', 'boolean'],
            // The separate, unticked "Send me deals and offers" box (DPDP Act).
            'marketing_consent' => ['nullable', 'boolean'],
        ]);
        app(\App\Domains\Marketing\Services\LeadRecorder::class)->record($request, \App\Domains\Marketing\Models\Lead::SOURCE_HOLIDAY_ITINERARY, $data, $package->name, $package->slug);
        $pdf = null;
        if ($request->boolean('itinerary_pdf')) {
            try {
                $pdf = app(HolidayPackagePdfController::class)->download($request, $slug)->getContent();
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $tenant = $package->tenant ?? (app(TenantContext::class)->get());
        $supportEmail = $tenant?->support_email ?? 'care@fyndmytrip.com';
        $supportPhone = $tenant?->support_phone ?? '9841811880';

        $lines = [];
        $lines[] = "Hi {$data['name']},";
        $lines[] = '';
        $lines[] = "Thank you for your interest in {$package->name}. Here are the full details".($pdf ? ', and the itinerary is attached as a PDF.' : '.');
        $lines[] = '';
        if ($route = $package->route_summary ?? $package->destination_city) {
            $lines[] = "Destinations: {$route}";
        }
        $lines[] = "Duration: {$package->duration_nights} nights / {$package->duration_days} days";
        $lines[] = 'Package type: '.ucfirst((string) $package->package_type).($package->category ? " · {$package->category}" : '');
        if ($package->hotel_category) {
            $lines[] = "Hotels: {$package->hotel_category}";
        }
        $lines[] = "Price: Starts from {$package->currency} ".number_format((float) ($package->from_price ?? $package->sell_price), 2).' per person';
        $lines[] = 'Taxes: GST'.($package->booking_scope === \App\Domains\Holiday\Models\HolidayPackage::SCOPE_INTERNATIONAL ? ' and TCS' : '').' extra';
        $lines[] = '';
        foreach (self::datedPriceLines($package) as $l) {
            $lines[] = $l;
        }

        if ($package->itineraryDays->count() > 0) {
            $lines[] = 'Day-wise itinerary:';
            foreach ($package->itineraryDays as $day) {
                $lines[] = "- Day {$day->day_number}: {$day->title}".($day->description ? ". {$day->description}" : '');
            }
            $lines[] = '';
        }

        if ($package->inclusions) {
            $lines[] = 'Inclusions:';
            foreach ($package->inclusions as $item) {
                $lines[] = "+ {$item}";
            }
            $lines[] = '';
        }

        if ($package->exclusions) {
            $lines[] = 'Exclusions:';
            foreach ($package->exclusions as $item) {
                $lines[] = "- {$item}";
            }
            $lines[] = '';
        }

        if ($package->priceTiers->count() > 0) {
            $lines[] = 'Pricing by occupancy:';
            foreach ($package->priceTiers as $tier) {
                $lines[] = "  {$tier->occupancy_type}: {$tier->currency} ".number_format((float) $tier->sell_price, 2).' per person';
            }
            $lines[] = '';
        }

        if ($package->terms) {
            $lines[] = 'Terms & conditions:';
            foreach ($package->terms as $term) {
                $lines[] = "- {$term}";
            }
            $lines[] = '';
        }

        $lines[] = "Ready to book, or have questions? Call us on {$supportPhone} or reply to {$supportEmail}.";

        // Kept in the CRM's holiday enquiries so the desk can follow up.
        \App\Domains\Holiday\Models\HolidayEnquiry::query()->create([
            'tenant_id' => $package->tenant_id ?? $tenant?->id,
            'holiday_package_id' => $package->id,
            'user_id' => $user?->id,
            'kind' => \App\Domains\Holiday\Models\HolidayEnquiry::KIND_DETAILS,
            'package_name' => $package->name,
            'name' => $data['name'], 'email' => $data['email'], 'phone' => $data['phone'] ?? null,
            'original_nights' => $package->duration_nights,
            'message' => $data['message'] ?? null,
        ]);

        try {
            \App\Domains\Notifications\Services\BrandedMail::send($data['email'], "Your requested details: {$package->name}", implode("\n", $lines), $tenant, [
                'event' => 'holiday_details',
                'heading' => $package->name,
                'reply_to' => $supportEmail,
                'cta' => ['label' => 'View the package', 'url' => \App\Domains\Notifications\Services\BrandedMail::siteUrl($tenant).'/packages/'.rawurlencode((string) $package->slug)],
                'attachments' => $pdf ? [['data' => $pdf, 'name' => $package->slug.'-itinerary.pdf', 'mime' => 'application/pdf']] : [],
            ]);
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['message' => ($pdf ? 'Itinerary sent to ' : 'Package details sent to ').$data['email'].'.']);
    }

    /**
     * "Explore by destination": the destinations that have packages this
     * viewer can see, each with a sharp photo of the place and its credit.
     */
    public function destinations(Request $request)
    {
        $user = $request->user();
        $visible = HolidayPackage::query()
            ->where('status', HolidayPackage::STATUS_ACTIVE)
            ->where(fn ($q) => $this->scopeVisibleTo($q, $user))
            ->where(fn ($q) => $q->whereNull('book_until')->orWhereDate('book_until', '>=', now()->toDateString()));

        return response()->json(['data' => HolidayDestinations::listFor($visible)]);
    }

    /**
     * Search text finds packages by name, city, route or category; a
     * destination name ("Kerala", "Thailand") finds every package there,
     * by its cities and country.
     */
    protected function searchText($query, string $text)
    {
        $text = trim($text);
        $d = HolidayDestinations::forText($text);

        return $query->where(function ($w) use ($text, $d) {
            $like = '%'.$text.'%';
            $w->where('name', 'like', $like)->orWhere('destination_city', 'like', $like)
                ->orWhere('route_summary', 'like', $like)->orWhere('category', 'like', $like);
            if ($d) {
                $w->orWhere(fn ($x) => HolidayDestinations::constrain($x, $d));
            }
        });
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<HolidayPackage>  $query
     */
    /** Whether this visitor may see the package (same rules as the list). */
    public function isVisibleTo(HolidayPackage $package, $user): bool
    {
        return HolidayPackage::query()->whereKey($package->id)->where(fn ($q) => $this->scopeVisibleTo($q, $user))->exists();
    }

    protected function scopeVisibleTo($query, $user)
    {
        // Guest (no logged-in user, no tenant context) browsing the public
        // storefront — same visibility a logged-in direct/no-tenant B2C
        // customer would get: the shared platform catalog plus anything a
        // tenant explicitly opted to show on the direct site or network-wide.
        if (! $user) {
            return $query->whereNull('tenant_id')
                ->orWhere('share_on_platform_site', true)
                ->orWhere('share_with_network', true);
        }

        return $query->whereNull('tenant_id')
            ->orWhere('tenant_id', $user->tenant_id)
            ->orWhere('share_with_network', true)
            ->when(is_null($user->tenant_id), fn ($q) => $q->orWhere('share_on_platform_site', true));
    }

    /**
     * Show the prices this viewer will actually be charged: every
     * occupancy type (children and infants get their own price even when
     * the package has no tier for them), with the viewer's own margin
     * rule applied per person — the same pricing the booking uses.
     */
    /**
     * Departures and month prices for the email and PDF, so a package with
     * dated prices never shows only its base price.
     *
     * @return list<string>
     */
    public static function datedPriceLines(HolidayPackage $package): array
    {
        $lines = [];
        $deps = collect($package->getAttribute('departures') ?? [])->where('available', true)->take(8);
        if ($deps->isNotEmpty()) {
            $lines[] = 'Departure dates:';
            foreach ($deps as $d) {
                $lines[] = '- '.\Illuminate\Support\Carbon::parse($d['date'])->format('d M Y').": {$package->currency} ".number_format((float) $d['price'], 2).' per person'
                    .($d['seats_left'] !== null ? " ({$d['seats_left']} seats left)" : '');
            }
            $lines[] = '';
        }
        $months = collect($package->getAttribute('price_calendar') ?? [])->filter(fn ($m) => $m['from_price'] !== null);
        if ($months->pluck('from_price')->unique()->count() > 1) {
            $lines[] = 'Price by month (per person from):';
            foreach ($months as $m) {
                $lines[] = "{$m['label']}: {$package->currency} ".number_format((float) $m['from_price'], 2);
            }
            $lines[] = '';
        }
        $offers = collect($package->getAttribute('group_offers') ?? []);
        if ($offers->isNotEmpty()) {
            $lines[] = 'Group offers: '.$offers->map(fn ($g) => "{$g['size_label']} {$g['offer']}")->implode('; ');
            $lines[] = '';
        }

        return $lines;
    }

    /**
     * Travel dates asked for in the search bar: travel_from / travel_to
     * (Y-m-d), or month=Y-m. Null when none (or not valid).
     *
     * @return array{0: string, 1: string}|null
     */
    protected function travelWindow(Request $request): ?array
    {
        $ok = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) !== false;
        $month = $request->input('month');
        if (is_string($month) && preg_match('/^(\d{4})-(\d{2})$/', $month, $m) && checkdate((int) $m[2], 1, (int) $m[1])) {
            $first = \Carbon\Carbon::create((int) $m[1], (int) $m[2], 1);

            return [max($first->toDateString(), now()->toDateString()), $first->copy()->endOfMonth()->toDateString()];
        }
        $from = $request->input('travel_from');
        $to = $request->input('travel_to');
        if (! $ok($from) && ! $ok($to)) {
            return null;
        }
        $from = $ok($from) ? $from : now()->toDateString();
        $to = $ok($to) ? $to : \Carbon\Carbon::parse($from)->addYears(2)->toDateString();

        return $from <= $to ? [$from, $to] : [$to, $from];
    }

    public function presentPrices(Request $request, HolidayPackage $package, bool $withTiers, bool $detail = false, bool $listing = false): void
    {
        $user = $request->user();
        $tenant = $user?->tenant ?? $request->attributes->get('resolved_tenant') ?? app(TenantContext::class)->get();
        $role = match ($user?->role) {
            \App\Models\User::ROLE_AGENT, \App\Models\User::ROLE_PARTNER_ADMIN => 'agent',
            \App\Models\User::ROLE_SUB_AGENT => 'sub_agent',
            default => 'b2c',
        };
        $context = [
            'passenger_count' => 1,
            'destination' => $package->destination_city ?? $package->route_summary,
            'is_international' => $package->booking_scope === HolidayPackage::SCOPE_INTERNATIONAL,
            'supplier_code' => $package->supplier_code,
            'user' => $user,
        ];
        $markup = app(\App\Domains\Suppliers\Services\MarkupService::class);
        $sell = fn (string $catalog) => $tenant
            ? $markup->applyMarkup($tenant, \App\Domains\Booking\Models\Booking::MODULE_HOLIDAY, $role, $catalog, $context)['gross_amount']
            : $catalog;

        // Prices on the chosen travel date (month / season / departure rate)
        // when the visitor gave one; the base price otherwise.
        $date = $request->input('travel_date');
        $date = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : null;
        $pricing = app(\App\Domains\Holiday\Services\HolidayPricing::class);
        $hasRates = $package->relationLoaded('rates') ? $package->rates->isNotEmpty() : $package->rates()->exists();

        $shownTiers = null;
        if ($withTiers) {
            $tiers = collect(\App\Domains\Holiday\Services\HolidayPricing::OCCUPANCIES)->map(function (string $occ) use ($package, $sell, $pricing, $date) {
                $price = $pricing->priceFor($package, $occ, $date);
                $existing = $package->priceTiers->firstWhere('occupancy_type', $occ);
                $tier = $existing ? clone $existing : new \App\Domains\Holiday\Models\HolidayPackagePriceTier;
                $tier->forceFill([
                    'occupancy_type' => $occ,
                    'age_label' => $price['age_label'],
                    'net_price' => $price['net_price'],
                    'sell_price' => $sell($price['sell_price']),
                    'currency' => $package->currency,
                ]);
                $tier->setAttribute('derived', $price['derived']);

                return $tier;
            });
            $shownTiers = $tiers->values();
        }

        $adult = $pricing->priceFor($package, \App\Domains\Holiday\Models\HolidayPackagePriceTier::OCC_ADULT_SHARING, $date);
        // Set last (with the tiers): the calendar, departures and from-price
        // read the base price and tiers, which must not hold date prices yet.
        $shownSell = $date ? $sell($adult['sell_price']) : $sell((string) $package->sell_price);
        $package->setAttribute('price_date', $date);
        $package->setAttribute('rate_label', $adult['rate_label']);
        $package->setAttribute('from_price', $hasRates ? $sell($pricing->fromPrice($package)) : $sell((string) $package->sell_price));
        if ($date) {
            $package->setAttribute('date_available', $pricing->unavailableReason($package, $date, 1) === null);
        }

        $offers = $tenant ? app(\App\Domains\Pricing\Services\GroupPricingService::class)->offers($tenant, \App\Domains\Booking\Models\Booking::MODULE_HOLIDAY, [
            'user' => $user, 'role' => $role, 'product_id' => $package->id,
            'is_international' => $context['is_international'], 'travel_date' => $date,
        ]) : collect();
        $package->setAttribute('group_offers', app(\App\Domains\Pricing\Services\GroupPricingService::class)->present($offers, $package->currency ?: 'INR'));

        if ($detail) {
            $package->setAttribute('price_calendar', $hasRates ? $pricing->calendar($package, $sell) : []);
            $package->setAttribute('departures', $pricing->departures($package, $sell));
        } elseif ($listing && $package->pricing_mode === HolidayPackage::PRICING_DEPARTURES) {
            // Result cards show the next few departures, like DMC listings.
            $all = $pricing->departures($package, $sell, 60);
            $open = array_values(array_filter($all, fn ($d) => $d['available']));
            $package->setAttribute('next_departures', array_slice($open ?: $all, 0, 4));
            $package->setAttribute('departure_count', count($open));
        }
        $package->setAttribute('booking_window', [
            'book_from' => $package->book_from?->toDateString(),
            'book_until' => $package->book_until?->toDateString(),
            'travel_from' => $package->valid_from?->toDateString(),
            'travel_until' => $package->valid_to?->toDateString(),
            'cutoff_days' => $package->booking_cutoff_days,
        ]);
        $package->setAttribute('sell_price', $shownSell);
        // Taxes added on top at checkout, shown next to the price ("+ 5% GST · + 2% TCS").
        $taxSvc = app(\App\Domains\Settings\Services\TaxService::class);
        $package->setAttribute('taxes', [
            'gst_rate' => $taxSvc->holidayGstRate(),
            'tcs_rate' => $package->booking_scope === \App\Domains\Holiday\Models\HolidayPackage::SCOPE_INTERNATIONAL ? $taxSvc->holidayTcsRate() : 0.0,
        ]);
        if ($shownTiers !== null) {
            $package->setRelation('priceTiers', $shownTiers);
        }
        // Rates are internal (net prices): the public sees the calendar above.
        $package->unsetRelation('rates');
    }

    /**
     * The public storefront shows the selling price only — never the
     * catalogue's net cost or markup %, which this open endpoint used to
     * return to anyone (signed in or not).
     */
    protected function hideCost(Request $request, HolidayPackage $package): void
    {
        if (\App\Http\Resources\BookingResource::canSeeMargin($request)) {
            return;
        }

        // The supplier's own price and page are ours to know, not the public's.
        $package->makeHidden(['net_price', 'markup_percent', 'source_price', 'source_currency', 'source_url', 'source_checked_at', 'supplier_package_ref', 'supplier_code', 'synced_at']);
        if ($package->relationLoaded('priceTiers')) {
            $package->priceTiers->each->makeHidden(['net_price', 'markup_percent']);
        }
    }

    /** "1-3", "4-6", "7-9", "10-13", "10+" or "14+" nights as [min, max]; null when not sent or not understood. */
    protected function nightsRange(Request $request): ?array
    {
        $v = trim((string) $request->string('nights'));
        if (preg_match('/^(\d{1,2})-(\d{1,2})$/', $v, $m) && (int) $m[1] <= (int) $m[2]) {
            return [(int) $m[1], (int) $m[2]];
        }
        if (preg_match('/^(\d{1,2})\+$/', $v, $m)) {
            return [(int) $m[1], 365];
        }

        return null;
    }
}
