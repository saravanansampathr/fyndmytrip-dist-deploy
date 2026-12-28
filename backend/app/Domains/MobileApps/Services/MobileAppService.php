<?php

namespace App\Domains\MobileApps\Services;

use App\Domains\Cms\Models\MediaFile;
use App\Domains\MobileApps\Models\MobileApp;
use App\Domains\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * White-label app rules: suggested defaults, image checks, the store
 * readiness checklist, and the build config the mobile/ generator reads.
 *
 * Store rules behind the checklist:
 *  - Apple 4.2.6 / 4.3: apps made from a template are accepted only when the
 *    business itself submits them, so every partner app is published under
 *    the partner's own Apple developer account, with us added to the team.
 *  - Google (impersonation, repetitive content): each app must be clearly
 *    the partner's own, with its own name, icon and listing text, and must
 *    not pose as another brand (FyndMyTrip included).
 *  - Both: privacy policy URL, in-app account deletion (the app has it),
 *    a working demo login for the reviewer, icon without transparency.
 */
class MobileAppService
{
    public const APP_ID_RE = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*){1,5}$/';

    public const RESERVED_ID_PREFIX = 'in.fyndmytrip';

    public const COLOR_RE = '/^#[0-9a-fA-F]{6}$/';

    /** Phone screenshot sizes App Store Connect accepts (6.9" and 6.5" slots, either orientation is portrait here). */
    public const APPLE_SHOT_SIZES = [[1290, 2796], [1320, 2868], [1242, 2688], [1284, 2778]];

    /** The host the app sends as X-Storefront-Host: the partner's domain, or their subdomain on ours. */
    public function storefrontHost(Tenant $tenant): ?string
    {
        if ($tenant->custom_domain) {
            return strtolower($tenant->custom_domain);
        }
        if ($tenant->subdomain) {
            return strtolower($tenant->subdomain.config('tenancy.default_hosting_suffix'));
        }

        return null;
    }

    /** Suggested values for a partner who has not saved anything yet. */
    public function defaults(Tenant $tenant): array
    {
        $host = $this->storefrontHost($tenant);
        $theme = (array) ($tenant->config['theme'] ?? []);
        // Without the partner's own colours, the app takes its website template's palette
        // (an approved-design template: button colour and ink colour).
        $tpl = (\App\Support\WhiteLabelTemplates::resolve($tenant)['approved_layout'] ?? null) ?: [];
        $primary = $this->pickColor($theme, ['primary', 'primary_color', 'brand', 'accent']) ?? ($tpl['cta'] ?? '#0b5fff');
        $secondary = $this->pickColor($theme, ['secondary', 'secondary_color', 'navy', 'dark']) ?? ($tpl['ink'] ?? '#14213d');
        $id = null;
        if ($host && ! str_ends_with($host, ltrim((string) config('tenancy.default_hosting_suffix'), '.'))) {
            // acmetravel.com -> com.acmetravel.app
            $parts = array_reverse(array_filter(explode('.', preg_replace('/^www\./', '', $host))));
            $parts = array_map(fn ($p) => preg_replace('/[^a-z0-9_]/', '', strtolower($p)), $parts);
            $parts = array_map(fn ($p) => preg_match('/^[a-z]/', $p) ? $p : 'x'.$p, array_filter($parts));
            $id = implode('.', $parts).'.app';
        } else {
            $slug = preg_replace('/[^a-z0-9]/', '', strtolower((string) ($tenant->subdomain ?: $tenant->name)));
            $id = 'com.'.(preg_match('/^[a-z]/', $slug) ? $slug : 'x'.$slug).'.app';
        }
        $site = $host ? 'https://'.$host : null;

        return [
            'app_name' => Str::limit(preg_replace('/\s*\((master|default)\)\s*$/i', '', (string) $tenant->name), 30, ''),
            'app_id' => $id,
            'primary_color' => $primary,
            'secondary_color' => $secondary,
            'splash_color' => '#ffffff',
            'privacy_policy_url' => $site ? $site.'/privacy-policy' : null,
            'support_url' => $site ? $site.'/contact' : null,
            'marketing_url' => $site,
            'support_email' => $tenant->support_email,
            'category' => 'Travel',
            'play_publisher' => 'partner',
            'version' => '1.0.0',
        ];
    }

    protected function pickColor(array $theme, array $keys): ?string
    {
        foreach ($keys as $k) {
            if (isset($theme[$k]) && is_string($theme[$k]) && preg_match(self::COLOR_RE, $theme[$k])) {
                return strtolower($theme[$k]);
            }
        }

        return null;
    }

    /**
     * Read width, height and transparency of an uploaded PNG/JPEG without
     * GD (the cPanel server may not have it): PNG IHDR colour type 4/6 or a
     * tRNS chunk means the image has transparency.
     */
    public function imageInfo(string $path): ?array
    {
        $size = @getimagesize($path);
        if (! $size || ! in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
            return null;
        }
        $alpha = false;
        if ($size[2] === IMAGETYPE_PNG) {
            $fh = fopen($path, 'rb');
            $head = fread($fh, 33);
            $colorType = strlen($head) >= 26 ? ord($head[25]) : 0;
            $alpha = in_array($colorType, [4, 6], true);
            if (! $alpha) {
                // Walk the chunks up to IDAT looking for tRNS.
                fseek($fh, 8);
                while (! feof($fh)) {
                    $hdr = fread($fh, 8);
                    if (strlen($hdr) < 8) {
                        break;
                    }
                    $len = unpack('N', substr($hdr, 0, 4))[1];
                    $type = substr($hdr, 4, 4);
                    if ($type === 'tRNS') {
                        $alpha = true;
                        break;
                    }
                    if ($type === 'IDAT' || $type === 'IEND') {
                        break;
                    }
                    fseek($fh, $len + 4, SEEK_CUR);
                }
            }
            fclose($fh);
        }

        return ['width' => $size[0], 'height' => $size[1], 'mime' => $size['mime'], 'alpha' => $alpha];
    }

    /** Problems with an image for the given use; empty means fine. */
    public function imageProblems(string $kind, array $info): array
    {
        $w = $info['width'];
        $h = $info['height'];
        $p = [];
        if ($kind === 'icon') {
            if ($info['mime'] !== 'image/png') {
                $p[] = 'The app icon must be a PNG file.';
            }
            if ($w !== 1024 || $h !== 1024) {
                $p[] = "The app icon must be exactly 1024 × 1024 pixels (this one is {$w} × {$h}).";
            }
            if ($info['alpha']) {
                $p[] = 'The App Store rejects icons with transparency. Fill the background with a solid colour.';
            }
        } elseif ($kind === 'splash') {
            if ($w < 512 || $h < 512) {
                $p[] = "The splash image should be at least 512 × 512 pixels (this one is {$w} × {$h}).";
            }
        } elseif ($kind === 'screenshot') {
            if ($h <= $w) {
                $p[] = 'Use portrait phone screenshots (taller than wide).';
            }
        }

        return $p;
    }

    /** Which store each screenshot size fits. */
    public function screenshotFits(int $w, int $h): array
    {
        $apple = false;
        foreach (self::APPLE_SHOT_SIZES as [$aw, $ah]) {
            if ($w === $aw && $h === $ah) {
                $apple = true;
            }
        }
        // Google Play: each side 320-3840 px, the long side at most twice the short side.
        $play = min($w, $h) >= 320 && max($w, $h) <= 3840 && max($w, $h) <= 2 * min($w, $h);

        return ['apple' => $apple, 'play' => $play];
    }

    public function storeMedia(UploadedFile $file, Tenant $tenant, User $by): MediaFile
    {
        $path = $file->storeAs('media/mobile-apps/'.$tenant->id, \Illuminate\Support\Str::uuid().'.'.\App\Support\Security\UploadGuard::extensionFor($file->getRealPath()), 'local');

        return MediaFile::query()->create([
            'tenant_id' => $tenant->id, 'path' => $path, 'original_name' => $file->getClientOriginalName() ?: basename($path),
            'mime' => $file->getMimeType(), 'size' => $file->getSize(), 'is_public' => true, 'uploaded_by' => $by->id,
        ]);
    }

    /** WCAG contrast ratio between two #rrggbb colours. */
    public function contrast(string $a, string $b): float
    {
        $lum = function (string $hex) {
            $c = array_map(fn ($i) => hexdec(substr($hex, $i, 2)) / 255, [1, 3, 5]);
            $c = array_map(fn ($v) => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $c);

            return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
        };
        $l1 = $lum($a);
        $l2 = $lum($b);

        return round((max($l1, $l2) + 0.05) / (min($l1, $l2) + 0.05), 2);
    }

    /** How similar two listing texts are (0-100), ignoring case and spacing. */
    public function similarity(string $a, string $b): float
    {
        $norm = fn ($s) => trim(preg_replace('/\s+/', ' ', strtolower(strip_tags($s))));
        $a = $norm($a);
        $b = $norm($b);
        if ($a === '' || $b === '') {
            return 0;
        }
        similar_text(substr($a, 0, 1500), substr($b, 0, 1500), $pct);

        return round($pct, 1);
    }

    /**
     * The readiness checklist. Each item: key, group, label, ok, required
     * ('build' = needed before we build, 'store' = needed before store
     * submission, null = advice) and help.
     */
    public function checklist(MobileApp $app, Tenant $tenant): array
    {
        $items = [];
        $add = function (string $key, string $group, string $label, bool $ok, ?string $required, string $help) use (&$items) {
            $items[] = compact('key', 'group', 'label', 'ok', 'required', 'help');
        };

        $name = trim((string) $app->app_name);
        $nameTaken = $name !== '' && MobileApp::query()->where('tenant_id', '!=', $tenant->id)->whereRaw('LOWER(app_name) = ?', [strtolower($name)])->exists();
        $add('app_name', 'branding', 'App name', $name !== '' && mb_strlen($name) <= 30 && ! $nameTaken && stripos($name, 'fyndmytrip') === false, 'build',
            $nameTaken ? 'Another partner app already uses this name. Both stores need a unique name.'
                : 'Your brand name, up to 30 characters. It must not use another company\'s brand.');

        $id = (string) $app->app_id;
        $idOk = (bool) preg_match(self::APP_ID_RE, $id) && ! str_starts_with($id, self::RESERVED_ID_PREFIX);
        $add('app_id', 'branding', 'App ID (bundle ID and package name)', $idOk, 'build',
            'Like com.yourbrand.app, in lower case. It can never be changed after the first store upload.');

        $icon = $app->icon_media_id ? MediaFile::query()->find($app->icon_media_id) : null;
        $iconOk = false;
        if ($icon && Storage::disk('local')->exists($icon->path)) {
            $info = $this->imageInfo(Storage::disk('local')->path($icon->path));
            $iconOk = $info && ! $this->imageProblems('icon', $info);
        }
        $add('icon', 'branding', 'App icon (1024 × 1024 PNG, no transparency)', $iconOk, 'build',
            'Keep the logo inside the middle two thirds: Android crops icons into circles and rounded squares.');

        $primary = (string) $app->primary_color;
        $colorsOk = preg_match(self::COLOR_RE, $primary) && preg_match(self::COLOR_RE, (string) $app->secondary_color);
        $add('colors', 'branding', 'Brand colours', (bool) $colorsOk, 'build', 'Main colour for buttons and highlights, dark colour for headers.');
        if (preg_match(self::COLOR_RE, $primary)) {
            $ratio = $this->contrast($primary, '#ffffff');
            $add('contrast', 'branding', "White text on the main colour is readable (contrast {$ratio}:1)", $ratio >= 3.0, null,
                'Buttons show white text on the main colour. Below 3:1 it is hard to read; pick a darker shade.');
        }

        $host = $this->storefrontHost($tenant);
        $add('domain', 'branding', 'Website domain set up', (bool) $host, 'build',
            'The app loads your prices, logo and services from your white-label site. Set a subdomain or your own domain under White-label settings.');
        $add('active', 'branding', 'Partner account is active', $tenant->status === Tenant::STATUS_ACTIVE, 'build', 'Suspended or pending accounts cannot publish an app.');

        // Apple: always the partner's own account.
        $add('apple_team', 'apple', 'Apple developer Team ID', (bool) preg_match('/^[A-Z0-9]{10}$/', (string) $app->apple_team_id), 'store',
            'Enrol at developer.apple.com/programs as an organisation (USD 99 a year, needs a D-U-N-S number). The Team ID is under Membership details.');
        $add('apple_access', 'apple', 'We are added to your Apple team (App Manager)', (bool) $app->apple_access_granted, 'store',
            'App Store Connect → Users and Access → + → our email, role App Manager (or Admin). Apple accepts template apps only when published from your own account.');

        // Google.
        if ($app->play_publisher === 'fyndmytrip') {
            $add('play_account', 'google', 'Google Play: published under our developer account', true, null,
                'Allowed by Google, but the listing must say the app is provided for your brand. Your own Play account (USD 25 once) is safer and keeps the app yours.');
        } else {
            $add('play_account', 'google', 'Google Play developer account ID', (bool) preg_match('/^\d{10,25}$/', (string) $app->play_developer_id), 'store',
                'Create one at play.google.com/console (USD 25 once, organisation account with D-U-N-S). The ID is in the Play Console address bar.');
            $add('play_access', 'google', 'We are invited to your Play Console', (bool) $app->play_access_granted, 'store',
                'Play Console → Users and permissions → Invite new users → our email, with Admin (all apps) or Release manager.');
        }

        // Listing.
        $add('privacy', 'listing', 'Privacy policy link (https)', $this->isHttps($app->privacy_policy_url), 'build',
            'Both stores require it. Your site has one at /privacy-policy.');
        $add('support', 'listing', 'Support email or support page', filter_var((string) $app->support_email, FILTER_VALIDATE_EMAIL) !== false || $this->isHttps($app->support_url), 'store', 'Shown on the store listing.');
        $short = trim((string) $app->short_description);
        $add('short_description', 'listing', 'Short description (up to 80 characters)', $short !== '' && mb_strlen($short) <= 80, 'store', 'Google Play shows this under the app name. Apple uses it as the subtitle (first 30 characters).');
        $full = trim((string) $app->full_description);
        $add('full_description', 'listing', 'Full description (80 to 4000 characters)', mb_strlen($full) >= 80 && mb_strlen($full) <= 4000, 'store', 'Describe your services, offers and support in your own words.');
        $twin = null;
        if ($full !== '') {
            $others = MobileApp::query()->where('tenant_id', '!=', $tenant->id)->whereNotNull('full_description')->get(['tenant_id', 'app_name', 'full_description']);
            foreach ($others as $o) {
                if ($this->similarity($full, (string) $o->full_description) >= 80) {
                    $twin = $o->app_name ?: 'another partner app';
                    break;
                }
            }
            if (! $twin && $this->similarity($full, $this->fyndmytripListing()) >= 80) {
                $twin = 'the FyndMyTrip app';
            }
        }
        $add('distinct', 'listing', 'Listing text is your own', $full !== '' && ! $twin, 'store',
            $twin ? "Your description is almost the same as {$twin}. Google removes look-alike apps (repetitive content); rewrite it in your own words."
                : 'Google removes apps whose listing copies another app.');
        $shots = collect($app->screenshots ?? []);
        $add('shots_apple', 'listing', 'iPhone screenshots (at least 3, 1290 × 2796)', $shots->where('apple', true)->count() >= 3, 'store',
            'We can make these from your test build with your colours, or upload your own.');
        $add('shots_play', 'listing', 'Android screenshots (at least 2, long side at most twice the short side, e.g. 1080 × 1920)', $shots->where('play', true)->count() >= 2, 'store',
            'Google rejects screenshots taller than twice their width, so 1290 × 2796 iPhone shots do not fit.');

        // Review.
        $reviewer = null;
        if ($app->reviewer_email) {
            $reviewer = User::query()->where('email', $app->reviewer_email)->where('tenant_id', $tenant->id)->first();
        }
        $add('reviewer', 'review', 'Demo login for the store reviewers', $reviewer && $reviewer->status === User::STATUS_ACTIVE && ! in_array($reviewer->role, [User::ROLE_SUPER_ADMIN, User::ROLE_STAFF, User::ROLE_PARTNER_ADMIN], true) && filled($app->reviewer_password), 'store',
            'An active customer login on your site (not an admin). Apple and Google sign in with it to test booking; without it the review is rejected.');
        $modules = $tenant->enabled_modules ?: Tenant::ALL_MODULES;
        $add('services', 'review', 'At least one service switched on', count($modules) > 0, 'build', 'Reviewers must be able to search and book something.');
        $add('deletion', 'review', 'Account deletion inside the app', true, null, 'Built in: Account → Delete my account (Apple 5.1.1(v), Google data deletion policy).');

        return $items;
    }

    /** Readiness counts for one stage ('build' or 'store', store includes build). */
    public function readiness(array $items): array
    {
        $build = array_values(array_filter($items, fn ($i) => $i['required'] === 'build'));
        $store = array_values(array_filter($items, fn ($i) => in_array($i['required'], ['build', 'store'], true)));
        $okCount = fn ($list) => count(array_filter($list, fn ($i) => $i['ok']));

        return [
            'build_ready' => $okCount($build) === count($build),
            'store_ready' => $okCount($store) === count($store),
            'done' => $okCount($store),
            'total' => count($store),
            'missing_for_build' => array_values(array_map(fn ($i) => $i['label'], array_filter($build, fn ($i) => ! $i['ok']))),
        ];
    }

    protected function isHttps(?string $url): bool
    {
        return is_string($url) && str_starts_with(strtolower($url), 'https://') && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    /** Our own store description, so partners do not copy it word for word. */
    protected function fyndmytripListing(): string
    {
        $f = base_path('../mobile/store/listing.md');

        return is_file($f) ? (string) file_get_contents($f) : '';
    }

    /**
     * Everything the mobile/ build needs for this partner (see
     * mobile/scripts/partner-brand.js). Includes the reviewer password, so
     * only platform staff or the CI build token may read it.
     */
    public function buildConfig(MobileApp $app, Tenant $tenant): array
    {
        $icon = $app->icon_media_id ? MediaFile::query()->find($app->icon_media_id) : null;
        $splash = $app->splash_media_id ? MediaFile::query()->find($app->splash_media_id) : null;
        $host = $this->storefrontHost($tenant);
        $slug = Str::slug($tenant->subdomain ?: $app->app_name ?: $tenant->name) ?: 'partner-'.$tenant->id;

        return [
            'slug' => $slug,
            'tenant_uuid' => $tenant->uuid,
            'app_name' => $app->app_name,
            'short_name' => $app->short_name ?: Str::limit((string) $app->app_name, 12, ''),
            'app_id' => $app->app_id,
            'scheme' => preg_replace('/[^a-z0-9]/', '', strtolower((string) ($app->short_name ?: $app->app_name))) ?: $slug,
            'version' => $app->version,
            'build_number' => $app->build_number,
            'primary_color' => $app->primary_color,
            'secondary_color' => $app->secondary_color,
            'splash_color' => $app->splash_color ?: '#ffffff',
            'icon_url' => $icon?->url(),
            'splash_url' => $splash?->url(),
            'storefront_host' => $host,
            'website_url' => $host ? 'https://'.$host : null,
            'api_base' => rtrim((string) config('app.url'), '/').'/api',
            'apple' => ['team_id' => $app->apple_team_id, 'asc_app_id' => $app->asc_app_id],
            'play' => ['publisher' => $app->play_publisher, 'developer_id' => $app->play_developer_id],
            'listing' => [
                'short_description' => $app->short_description, 'full_description' => $app->full_description,
                'keywords' => $app->keywords, 'category' => $app->category,
                'privacy_policy_url' => $app->privacy_policy_url, 'support_url' => $app->support_url,
                'marketing_url' => $app->marketing_url, 'support_email' => $app->support_email,
            ],
            'review' => ['email' => $app->reviewer_email, 'password' => $app->reviewer_password, 'notes' => $app->reviewer_notes],
        ];
    }
}
