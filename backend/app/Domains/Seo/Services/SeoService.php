<?php

namespace App\Domains\Seo\Services;

use App\Domains\Cms\Models\CmsPage;
use App\Domains\Cms\Models\ContentItem;
use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Reviews\Models\Review;
use App\Domains\Settings\Services\SiteControls;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantService;
use App\Domains\Visa\Models\VisaProduct;
use App\Http\Controllers\Api\HolidayPackageSearchController;
use App\Support\PdfBranding;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Search-engine data for the public website, built from live data: one
 * title, description, headline, crawlable text, image and schema.org
 * structured data per page, for whichever site (the main site or a
 * white-label partner's) the visitor is on.
 *
 * The website's seo.php asks for this on the first load of a page and puts
 * it in the HTML head (search engines read it without running the app); the
 * portal asks again on each in-app page change so the tab title, canonical
 * link and share tags always match the page shown.
 *
 * Pages handled here are the ones whose content lives in the database:
 *   /packages/{slug}                holiday package
 *   /packages                       holiday hub (adds destination links)
 *   /holidays/{place}-tour-packages holidays to one destination
 *   /visa                           visa hub (adds country links)
 *   /visa/{country}-visa            visas for one country
 *   CMS pages (/about-us, /privacy-policy, …) and /contact-us
 * Fixed pages (home, services, flight/bus/hotel routes) come from the
 * website build (tools/seo/seo_data.py); admins can override any page's
 * title and description in Website content → SEO.
 *
 * Only facts from the catalogue are used. Nothing is invented: no ratings
 * without approved reviews, no prices other than what the visitor pays.
 */
class SeoService
{
    public const HOLIDAY_SUFFIX = '-tour-packages';

    public const VISA_SUFFIX = '-visa';

    public const CMS_PAGES = ['about-us', 'privacy-policy', 'terms-and-conditions', 'refund-policy', 'cancellation-policy', 'disclaimer', 'cookie-policy', 'grievance-redressal'];

    protected ?Request $request = null;

    public function __construct(protected SiteControls $controls) {}

    /** The request whose site and visitor prices apply (for the guest price). */
    public function forRequest(Request $request): static
    {
        $this->request = $request;

        return $this;
    }

    public static function brand(?string $name): string
    {
        $n = trim((string) preg_replace('/\s*\((master|default)\)\s*$/i', '', (string) $name));

        return $n !== '' ? $n : 'FyndMyTrip';
    }

    public static function slug(string $text): string
    {
        return trim((string) preg_replace('/-+/', '-', (string) preg_replace('/[^a-z0-9]+/', '-', Str::lower(Str::ascii($text)))), '-');
    }

    /** "Description text" cut on a word boundary to fit a search result snippet. */
    /**
     * "<first form that fits> | Brand": search results show about 60
     * characters, so the longest form that keeps the whole title within
     * $max wins; the last form is cut at a word if none fits.
     */
    public static function fitTitle(array $forms, string $brand, int $max = 75): string
    {
        $tail = ' | '.$brand;
        foreach ($forms as $f) {
            if (mb_strlen($f.$tail) <= $max) {
                return $f.$tail;
            }
        }

        return self::clip((string) end($forms), max(30, $max - mb_strlen($tail))).$tail;
    }

    /** "Thailand Tourist" → "Thailand Tourist visa"; "… E-Visa" stays as it is. */
    public static function visaLabel(string $label): string
    {
        return preg_match('/visa\b/i', $label) ? $label : $label.' visa';
    }

    public static function clip(string $text, int $max = 158): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags($text)));
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max - 1);
        $sp = mb_strrpos($cut, ' ');

        return rtrim(mb_substr($cut, 0, $sp > $max * 0.6 ? $sp : $max - 1), " ,.;:-–").'…';
    }

    public static function money(string|float|int|null $amount, ?string $currency): ?string
    {
        if ($amount === null || (float) $amount <= 0) {
            return null;
        }
        $cur = strtoupper($currency ?: 'INR');
        $sym = ['INR' => '₹', 'USD' => '$', 'EUR' => '€', 'GBP' => '£', 'AED' => 'AED ', 'SGD' => 'S$', 'AUD' => 'A$'][$cur] ?? $cur.' ';

        return $sym.number_format((float) $amount, 0, '.', ',');
    }

    public static function countryName(?string $code): ?string
    {
        $code = strtoupper((string) $code);

        return $code !== '' ? (config('countries')[$code] ?? null) : null;
    }

    // ------------------------------------------------------------------
    // Site

    /** Name, address, contact and services of the site being visited. */
    public function site(?Tenant $tenant): array
    {
        $master = ! $tenant || $tenant->type === Tenant::TYPE_MASTER;
        $origin = $master
            ? (config('services.platform.site_url') ?: config('app.frontend_url'))
            : PdfBranding::siteUrl($tenant);
        $origin = rtrim((string) ($origin ?: config('app.frontend_url')), '/');
        $modules = $tenant
            ? array_values(array_filter(Tenant::ALL_MODULES, fn ($m) => $this->controls->moduleEnabled($tenant, $m)))
            : Tenant::ALL_MODULES;
        $social = array_values(array_filter(
            (array) PdfBranding::socialLinks($tenant),
            fn ($u) => is_string($u) && preg_match('#^https://#', $u)
        ));

        return [
            'name' => self::brand($tenant?->name ?: config('app.name')),
            'origin' => $origin,
            'host' => (string) parse_url($origin, PHP_URL_HOST),
            'is_partner' => ! $master,
            // A partner without its own logo must not show ours.
            'logo' => $tenant?->logo_url ?: ($master ? $origin.'/logo.png' : null),
            'email' => $tenant?->support_email ?: null,
            'phone' => $tenant?->support_phone ?: null,
            'address' => $tenant?->business_address ? trim(strip_tags((string) $tenant->business_address)) : null,
            'social' => $social,
            'modules' => $modules,
            'indexable' => (bool) config('seo.allow_indexing') && (! $tenant || $tenant->isActive()),
        ];
    }

    /** The schema.org organisation node for a site. */
    public function organization(array $site): array
    {
        return array_filter([
            '@type' => 'TravelAgency',
            '@id' => $site['origin'].'/#org',
            'name' => $site['name'],
            'url' => $site['origin'].'/',
            'logo' => $site['logo'],
            'image' => $site['logo'],
            'email' => $site['email'],
            'telephone' => $site['phone'],
            'address' => $site['address']
                ? ['@type' => 'PostalAddress', 'streetAddress' => $site['address']]
                : ($site['is_partner'] ? null : ['@type' => 'PostalAddress', 'addressLocality' => 'Chennai', 'addressRegion' => 'Tamil Nadu', 'addressCountry' => 'IN']),
            'sameAs' => $site['social'] ?: null,
            'contactPoint' => ($site['phone'] || $site['email']) ? array_filter([
                '@type' => 'ContactPoint', 'contactType' => 'customer service',
                'telephone' => $site['phone'], 'email' => $site['email'], 'availableLanguage' => 'English',
            ]) : null,
        ]);
    }

    /** Title/description an admin set for this path in Website content → SEO. */
    public function override(?Tenant $tenant, string $path): ?array
    {
        $chain = $tenant ? app(TenantService::class)->getAncestorIds($tenant) : [];
        foreach (array_merge($chain, [null]) as $tid) {
            $items = ContentItem::query()->live()->where('type', 'seo')->where('tenant_id', $tid)
                ->orderBy('sort_order')->orderByDesc('id')->get();
            if ($items->isEmpty()) {
                continue;
            }
            $hit = $items->first(fn ($i) => (rtrim((string) data_get($i->data, 'path'), '/') ?: '/') === $path);

            return $hit ? array_filter([
                'title' => data_get($hit->data, 'meta_title') ?: $hit->title,
                'description' => data_get($hit->data, 'meta_description'),
            ]) ?: null : null;
        }

        return null;
    }

    // ------------------------------------------------------------------
    // Pages

    /**
     * Page data for a path, or null when the path is not one of the
     * database-driven pages (the website then uses its own fixed data).
     */
    public function page(?Tenant $tenant, string $path): ?array
    {
        $site = $this->site($tenant);
        $sells = fn (string $m) => in_array($m, $site['modules'], true);

        if (preg_match('#^/packages/([a-z0-9][a-z0-9-]{0,190})$#', $path, $m)) {
            return $sells('holiday') ? $this->packagePage($site, $m[1]) : $this->missing();
        }
        if ($path === '/packages') {
            return $sells('holiday') ? $this->holidayHub($site) : null;
        }
        if (preg_match('#^/holidays/([a-z0-9][a-z0-9-]{0,120})'.self::HOLIDAY_SUFFIX.'$#', $path, $m)) {
            return $sells('holiday') ? $this->destinationPage($site, $m[1]) : $this->missing();
        }
        if ($path === '/holidays') {
            return ['status' => 301, 'redirect' => '/packages'];
        }
        if ($path === '/visa') {
            return $sells('visa') ? $this->visaHub($site) : null;
        }
        if (preg_match('#^/visa/([a-z0-9][a-z0-9-]{0,120})'.self::VISA_SUFFIX.'$#', $path, $m)) {
            return $sells('visa') ? $this->visaPage($site, $m[1]) : $this->missing();
        }
        if ($path === '/contact-us') {
            return $this->contactPage($site);
        }
        if (in_array(ltrim($path, '/'), self::CMS_PAGES, true)) {
            return $this->cmsPage($tenant, $site, ltrim($path, '/'));
        }

        return null;
    }

    protected function missing(): array
    {
        return ['status' => 404, 'title' => 'Page not found', 'description' => 'This page is no longer available.', 'robots' => 'noindex, follow'];
    }

    /** Packages a guest on this site can see and book (same rule as the package list). */
    protected function packages(): \Illuminate\Database\Eloquent\Builder
    {
        return HolidayPackage::query()
            ->where('status', HolidayPackage::STATUS_ACTIVE)
            ->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('share_on_platform_site', true)->orWhere('share_with_network', true))
            ->where(fn ($q) => $q->whereNull('book_until')->orWhereDate('book_until', '>=', now()->toDateString()));
    }

    /** Guest "from" price per person, with this site's own margin. */
    protected function fromPrice(HolidayPackage $p): ?string
    {
        try {
            app(HolidayPackageSearchController::class)->presentPrices($this->request ?? request(), $p, withTiers: false);

            return (string) ($p->getAttribute('from_price') ?: $p->sell_price);
        } catch (\Throwable $e) {
            report($e);

            return $p->sell_price !== null ? (string) $p->sell_price : null;
        }
    }

    protected function destinationOf(HolidayPackage $p): ?array
    {
        if ($p->booking_scope === HolidayPackage::SCOPE_INTERNATIONAL && $p->destination_country) {
            $name = self::countryName($p->destination_country) ?? strtoupper($p->destination_country);

            return ['name' => $name, 'slug' => self::slug($name), 'params' => ['booking_scope' => 'international', 'destination_country' => strtoupper($p->destination_country)]];
        }
        if ($p->destination_city) {
            return ['name' => $p->destination_city, 'slug' => self::slug($p->destination_city), 'params' => ['booking_scope' => 'domestic', 'destination_city' => $p->destination_city]];
        }

        return null;
    }

    /**
     * Every destination with at least one package on sale, most packages
     * first: name, URL slug, list filters, package count.
     *
     * @return Collection<int, array>
     */
    public function destinations(): Collection
    {
        $rows = $this->packages()
            ->selectRaw('booking_scope, destination_city, destination_country, count(*) as n, max(updated_at) as changed')
            ->groupBy('booking_scope', 'destination_city', 'destination_country')->get();
        $out = [];
        foreach ($rows as $r) {
            $d = $this->destinationOf(new HolidayPackage(['booking_scope' => $r->booking_scope, 'destination_city' => $r->destination_city, 'destination_country' => $r->destination_country]));
            if (! $d || $d['slug'] === '') {
                continue;
            }
            $key = $d['slug'];
            $out[$key] ??= $d + ['count' => 0, 'changed' => null];
            $out[$key]['count'] += (int) $r->n;
            $out[$key]['changed'] = max((string) $out[$key]['changed'], (string) $r->changed);
        }

        return collect($out)->sortByDesc('count')->values();
    }

    protected function packageQueryFor(array $dest): \Illuminate\Database\Eloquent\Builder
    {
        $q = $this->packages();
        if (($dest['params']['booking_scope'] ?? '') === 'international') {
            return $q->where('booking_scope', HolidayPackage::SCOPE_INTERNATIONAL)->where('destination_country', $dest['params']['destination_country']);
        }

        return $q->where(fn ($w) => $w->where('booking_scope', '!=', HolidayPackage::SCOPE_INTERNATIONAL)->orWhereNull('booking_scope'))
            ->where('destination_city', $dest['params']['destination_city']);
    }

    protected function nightsLabel(HolidayPackage $p): ?string
    {
        $n = (int) $p->duration_nights;
        $d = (int) $p->duration_days;
        if ($n <= 0 && $d <= 0) {
            return null;
        }

        return trim(($n > 0 ? $n.' Night'.($n === 1 ? '' : 's') : '').($n > 0 && $d > 0 ? ' / ' : '').($d > 0 ? $d.' Day'.($d === 1 ? '' : 's') : ''));
    }

    /**
     * Other live packages can carry the same name (two suppliers, or a re-import).
     * Every title must be unique, so the later ones get their price (" from ₹X")
     * or, when the price is the same too, " – Option N" in id order.
     */
    protected function twinTag(HolidayPackage $p, $price, ?string $money): string
    {
        $twins = $this->packages()->where('name', $p->name)->where('id', '!=', $p->id)->orderBy('id')->get();
        if ($twins->isEmpty() || $twins->every(fn ($t) => $t->id > $p->id)) {
            return '';
        }
        $samePrice = $twins->contains(fn ($t) => (string) $this->fromPrice($t) === (string) $price);
        if ($money && ! $samePrice) {
            return " from {$money}";
        }

        return ' – Option '.($twins->where('id', '<', $p->id)->count() + 1);
    }

    protected function packagePage(array $site, string $slug): array
    {
        /** @var HolidayPackage|null $p */
        $p = $this->packages()->where('slug', $slug)->with(['itineraryDays', 'media'])->first();
        if (! $p) {
            return $this->missing();
        }
        $url = $site['origin'].'/packages/'.$p->slug;
        $dest = $this->destinationOf($p);
        $price = $this->fromPrice($p);
        $cur = $p->currency ?: 'INR';
        $money = self::money($price, $cur);
        $dur = $this->nightsLabel($p);
        $short = $p->duration_nights ? ((int) $p->duration_nights).'N/'.((int) ($p->duration_days ?: $p->duration_nights + 1)).'D' : null;
        $place = $dest['name'] ?? null;
        $name = trim((string) $p->name);
        $mentions = $place && Str::contains(Str::lower($name), Str::lower($place));

        $tag = $this->twinTag($p, $price, $money);
        $title = self::fitTitle([
            $name.($short ? " ({$short})" : '').$tag.($place && ! $mentions ? " – {$place} Tour Package" : ' – Holiday Package'),
            $name.($short ? " ({$short})" : '').$tag,
            $name.$tag,
        ], $site['name']);

        $inc = collect((array) $p->inclusions)->filter(fn ($v) => is_string($v) && trim($v) !== '')->map(fn ($v) => trim(strip_tags($v)))->values();
        $desc = 'Book '.$name.($dur ? ", {$dur}" : '').($p->route_summary ? ' covering '.trim(strip_tags((string) $p->route_summary)) : ($place ? " in {$place}" : '')).'.';
        if ($money) {
            $desc .= " From {$money} per person.";
        }
        if ($inc->isNotEmpty()) {
            $desc .= ' Includes '.Str::lower($inc->take(3)->implode(', ')).'.';
        }
        $desc .= ' Day-wise itinerary and instant booking on '.$site['name'].'.';

        $image = $p->cover_image_url ?: optional($p->media->firstWhere('media_type', 'image'))->url;
        $images = collect([$image])->merge($p->media->where('media_type', 'image')->pluck('url'))->filter()->unique()->take(6)->values()->all();

        $reviews = Review::query()->where('subject_key', 'holiday:'.$p->slug)->where('status', 'approved');
        $count = (clone $reviews)->count();
        $avg = $count ? round((float) (clone $reviews)->avg('rating'), 1) : null;

        $days = $p->itineraryDays->map(fn ($d) => ['n' => (int) $d->day_number, 'title' => trim((string) $d->title), 'text' => trim(strip_tags((string) $d->description))]);
        $crumbs = [['/', 'Home'], ['/packages', 'Holiday packages']];
        if ($dest) {
            $crumbs[] = ['/holidays/'.$dest['slug'].self::HOLIDAY_SUFFIX, $dest['name'].' tour packages'];
        }
        $crumbs[] = ['/packages/'.$p->slug, $name];

        $node = array_filter([
            '@type' => ['Product', 'TouristTrip'],
            '@id' => $url.'#trip',
            'name' => $name,
            'description' => self::clip($desc, 300),
            'url' => $url,
            'image' => $images ?: null,
            'sku' => $p->slug,
            'category' => 'Holiday package',
            'brand' => ['@type' => 'Brand', 'name' => $site['name']],
            'touristType' => $p->category ? ucfirst((string) $p->category) : null,
            'itinerary' => $days->isNotEmpty() ? ['@type' => 'ItemList', 'numberOfItems' => $days->count(), 'itemListElement' => $days->values()->map(fn ($d, $i) => [
                '@type' => 'ListItem', 'position' => $i + 1, 'name' => 'Day '.$d['n'].($d['title'] !== '' ? ': '.$d['title'] : ''),
            ])->all()] : null,
            'offers' => $price ? array_filter([
                '@type' => 'Offer', 'url' => $url, 'price' => number_format((float) $price, 2, '.', ''), 'priceCurrency' => strtoupper($cur),
                'availability' => 'https://schema.org/InStock', 'seller' => ['@id' => $site['origin'].'/#org'],
                'priceValidUntil' => $p->book_until?->toDateString(),
            ]) : null,
            'aggregateRating' => $count ? ['@type' => 'AggregateRating', 'ratingValue' => $avg, 'reviewCount' => $count, 'bestRating' => 5, 'worstRating' => 1] : null,
            'provider' => ['@id' => $site['origin'].'/#org'],
        ], fn ($v) => $v !== null);

        $html = '<p>'.e($desc).'</p>';
        if ($money) {
            $html .= '<p><strong>From '.e($money).'</strong> per person'.($p->is_fixed_departure ? ', fixed departures' : '').'.</p>';
        }
        if ($days->isNotEmpty()) {
            $html .= '<section><h2>Day-wise itinerary</h2>'.$days->map(fn ($d) => '<h3>Day '.$d['n'].($d['title'] !== '' ? ': '.e($d['title']) : '').'</h3>'.($d['text'] !== '' ? '<p>'.e(self::clip($d['text'], 600)).'</p>' : ''))->implode('').'</section>';
        }
        if ($inc->isNotEmpty()) {
            $html .= '<section><h2>Inclusions</h2><ul>'.$inc->map(fn ($v) => '<li>'.e($v).'</li>')->implode('').'</ul></section>';
        }
        $exc = collect((array) $p->exclusions)->filter(fn ($v) => is_string($v) && trim($v) !== '');
        if ($exc->isNotEmpty()) {
            $html .= '<section><h2>Exclusions</h2><ul>'.$exc->map(fn ($v) => '<li>'.e(trim(strip_tags($v))).'</li>')->implode('').'</ul></section>';
        }
        if ($dest) {
            $html .= '<p><a href="/holidays/'.e($dest['slug']).self::HOLIDAY_SUFFIX.'">More '.e($dest['name']).' tour packages</a> · <a href="/packages">All holiday packages</a></p>';
        }

        return [
            'status' => 200,
            'title' => $title,
            'description' => self::clip($desc),
            'h1' => $name,
            'html' => $html,
            'image' => $image,
            'og_type' => 'product',
            'breadcrumbs' => $crumbs,
            'jsonld' => [$node],
            'lastmod' => $p->updated_at?->toAtomString(),
        ];
    }

    protected function destinationPage(array $site, string $slug): array
    {
        $dest = $this->destinations()->firstWhere('slug', $slug);
        if (! $dest) {
            return $this->missing();
        }
        $list = $this->packageQueryFor($dest)->orderBy('sell_price')->limit(60)->get();
        if ($list->isEmpty()) {
            return $this->missing();
        }
        $prices = $list->map(fn ($p) => ['p' => $p, 'price' => $this->fromPrice($p)]);
        $min = $prices->pluck('price')->filter(fn ($v) => (float) $v > 0)->min();
        $cur = $list->first()->currency ?: 'INR';
        $money = self::money($min, $cur);
        $n = (int) $dest['count'];
        $name = $dest['name'];
        $year = now()->year;
        $title = self::fitTitle([
            "{$name} Tour Packages {$year}: {$n} {$name} Holiday Package".($n === 1 ? '' : 's').($money ? " from {$money}" : ''),
            "{$name} Tour Packages {$year}".($money ? " from {$money}" : ''),
            "{$name} Tour Packages",
        ], $site['name']);
        $desc = "Compare {$n} {$name} tour package".($n === 1 ? '' : 's')." with hotels, transfers and sightseeing".($money ? ", from {$money} per person" : '').'. Day-wise itineraries, clear prices and instant booking on '.$site['name'].'.';
        $path = '/holidays/'.$slug.self::HOLIDAY_SUFFIX;
        $url = $site['origin'].$path;
        $html = '<p>'.e($desc).'</p><section><h2>'.e($name).' holiday packages</h2><ul>'
            .$prices->map(fn ($r) => '<li><a href="/packages/'.e($r['p']->slug).'">'.e($r['p']->name).'</a>'
                .(($l = $this->nightsLabel($r['p'])) ? ' · '.e($l) : '')
                .(($m = self::money($r['price'], $r['p']->currency)) ? ' · from '.e($m) : '').'</li>')->implode('')
            .'</ul></section>';
        $others = $this->destinations()->where('slug', '!=', $slug)->take(24);
        if ($others->isNotEmpty()) {
            $html .= '<section><h2>More destinations</h2><ul>'.$others->map(fn ($d) => '<li><a href="/holidays/'.e($d['slug']).self::HOLIDAY_SUFFIX.'">'.e($d['name']).' tour packages</a></li>')->implode('').'</ul></section>';
        }

        return [
            'status' => 200,
            'title' => $title,
            'description' => self::clip($desc),
            'h1' => "{$name} tour packages",
            'html' => $html,
            'image' => $list->first()->cover_image_url,
            'og_type' => 'website',
            'params' => $dest['params'],
            'breadcrumbs' => [['/', 'Home'], ['/packages', 'Holiday packages'], [$path, "{$name} tour packages"]],
            'jsonld' => [[
                '@type' => 'ItemList', 'name' => "{$name} tour packages", 'url' => $url, 'numberOfItems' => $list->count(),
                'itemListElement' => $list->values()->map(fn ($p, $i) => ['@type' => 'ListItem', 'position' => $i + 1, 'url' => $site['origin'].'/packages/'.$p->slug, 'name' => $p->name])->all(),
            ]],
            'lastmod' => $dest['changed'] ? \Illuminate\Support\Carbon::parse($dest['changed'])->toAtomString() : null,
        ];
    }

    protected function holidayHub(array $site): array
    {
        $dest = $this->destinations();
        if ($dest->isEmpty()) {
            return ['status' => 200];
        }
        $html = '<section><h2>Holiday packages by destination</h2><ul>'
            .$dest->take(80)->map(fn ($d) => '<li><a href="/holidays/'.e($d['slug']).self::HOLIDAY_SUFFIX.'">'.e($d['name']).' tour packages</a> ('.$d['count'].')</li>')->implode('')
            .'</ul></section>';

        return ['status' => 200, 'html_append' => $html, 'jsonld' => [[
            '@type' => 'ItemList', 'name' => 'Holiday packages by destination', 'numberOfItems' => min(80, $dest->count()),
            'itemListElement' => $dest->take(80)->values()->map(fn ($d, $i) => ['@type' => 'ListItem', 'position' => $i + 1, 'url' => $site['origin'].'/holidays/'.$d['slug'].self::HOLIDAY_SUFFIX, 'name' => $d['name'].' tour packages'])->all(),
        ]]];
    }

    /** Visa products a guest can apply for, grouped by country. */
    public function visaCountries(): Collection
    {
        return VisaProduct::query()->where('status', VisaProduct::STATUS_ACTIVE)->whereNull('tenant_id')
            ->orderBy('destination_country_name')->get()
            ->groupBy(fn ($v) => self::slug((string) ($v->destination_country_name ?: self::countryName($v->destination_country) ?: $v->destination_country)))
            ->filter(fn ($g, $slug) => $slug !== '')
            ->map(fn ($g, $slug) => [
                'slug' => $slug,
                'name' => $g->first()->destination_country_name ?: (self::countryName($g->first()->destination_country) ?? $g->first()->destination_country),
                'code' => strtoupper((string) $g->first()->destination_country),
                'products' => $g->values(),
                'changed' => optional($g->max('updated_at'))->toAtomString(),
            ])->values();
    }

    protected function visaPrice(VisaProduct $v): ?string
    {
        try {
            $req = $this->request ?? request();
            $tenant = $req->attributes->get('resolved_tenant') ?? app(\App\Domains\Tenancy\Services\TenantContext::class)->get();
            if (! $tenant) {
                return (string) $v->sell_price;
            }

            return (string) app(\App\Domains\Suppliers\Services\MarkupService::class)->applyMarkup($tenant, \App\Domains\Booking\Models\Booking::MODULE_VISA, 'b2c', number_format((float) $v->sell_price, 2, '.', ''), [
                'passenger_count' => 1, 'destination' => $v->destination_country, 'is_international' => true, 'supplier_code' => $v->supplier_code, 'user' => null,
            ])['gross_amount'];
        } catch (\Throwable $e) {
            report($e);

            return $v->sell_price !== null ? (string) $v->sell_price : null;
        }
    }

    protected function visaPage(array $site, string $slug): array
    {
        $c = $this->visaCountries()->firstWhere('slug', $slug);
        if (! $c) {
            return $this->missing();
        }
        $name = $c['name'];
        $rows = $c['products']->map(fn (VisaProduct $v) => ['v' => $v, 'price' => $this->visaPrice($v)]);
        $min = $rows->pluck('price')->filter(fn ($v) => (float) $v > 0)->min();
        $cur = $c['products']->first()->currency ?: 'INR';
        $money = self::money($min, $cur);
        $types = $c['products']->pluck('visa_type')->filter()->map(fn ($t) => Str::title(str_replace('_', ' ', (string) $t)))->unique()->values();
        $typeText = $types->isNotEmpty() ? $types->implode(', ') : 'Tourist';
        $times = $c['products']->pluck('processing_time_label')->filter()->unique()->values();
        $path = '/visa/'.$slug.self::VISA_SUFFIX;
        $url = $site['origin'].$path;

        $kind = $types->first(null, 'Tourist');
        $kind = preg_match('/visa\b/i', $kind) ? $kind : $kind.' Visa';
        $title = self::fitTitle([
            "{$name} Visa: Apply Online for {$kind}".($money ? " from {$money}" : ''),
            "{$name} {$kind}".($money ? " from {$money}" : ''),
            "{$name} Visa",
        ], $site['name']);
        $desc = "Apply for your {$name} visa online with {$site['name']}. ".self::visaLabel($typeText).($types->count() > 1 && ! preg_match('/visa\b/i', $typeText) ? 's' : '').($money ? " from {$money}" : '')
            .($times->isNotEmpty() ? ', processing '.Str::lower($times->first()) : '').'. Document checklist, expert help and status updates until your visa is issued.';

        $faqs = [];
        $html = '<p>'.e($desc).'</p><section><h2>'.e($name).' visa options</h2><ul>';
        foreach ($rows as $r) {
            /** @var VisaProduct $v */
            $v = $r['v'];
            $t = Str::title(str_replace('_', ' ', (string) ($v->visa_type ?: 'tourist')));
            $bits = array_filter([
                $v->entry_type ? Str::title(str_replace('_', ' ', (string) $v->entry_type)).' entry' : null,
                $v->stay_days ? 'stay up to '.(int) $v->stay_days.' days' : null,
                $v->validity_days ? 'valid '.(int) $v->validity_days.' days' : null,
                $v->processing_time_label ? 'processing '.$v->processing_time_label : null,
                ($m = self::money($r['price'], $v->currency)) ? $m : null,
            ]);
            $html .= '<li><strong>'.e(self::visaLabel($name.' '.$t)).'</strong>'.($bits ? ': '.e(implode(' · ', $bits)) : '').'</li>';
        }
        $html .= '</ul></section>';
        $first = $c['products']->first();
        if ($times->isNotEmpty()) {
            $faqs[] = ["How long does a {$name} visa take?", 'Processing usually takes '.Str::lower($times->implode(' or ')).' after we receive complete documents.'];
        }
        $docs = collect((array) $first->documents_required)->map(fn ($d) => is_array($d) ? ($d['name'] ?? $d['title'] ?? null) : $d)->filter(fn ($d) => is_string($d) && trim($d) !== '')->map(fn ($d) => trim(strip_tags($d)))->values();
        if ($docs->isNotEmpty()) {
            $faqs[] = ["Which documents are needed for a {$name} visa?", $docs->take(10)->implode('; ').'.'];
            $html .= '<section><h2>Documents required</h2><ul>'.$docs->take(15)->map(fn ($d) => '<li>'.e($d).'</li>')->implode('').'</ul></section>';
        }
        if ($money) {
            $faqs[] = ["How much does a {$name} visa cost?", "{$name} visa fees on {$site['name']} start from {$money} per applicant, including our service charge. The exact price for each visa type is shown before you pay."];
        }
        $faqs[] = ["How do I apply for a {$name} visa?", "Choose your {$name} visa type, add the applicants and pay online. Our visa team sends you the document checklist and keeps you updated until your visa is issued."];
        $html .= '<section><h2>Frequently asked questions</h2>'.collect($faqs)->map(fn ($f) => '<h3>'.e($f[0]).'</h3><p>'.e($f[1]).'</p>')->implode('').'</section>';

        return [
            'status' => 200,
            'title' => $title,
            'description' => self::clip($desc),
            'h1' => "{$name} visa",
            'html' => $html,
            'og_type' => 'website',
            'params' => ['q' => $name],
            'breadcrumbs' => [['/', 'Home'], ['/visa', 'Visa'], [$path, "{$name} visa"]],
            'jsonld' => [
                array_filter([
                    '@type' => 'Service', 'name' => "{$name} visa assistance", 'serviceType' => 'Visa application service', 'url' => $url,
                    'provider' => ['@id' => $site['origin'].'/#org'], 'areaServed' => 'Worldwide',
                    'offers' => $rows->map(fn ($r) => array_filter([
                        '@type' => 'Offer', 'name' => self::visaLabel($name.' '.Str::title(str_replace('_', ' ', (string) ($r['v']->visa_type ?: 'tourist')))),
                        'price' => (float) $r['price'] > 0 ? number_format((float) $r['price'], 2, '.', '') : null,
                        'priceCurrency' => strtoupper($r['v']->currency ?: 'INR'), 'url' => $url,
                    ]))->values()->all(),
                ]),
                ['@type' => 'FAQPage', 'mainEntity' => collect($faqs)->map(fn ($f) => ['@type' => 'Question', 'name' => $f[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f[1]]])->all()],
            ],
            'lastmod' => $c['changed'],
        ];
    }

    protected function visaHub(array $site): array
    {
        $countries = $this->visaCountries();
        if ($countries->isEmpty()) {
            return ['status' => 200];
        }

        return ['status' => 200, 'html_append' => '<section><h2>Visas by country</h2><ul>'
            .$countries->map(fn ($c) => '<li><a href="/visa/'.e($c['slug']).self::VISA_SUFFIX.'">'.e($c['name']).' visa</a></li>')->implode('')
            .'</ul></section>', 'jsonld' => [[
                '@type' => 'ItemList', 'name' => 'Visas by country', 'numberOfItems' => $countries->count(),
                'itemListElement' => $countries->values()->map(fn ($c, $i) => ['@type' => 'ListItem', 'position' => $i + 1, 'url' => $site['origin'].'/visa/'.$c['slug'].self::VISA_SUFFIX, 'name' => $c['name'].' visa'])->all(),
            ]]];
    }

    protected function cmsPage(?Tenant $tenant, array $site, string $slug): array
    {
        $page = CmsPage::query()->where('slug', $slug)->where('is_published', true)
            ->where(fn ($q) => $q->where('tenant_id', $tenant?->id ?? 0)->orWhereNull('tenant_id'))
            ->orderByDesc('tenant_id')->first();
        $starter = config('cms_pages.'.$slug, []);
        $name = $page?->title ?: ($starter['title'] ?? Str::title(str_replace('-', ' ', $slug)));
        $body = $page ? trim(html_entity_decode(strip_tags(\App\Domains\Cms\Services\LegalDetails::fill((string) $page->body, \App\Domains\Cms\Services\LegalDetails::tenantFor($tenant))), ENT_QUOTES)) : '';
        $meta = $page?->meta_description ? html_entity_decode(\App\Domains\Cms\Services\LegalDetails::fill($page->meta_description, \App\Domains\Cms\Services\LegalDetails::tenantFor($tenant)), ENT_QUOTES) : null;
        $desc = $meta ?: ($body !== ''
            ? self::clip($body)
            : ($slug === 'about-us'
                ? "{$site['name']} is an online travel company for flights, hotels, buses, holidays and visas, for travellers and travel agents."
                : "Read the {$name} of {$site['name']}: how bookings, payments, cancellations and your data are handled."));

        return [
            'status' => 200,
            'title' => "{$name} | {$site['name']}",
            'description' => self::clip($desc),
            'h1' => $name,
            'html' => $body !== '' ? '<p>'.e(self::clip($body, 1500)).'</p>' : '<p>'.e($desc).'</p>',
            'og_type' => 'website',
            'breadcrumbs' => [['/', 'Home'], ['/'.$slug, $name]],
            'jsonld' => [['@type' => $slug === 'about-us' ? 'AboutPage' : 'WebPage', 'name' => $name, 'url' => $site['origin'].'/'.$slug]],
            'lastmod' => $page?->updated_at?->toAtomString(),
        ];
    }

    protected function contactPage(array $site): array
    {
        $bits = array_filter([$site['phone'] ? 'Call '.$site['phone'] : null, $site['email'] ? 'email '.$site['email'] : null]);
        $desc = "Contact {$site['name']} for help with bookings, changes, cancellations and refunds".($bits ? ': '.implode(' or ', $bits) : '').'.';

        return [
            'status' => 200,
            'title' => "Contact Us: Customer Support & Booking Help | {$site['name']}",
            'description' => self::clip($desc),
            'h1' => 'Contact us',
            'html' => '<p>'.e($desc).'</p>'.($site['address'] ? '<p>'.e($site['address']).'</p>' : ''),
            'og_type' => 'website',
            'breadcrumbs' => [['/', 'Home'], ['/contact-us', 'Contact us']],
            'jsonld' => [['@type' => 'ContactPage', 'name' => 'Contact '.$site['name'], 'url' => $site['origin'].'/contact-us', 'about' => ['@id' => $site['origin'].'/#org']]],
        ];
    }

    // ------------------------------------------------------------------
    // Sitemap

    /**
     * Database-driven URLs for this site's sitemap.xml (the website adds its
     * fixed pages). Only what a guest on this site can open.
     *
     * @return list<array{path: string, lastmod: ?string, priority: string, image?: ?string}>
     */
    public function sitemap(?Tenant $tenant): array
    {
        $site = $this->site($tenant);
        $out = [];
        if (in_array('holiday', $site['modules'], true)) {
            foreach ($this->destinations() as $d) {
                $out[] = ['path' => '/holidays/'.$d['slug'].self::HOLIDAY_SUFFIX, 'lastmod' => $d['changed'] ? \Illuminate\Support\Carbon::parse($d['changed'])->toAtomString() : null, 'priority' => '0.8'];
            }
            foreach ($this->packages()->orderByDesc('updated_at')->limit(20000)->get(['slug', 'name', 'cover_image_url', 'category', 'updated_at']) as $p) {
                $out[] = ['path' => '/packages/'.$p->slug, 'lastmod' => $p->updated_at?->toAtomString(), 'priority' => '0.7', 'image' => $p->cover_image_url, 'image_title' => $p->name];
            }
        }
        if (in_array('visa', $site['modules'], true)) {
            foreach ($this->visaCountries() as $c) {
                $out[] = ['path' => '/visa/'.$c['slug'].self::VISA_SUFFIX, 'lastmod' => $c['changed'], 'priority' => '0.7'];
            }
        }
        foreach (self::CMS_PAGES as $slug) {
            $page = CmsPage::query()->where('slug', $slug)
                ->where(fn ($q) => $q->where('tenant_id', $tenant?->id ?? 0)->orWhereNull('tenant_id'))->orderByDesc('tenant_id')->first();
            // Pages without a built-in version (cookie, grievance) exist only once published.
            if (($page && ! $page->is_published) || (! $page && in_array($slug, ['cookie-policy', 'grievance-redressal'], true))) {
                continue;
            }
            $out[] = ['path' => '/'.$slug, 'lastmod' => $page?->updated_at?->toAtomString(), 'priority' => $slug === 'about-us' ? '0.5' : '0.3'];
        }
        $out[] = ['path' => '/contact-us', 'lastmod' => null, 'priority' => '0.5'];

        return $out;
    }
}
