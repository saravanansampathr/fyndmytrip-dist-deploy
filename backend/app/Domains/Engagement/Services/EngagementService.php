<?php

namespace App\Domains\Engagement\Services;

use App\Domains\Automation\Services\AiProvider;
use App\Domains\Booking\Models\Booking;
use App\Domains\Coupons\Models\Coupon;
use App\Domains\Engagement\Models\EngagementAnnouncement;
use App\Domains\Engagement\Models\EngagementMessage;
use App\Domains\Marketing\Models\SearchEvent;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Settings\Services\SettingsService;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\BrandAccess;
use App\Http\Controllers\Api\EmailPreferencesController;
use App\Models\User;
use App\Support\PdfBranding;
use App\Support\TenantMailBranding;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Customer journeys. After someone signs up (as a traveller or a travel
 * agent) a series of emails goes out on its own: welcome, what we sell and
 * why book with us, a first-booking offer, "not using it? facing a
 * problem?", and for accounts that went quiet "can we help you book?"
 * (written personally by the optional AI model, or by rules). Offers and
 * deals only go to people who agreed to offers; account tips go to
 * everyone with an account, and one click stops all of it.
 *
 * Announcements (new coupon, new service, an offer) go once to a segment:
 * customers / agents, interested in a service, new / active / quiet.
 *
 * Every email's button is a tracked link (/api/e/c/{token}) that lands on
 * the right page of the right brand's site; a booking within
 * attribution_days of the click counts as a conversion for that email.
 * White-label partners' people get the partner's name, colours, texts and
 * (if connected) own mail provider; a partner can follow FyndMyTrip's
 * journey, run its own timings, or switch it off.
 */
class EngagementService
{
    public const MODE_MASTER = 'master';

    public const MODE_OWN = 'own';

    public const MODE_OFF = 'off';

    /**
     * trigger: after_signup (N days after sign-up), no_booking (N days
     * after sign-up and still no booking), idle (no visit or booking for N
     * days; at most once per `cooldown` days), repeat (every N days).
     */
    public const STEPS = [
        'welcome' => ['label' => 'Welcome', 'trigger' => 'after_signup', 'marketing' => false,
            'about' => 'Right after sign-up: how to get started (agents: how to finish verification).',
            'events' => ['customer' => 'engage_welcome_customer', 'agent' => 'engage_welcome_agent']],
        'services_tour' => ['label' => 'Our services and benefits', 'trigger' => 'after_signup', 'marketing' => false,
            'about' => 'Everything you can book, and why book with us (agents: fares, commission, wallet, white-label).',
            'events' => ['customer' => 'engage_services_customer', 'agent' => 'engage_services_agent']],
        'verify_reminder' => ['label' => 'Finish business verification', 'trigger' => 'after_signup', 'marketing' => false, 'agents_only' => true,
            'about' => 'Agents whose documents are not verified yet: upload PAN and ID to start booking.',
            'events' => ['agent' => 'engage_agent_verify']],
        'first_offer' => ['label' => 'First-booking offer', 'trigger' => 'no_booking', 'marketing' => true, 'coupon' => true,
            'about' => 'Signed up but not booked yet: an offer (add a coupon code to make it count).',
            'events' => ['customer' => 'engage_first_offer', 'agent' => 'engage_first_offer']],
        'need_help' => ['label' => 'Not using it? Facing a problem?', 'trigger' => 'no_booking', 'marketing' => false,
            'about' => 'Still no booking: asks if anything is stopping them, with a link to support.',
            'events' => ['customer' => 'engage_need_help', 'agent' => 'engage_need_help']],
        'checkin' => ['label' => 'Can we help you book? (AI)', 'trigger' => 'idle', 'marketing' => true, 'ai' => true,
            'about' => 'No visit or booking for a while: a personal note based on what they searched or booked.',
            'events' => ['customer' => 'engage_checkin', 'agent' => 'engage_checkin']],
        'win_back' => ['label' => 'We miss you (win-back)', 'trigger' => 'idle', 'marketing' => true, 'coupon' => true,
            'about' => 'Quiet for a long time: a come-back offer.',
            'events' => ['customer' => 'engage_win_back', 'agent' => 'engage_win_back']],
        'digest' => ['label' => 'Deals digest', 'trigger' => 'repeat', 'marketing' => true,
            'about' => 'Regular round-up of live coupon codes and new holiday packages.',
            'events' => ['customer' => 'engage_digest', 'agent' => 'engage_digest']],
    ];

    /** Where each step's button goes (admins can change it per step). */
    protected const PATHS = [
        'welcome' => ['customer' => '/', 'agent' => '/dashboard'],
        'services_tour' => ['customer' => '/packages', 'agent' => '/dashboard'],
        'verify_reminder' => ['agent' => '/business-verification'],
        'first_offer' => ['customer' => '/flights', 'agent' => '/flights'],
        'need_help' => ['customer' => '/contact-us', 'agent' => '/support-tickets'],
        'checkin' => ['customer' => '/', 'agent' => '/dashboard'],
        'win_back' => ['customer' => '/', 'agent' => '/dashboard'],
        'digest' => ['customer' => '/packages', 'agent' => '/packages'],
    ];

    public const SERVICES = ['flight', 'hotel', 'bus', 'cab', 'holiday', 'insurance', 'visa', 'cruise', 'activity'];

    protected const SERVICE_PATHS = ['flight' => '/flights', 'hotel' => '/hotels', 'bus' => '/buses', 'cab' => '/cabs', 'holiday' => '/packages',
        'insurance' => '/insurance', 'visa' => '/visa', 'cruise' => '/cruises', 'activity' => '/activities'];

    public function __construct(protected SettingsService $settings, protected NotificationService $notify) {}

    public static function defaultSteps(): array
    {
        return [
            'welcome' => ['enabled' => true, 'days' => 0, 'audience' => 'all', 'path' => ''],
            'services_tour' => ['enabled' => true, 'days' => 1, 'audience' => 'all', 'path' => ''],
            'verify_reminder' => ['enabled' => true, 'days' => 2, 'audience' => 'agents', 'path' => ''],
            'first_offer' => ['enabled' => true, 'days' => 3, 'audience' => 'customers', 'coupon_code' => '', 'path' => ''],
            'need_help' => ['enabled' => true, 'days' => 7, 'audience' => 'all', 'path' => ''],
            'checkin' => ['enabled' => true, 'days' => 30, 'cooldown' => 60, 'audience' => 'all', 'path' => ''],
            'win_back' => ['enabled' => true, 'days' => 90, 'cooldown' => 180, 'audience' => 'all', 'coupon_code' => '', 'path' => ''],
            'digest' => ['enabled' => true, 'days' => 7, 'audience' => 'all', 'path' => ''],
        ];
    }

    public function settings(): array
    {
        return $this->settings->get('engagement');
    }

    /** Partner's choice: follow FyndMyTrip's journey, its own, or none. */
    public function modeFor(?Tenant $brand): string
    {
        if (! $brand || $brand->type === Tenant::TYPE_MASTER) {
            return self::MODE_MASTER;
        }
        $mode = data_get($brand->config, 'engagement.mode', self::MODE_MASTER);
        if ($mode === self::MODE_OWN && ! ($this->settings()['partners_may_run_own'] ?? true)) {
            return self::MODE_MASTER;
        }

        return in_array($mode, [self::MODE_MASTER, self::MODE_OWN, self::MODE_OFF], true) ? $mode : self::MODE_MASTER;
    }

    /** The steps in force for a brand (a partner's own over FyndMyTrip's). */
    public function stepsFor(?Tenant $brand): array
    {
        $steps = array_replace_recursive(self::defaultSteps(), (array) ($this->settings()['steps'] ?? []));
        if ($brand && $this->modeFor($brand) === self::MODE_OWN) {
            $steps = array_replace_recursive($steps, (array) data_get($brand->config, 'engagement.steps', []));
        }

        return array_intersect_key($steps, self::STEPS);
    }

    public function brandFor(User $user): ?Tenant
    {
        return app(BrandAccess::class)->brandOf($user->tenant);
    }

    public function siteUrl(?Tenant $brand): string
    {
        $base = $brand && $brand->type !== Tenant::TYPE_MASTER ? PdfBranding::siteUrl($brand) : null;

        return rtrim($base ?: (string) config('app.frontend_url'), '/');
    }

    /* ------------------------------------------------------------------ run */

    /**
     * One pass (every 15 minutes): due journey steps, scheduled
     * announcements, new coupons, and conversions.
     *
     * @return array{sent:int, announcements:int, conversions:int, skipped:?string}
     */
    public function run(?CarbonInterface $now = null, bool $ignoreWindow = false): array
    {
        $now = $now ? Carbon::instance($now) : now();
        $c = $this->settings();
        $out = ['sent' => 0, 'announcements' => 0, 'conversions' => $this->attributeConversions($now), 'skipped' => null];
        if (! ($c['enabled'] ?? true)) {
            $out['skipped'] = 'Customer journeys are switched off.';

            return $out;
        }
        if (empty($c['started_at'])) {
            // Journeys start for accounts created from today; older accounts
            // only get the "quiet account" emails, digest and announcements.
            $this->settings->put('engagement', ['started_at' => $now->toIso8601String()]);
            $c = $this->settings();
        }
        if (! $ignoreWindow && ! $this->inSendWindow($now)) {
            $out['skipped'] = 'Outside the sending hours.';

            return $out;
        }

        if ($c['auto_announce_coupons'] ?? true) {
            $this->announceNewCoupons($now);
        }
        $budget = max(1, (int) ($c['batch_size'] ?? 300));
        foreach (EngagementAnnouncement::query()->where('status', 'scheduled')->where(fn ($q) => $q->whereNull('send_at')->orWhere('send_at', '<=', $now))->orderBy('id')->get() as $a) {
            $out['announcements']++;
            $budget -= $this->sendAnnouncement($a, $budget);
            if ($budget <= 0) {
                return $out;
            }
        }

        foreach ($this->programmes() as [$brandIds, $brand]) {
            foreach ($this->stepsFor($brand) as $step => $cfg) {
                if (! ($cfg['enabled'] ?? false) || $budget <= 0) {
                    continue;
                }
                foreach ($this->dueUsers($step, $cfg, $brandIds, $now, $budget * 3) as $user) {
                    if ($budget <= 0) {
                        break;
                    }
                    if ($this->sendStep($user, $step, now: $now)) {
                        $out['sent']++;
                        $budget--;
                    }
                }
            }
        }

        return $out;
    }

    public function inSendWindow(CarbonInterface $now): bool
    {
        $c = $this->settings();
        $tz = $c['timezone'] ?? 'Asia/Kolkata';
        try {
            $h = (int) Carbon::instance($now)->setTimezone($tz)->format('G');
        } catch (Throwable) {
            $h = (int) $now->format('G');
        }

        return $h >= (int) ($c['send_from_hour'] ?? 9) && $h < (int) ($c['send_until_hour'] ?? 20);
    }

    /** @return list<array{0: int[], 1: ?Tenant}> brands grouped by whose journey they follow */
    protected function programmes(): array
    {
        $brands = Tenant::query()->whereIn('type', [Tenant::TYPE_MASTER, Tenant::TYPE_WHITE_LABEL])->get();
        $master = $brands->firstWhere('type', Tenant::TYPE_MASTER);
        $followMaster = [];
        $own = [];
        foreach ($brands as $b) {
            match ($this->modeFor($b)) {
                self::MODE_MASTER => $followMaster[] = $b->id,
                self::MODE_OWN => $own[] = [[$b->id], $b],
                default => null,
            };
        }

        return array_merge($followMaster ? [[$followMaster, $master]] : [], $own);
    }

    /** People of these brands: their customers and their agents. */
    public function scopeBrands(Builder $q, array $brandIds): Builder
    {
        return $q->where(function ($w) use ($brandIds) {
            $w->where(fn ($c) => $c->where('users.role', User::ROLE_CUSTOMER)->whereIn('users.tenant_id', $brandIds))
                ->orWhere(fn ($a) => $a->where('users.role', User::ROLE_AGENT)->whereIn('users.tenant_id',
                    Tenant::query()->select('id')->whereIn('parent_tenant_id', $brandIds)->where('type', Tenant::TYPE_AGENT)));
        });
    }

    protected function reachable(): Builder
    {
        return User::query()->where('users.status', User::STATUS_ACTIVE)->where('users.is_guest', false)->whereNull('users.erased_at')
            ->whereNotNull('users.email')->where('users.email', '!=', '')->where('users.engagement_opt_out', false)
            ->whereIn('users.role', [User::ROLE_CUSTOMER, User::ROLE_AGENT]);
    }

    protected function audience(Builder $q, string $audience): Builder
    {
        return match ($audience) {
            'customers' => $q->where('users.role', User::ROLE_CUSTOMER),
            'agents' => $q->where('users.role', User::ROLE_AGENT),
            default => $q,
        };
    }

    protected function hasBooked(): \Closure
    {
        return fn ($b) => $b->select(DB::raw(1))->from('bookings')->whereColumn('bookings.created_by_user_id', 'users.id');
    }

    /** People due this step now (a candidate list; sendStep re-checks everything). */
    protected function dueUsers(string $step, array $cfg, array $brandIds, Carbon $now, int $limit)
    {
        $def = self::STEPS[$step];
        $days = max(0, (int) ($cfg['days'] ?? 0));
        $started = Carbon::parse($this->settings()['started_at'] ?? $now);
        $q = $this->audience($this->scopeBrands($this->reachable(), $brandIds), $cfg['audience'] ?? 'all');
        if (! empty($def['agents_only'])) {
            $q->where('users.role', User::ROLE_AGENT);
        }
        if ($def['marketing']) {
            $q->where('users.marketing_consent', true);
        }
        $notSent = fn ($since = null) => fn ($m) => $m->select(DB::raw(1))->from('engagement_messages')->whereColumn('engagement_messages.user_id', 'users.id')
            ->where('engagement_messages.step', $step)->when($since, fn ($x) => $x->where('engagement_messages.sent_at', '>=', $since));

        switch ($def['trigger']) {
            case 'after_signup':
            case 'no_booking':
                // Only new accounts, and never weeks late.
                $q->where('users.created_at', '>=', $started)->where('users.created_at', '<=', $now->copy()->subDays($days))
                    ->where('users.created_at', '>=', $now->copy()->subDays($days + 14))->whereNotExists($notSent());
                if ($def['trigger'] === 'no_booking') {
                    $q->whereNotExists($this->hasBooked());
                }
                break;
            case 'idle':
                $cut = $now->copy()->subDays(max(1, $days));
                $q->where('users.created_at', '<', $cut)
                    ->where(fn ($w) => $w->whereNull('users.last_active_at')->orWhere('users.last_active_at', '<', $cut))
                    ->where(fn ($w) => $w->whereNull('users.last_login_at')->orWhere('users.last_login_at', '<', $cut))
                    ->whereNotExists(fn ($b) => $b->select(DB::raw(1))->from('bookings')->whereColumn('bookings.created_by_user_id', 'users.id')->where('bookings.created_at', '>=', $cut))
                    ->whereNotExists($notSent($now->copy()->subDays(max($days, (int) ($cfg['cooldown'] ?? $days)))));
                break;
            case 'repeat':
                $q->where('users.created_at', '<=', $now->copy()->subDays(2))->whereNotExists($notSent($now->copy()->subDays(max(1, $days))->addHour()));
                break;
        }

        return $q->select('users.*')->orderBy('users.id')->limit($limit)->get();
    }

    /* ----------------------------------------------------------------- send */

    /**
     * Sends one journey step to one person if they are still due it.
     * $force skips timing, caps and "already sent" (admin test sends).
     */
    public function sendStep(User $user, string $step, bool $force = false, ?CarbonInterface $now = null, ?string $to = null, ?Tenant $brandOverride = null): ?EngagementMessage
    {
        $def = self::STEPS[$step] ?? null;
        if (! $def) {
            return null;
        }
        $now ??= now();
        $brand = $brandOverride ?? $this->brandFor($user);
        $kind = $user->role === User::ROLE_AGENT ? 'agent' : 'customer';
        $event = $def['events'][$kind] ?? null;
        $cfg = $this->stepsFor($brand)[$step] ?? [];
        if (! $event) {
            return null;
        }
        if (! $force) {
            if (! ($this->settings()['enabled'] ?? true) || $this->modeFor($brand) === self::MODE_OFF || ! ($cfg['enabled'] ?? false)) {
                return null;
            }
            if (! $this->reachable()->whereKey($user->id)->exists() || ! $this->fitsAudience($user, $cfg['audience'] ?? 'all')) {
                return null;
            }
            if ($def['marketing'] && ! $user->marketing_consent) {
                return null;
            }
            if ($step === 'verify_reminder' && ! $this->awaitingVerification($user)) {
                return null;
            }
            if ($def['trigger'] !== 'idle' && $def['trigger'] !== 'repeat'
                && EngagementMessage::query()->where('user_id', $user->id)->where('step', $step)->exists()) {
                return null;
            }
            if (! $this->underCaps($user, $def['marketing'], $step, $now)) {
                return null;
            }
        }

        $vars = $this->varsFor($user, $brand, $step, $cfg);
        $msg = $this->deliver($user, $brand, $step, $event, $vars, $this->targetFor($user, $brand, $step, $cfg), $def['marketing'], null, $to, (bool) ($vars['__ai'] ?? false));

        return $msg;
    }

    /** Welcome at sign-up, sent straight away (outside the 15-minute run). */
    public function welcome(User $user): void
    {
        try {
            $this->sendStep($user->fresh(), 'welcome');
        } catch (Throwable $e) {
            Log::warning('Welcome email failed: '.$e->getMessage());
        }
    }

    protected function fitsAudience(User $user, string $audience): bool
    {
        return $audience === 'all' || ($audience === 'customers' && $user->role === User::ROLE_CUSTOMER) || ($audience === 'agents' && $user->role === User::ROLE_AGENT);
    }

    /** One journey email a day at most; offer emails capped per week. */
    protected function underCaps(User $user, bool $marketing, string $step, CarbonInterface $now): bool
    {
        if ($step !== 'welcome' && EngagementMessage::query()->where('user_id', $user->id)->where('step', '!=', 'welcome')
            ->where('sent_at', '>', Carbon::instance($now)->subHours(20))->exists()) {
            return false;
        }
        if ($marketing) {
            $cap = max(0, (int) ($this->settings()['max_marketing_per_week'] ?? 3));

            return EngagementMessage::query()->where('user_id', $user->id)->where('marketing', true)
                ->where('sent_at', '>', Carbon::instance($now)->subDays(7))->count() < $cap;
        }

        return true;
    }

    public function awaitingVerification(User $user): bool
    {
        if ($user->role !== User::ROLE_AGENT || ! $user->tenant) {
            return false;
        }

        return in_array(data_get($user->tenant->config, 'signup.kyc'), AgentVerificationGate::BLOCKED, true);
    }

    protected function targetFor(User $user, ?Tenant $brand, string $step, array $cfg): string
    {
        $kind = $user->role === User::ROLE_AGENT ? 'agent' : 'customer';
        $path = trim((string) ($cfg['path'] ?? '')) ?: (self::PATHS[$step][$kind] ?? '/');
        if ($kind === 'agent' && in_array($step, ['welcome', 'services_tour'], true) && $this->awaitingVerification($user)) {
            $path = '/business-verification';
        }
        if ($step === 'checkin' && ($search = $this->lastSearch($user))) {
            $path = $this->searchPath($search);
        }

        return $this->url($brand, $path, $step);
    }

    public function url(?Tenant $brand, string $path, string $campaign): string
    {
        if (preg_match('~^https?://~i', $path)) {
            $u = $path; // admins may point a button at any page of their site
        } else {
            $u = $this->siteUrl($brand).'/'.ltrim($path, '/');
        }
        $sep = str_contains($u, '?') ? '&' : '?';

        return $u.$sep.http_build_query(['utm_source' => 'email', 'utm_medium' => 'journey', 'utm_campaign' => $campaign]);
    }

    protected function deliver(User $user, ?Tenant $brand, string $step, string $event, array $vars, string $target, bool $marketing, ?int $announcementId = null, ?string $to = null, bool $ai = false): ?EngagementMessage
    {
        $token = Str::random(32);
        $msg = EngagementMessage::query()->create([
            'tenant_id' => $brand?->id, 'user_id' => $user->id, 'step' => $step, 'announcement_id' => $announcementId,
            'marketing' => $marketing, 'ai_written' => $ai, 'token' => $token, 'target_url' => $target, 'sent_at' => now(),
        ]);
        $vars['cta_url'] = url('/api/e/c/'.$token);
        $vars['open_pixel_url'] = url('/api/e/o/'.$token);
        $vars['unsubscribe_url'] = EmailPreferencesController::link((string) $user->email);
        unset($vars['__ai']);
        try {
            $log = $this->notify->send($event, 'email', $to ?: (string) $user->email, $vars, $brand);
        } catch (Throwable $e) {
            Log::warning("Journey email {$event} failed: ".$e->getMessage());
            $log = null;
        }
        if (! $log || $log->status === 'failed') {
            // Template switched off or the mail server refused: try again next run.
            $msg->delete();

            return null;
        }
        $msg->forceFill(['notification_log_id' => $log->id])->save();

        return $msg;
    }

    /* ----------------------------------------------------------------- vars */

    public function varsFor(User $user, ?Tenant $brand, string $step, array $cfg = []): array
    {
        $b = TenantMailBranding::resolve($brand);
        $agent = $user->role === User::ROLE_AGENT;
        $vars = [
            'customer_name' => Str::of((string) $user->name)->before(' ')->value() ?: 'there',
            'full_name' => $user->name,
            'company_name' => $agent ? (string) ($user->tenant?->name ?? '') : '',
            'brand_name' => $b['brand_name'], 'support_email' => $b['support_email'], 'support_phone' => $b['support_phone'] ?? '',
            'site_url' => $this->siteUrl($brand),
            'coupon_code' => '', 'coupon_line' => '', 'offer_text' => '', 'personal_note' => '', 'trip' => '', 'offers_list' => '',
        ];
        if (! empty(self::STEPS[$step]['coupon'])) {
            $code = trim((string) ($cfg['coupon_code'] ?? ''));
            $coupon = $code !== '' ? $this->liveCoupon($code, $brand) : null;
            if ($coupon) {
                $vars['coupon_code'] = $coupon->code;
                $vars['coupon_line'] = 'Use code '.$coupon->code.' for '.$this->couponValue($coupon).' off'.($coupon->valid_to ? ' (valid till '.$coupon->valid_to->format('d M Y').')' : '').'.';
            } else {
                $vars['coupon_line'] = $agent ? 'Your partner fares and commission are ready for your first booking.' : 'Our lowest fares are waiting for your first trip.';
            }
        }
        if ($step === 'checkin') {
            [$note, $ai] = $this->personalNote($user, $brand);
            $vars['personal_note'] = $note;
            $vars['__ai'] = $ai;
            $vars['trip'] = $this->lastSearch($user)?->summary ?? '';
        }
        if ($step === 'digest') {
            $vars['offers_list'] = $this->digestLines($brand) ?: 'New fares and holiday packages are added every day.';
        }

        return $vars;
    }

    protected function liveCoupon(string $code, ?Tenant $brand): ?Coupon
    {
        $c = Coupon::query()->where('code', strtoupper($code))->where('status', Coupon::STATUS_ACTIVE)
            ->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $brand?->id))->first();

        return $c && $c->isCurrentlyValid() ? $c : null;
    }

    public function couponValue(Coupon $c): string
    {
        return $c->discount_type === Coupon::DISCOUNT_PERCENTAGE
            ? rtrim(rtrim(number_format((float) $c->value, 2), '0'), '.').'%'
            : '₹'.number_format((float) $c->value, 0);
    }

    protected function lastSearch(User $user): ?SearchEvent
    {
        return SearchEvent::query()->where('user_id', $user->id)->orderByDesc('searched_at')->first();
    }

    protected function searchPath(SearchEvent $ev): string
    {
        $q = $ev->query ?? [];
        $params = match ($ev->module) {
            'hotel' => ['city' => $q['city'] ?? '', 'check_in' => $q['check_in_date'] ?? ''],
            default => ['from' => $q['origin'] ?? '', 'to' => $q['destination'] ?? ''],
        };
        $date = $ev->travel_date && $ev->travel_date->isFuture() ? $ev->travel_date->toDateString() : null;
        if ($date && $ev->module !== 'hotel') {
            $params['date'] = $date;
        }

        return (self::SERVICE_PATHS[$ev->module] ?? '/').'?'.http_build_query(array_filter($params));
    }

    /**
     * The "can we help you book?" paragraph. With an AI model connected
     * (AI & automation → your AI) it is written for this person from what
     * they searched and booked; otherwise rules write it.
     *
     * @return array{0: string, 1: bool} text, written by AI
     */
    public function personalNote(User $user, ?Tenant $brand): array
    {
        $search = $this->lastSearch($user);
        $last = Booking::withoutTenantScope()->where('created_by_user_id', $user->id)->latest('id')->first();
        $agent = $user->role === User::ROLE_AGENT;
        $brandName = TenantMailBranding::resolve($brand)['brand_name'];

        if ($search) {
            $rule = "You were looking at {$search->summary}".($search->travel_date ? ' for '.$search->travel_date->format('d M') : '').'. Fares change every day, so we can check the best one for you now. Tap below to pick up where you left off, or reply to this email and our team will find options for you.';
        } elseif ($last) {
            $rule = 'Thank you for booking your '.$last->module.' with us. Planning the next one? We can line up the best options for you: tap below, or reply with where and when you would like to go.';
        } else {
            $rule = $agent
                ? 'Your partner account is ready to earn: live fares on flights, hotels, buses and holidays, with your commission on every booking. Tap below to make your first booking, or reply and our partner desk will walk you through it.'
                : 'Tell us where you would like to go next. Flights, hotels, holidays and visas are all in one place, and our team can help you plan. Tap below to start, or simply reply to this email.';
        }

        $c = $this->settings();
        $ai = app(AiProvider::class);
        if (($c['use_ai'] ?? true) && $ai->enabled()) {
            $facts = array_filter([
                'Recipient: '.($agent ? 'a travel agent who booked through our B2B portal' : 'a traveller with an account'),
                'First name: '.(Str::of((string) $user->name)->before(' ')->value() ?: 'there'),
                $search ? "Last search: {$search->module} {$search->summary}".($search->travel_date ? ' on '.$search->travel_date->toDateString() : '') : null,
                $last ? "Last booking: {$last->module} on ".$last->created_at?->toDateString() : 'No bookings yet',
            ]);
            $reply = $ai->complete(
                "You write one short, warm paragraph (2-3 sentences, under 70 words) for a {$brandName} email to someone who has not visited for a while. Offer help to book their next trip. Use only the facts given. No greeting, no sign-off, no links, no prices, no promises of discounts.",
                [['role' => 'user', 'text' => implode("\n", $facts)]],
                200, 'insights', $user->id,
            );
            $reply = trim((string) preg_replace('~https?://\S+~', '', (string) $reply));
            if ($reply !== '' && mb_strlen($reply) <= 600) {
                return [$reply, true];
            }
        }

        return [$rule, false];
    }

    protected function digestLines(?Tenant $brand): string
    {
        $lines = [];
        $coupons = Coupon::query()->where('status', Coupon::STATUS_ACTIVE)->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $brand?->id))
            ->orderByDesc('id')->limit(10)->get()->filter->isCurrentlyValid()->take(3);
        foreach ($coupons as $c) {
            $mods = (array) ($c->applicable_modules ?? []);
            $lines[] = '• Code '.$c->code.': '.$this->couponValue($c).' off'.($mods ? ' on '.implode(', ', $mods) : '');
        }
        try {
            $packages = \App\Domains\Holiday\Models\HolidayPackage::query()->where('status', 'active')
                ->when($brand && $brand->type !== Tenant::TYPE_MASTER, fn ($q) => $q->where(fn ($w) => $w->where('tenant_id', $brand->id)->orWhere('share_with_network', true)),
                    fn ($q) => $q->where(fn ($w) => $w->whereNull('tenant_id')->orWhere('share_on_platform_site', true)))
                ->orderByDesc('id')->limit(3)->pluck('name');
            foreach ($packages as $name) {
                $lines[] = '• New holiday: '.$name;
            }
        } catch (Throwable) {
        }

        return implode("\n", $lines);
    }

    /* -------------------------------------------------------- announcements */

    /** People an announcement would reach (offers consent required). */
    public function announcementAudience(EngagementAnnouncement|array $a): Builder
    {
        $a = is_array($a) ? new EngagementAnnouncement($a) : $a;
        $brandIds = $a->tenant_id ? [(int) $a->tenant_id] : collect($this->programmes())->pluck(0)->flatten()->all();
        $q = $this->audience($this->scopeBrands($this->reachable(), $brandIds ?: [0]), $a->audience ?: 'all')->where('users.marketing_consent', true);
        if (! $a->tenant_id) {
            // FyndMyTrip's own announcement: not to partners that switched journeys off.
            $off = Tenant::query()->where('type', Tenant::TYPE_WHITE_LABEL)->get()->filter(fn ($t) => $this->modeFor($t) === self::MODE_OFF)->pluck('id')->all();
            if ($off) {
                $q->whereNotIn('users.id', $this->scopeBrands(User::query()->select('users.id'), $off));
            }
        }
        if ($a->interest && in_array($a->interest, self::SERVICES, true)) {
            $svc = $a->interest;
            $q->where(fn ($w) => $w->whereExists(fn ($b) => $b->select(DB::raw(1))->from('bookings')->whereColumn('bookings.created_by_user_id', 'users.id')->where('bookings.module', $svc))
                ->orWhereExists(fn ($s) => $s->select(DB::raw(1))->from('search_events')->whereColumn('search_events.user_id', 'users.id')->where('search_events.module', $svc)));
        }
        $now = now();
        match ($a->activity ?: 'any') {
            'new' => $q->where('users.created_at', '>=', $now->copy()->subDays(30)),
            'active' => $q->where(fn ($w) => $w->where('users.last_active_at', '>=', $now->copy()->subDays(30))->orWhere('users.last_login_at', '>=', $now->copy()->subDays(30))),
            'idle' => $q->where(fn ($w) => $w->whereNull('users.last_active_at')->orWhere('users.last_active_at', '<', $now->copy()->subDays(30)))
                ->where(fn ($w) => $w->whereNull('users.last_login_at')->orWhere('users.last_login_at', '<', $now->copy()->subDays(30))),
            'never_booked' => $q->whereNotExists($this->hasBooked()),
            'booked' => $q->whereExists($this->hasBooked()),
            default => null,
        };

        return $q;
    }

    /** Sends (part of) an announcement; returns how many emails went out. */
    public function sendAnnouncement(EngagementAnnouncement $a, int $limit = 1000): int
    {
        $a->forceFill(['status' => 'sending'])->save();
        $brandFixed = $a->tenant_id ? Tenant::query()->find($a->tenant_id) : null;
        $users = $this->announcementAudience($a)
            ->whereNotExists(fn ($m) => $m->select(DB::raw(1))->from('engagement_messages')->whereColumn('engagement_messages.user_id', 'users.id')->where('engagement_messages.announcement_id', $a->id))
            ->select('users.*')->orderBy('users.id')->limit($limit + 1)->get();
        $n = 0;
        foreach ($users->take($limit) as $u) {
            if (! $this->underCaps($u, true, 'announcement', now())) {
                continue;
            }
            $brand = $brandFixed ?? $this->brandFor($u);
            $b = TenantMailBranding::resolve($brand);
            $vars = [
                'customer_name' => Str::of((string) $u->name)->before(' ')->value() ?: 'there',
                'offer_title' => $a->title, 'offer_text' => $a->body,
                'coupon_line' => $a->coupon_code ? 'Coupon code: '.$a->coupon_code : '',
                'coupon_code' => (string) $a->coupon_code,
                'cta_label' => $a->cta_label ?: 'Book now',
                'brand_name' => $b['brand_name'], 'support_email' => $b['support_email'], 'support_phone' => $b['support_phone'] ?? '',
            ];
            $path = $a->cta_path ?: ($a->interest ? (self::SERVICE_PATHS[$a->interest] ?? '/') : '/');
            if ($this->deliver($u, $brand, 'announcement', 'engage_announcement', $vars, $this->url($brand, $path, 'announcement-'.$a->id), true, $a->id)) {
                $n++;
            }
        }
        $done = $users->count() <= $limit;
        $a->forceFill(['sent_count' => $a->sent_count + $n, 'status' => $done ? 'sent' : 'scheduled', 'sent_at' => $done ? now() : $a->sent_at])->save();

        return max($n, 1);
    }

    /** New live coupons become announcements to the people they apply to. */
    public function announceNewCoupons(CarbonInterface $now): int
    {
        $started = Carbon::parse($this->settings()['started_at'] ?? $now);
        $n = 0;
        $coupons = Coupon::query()->where('status', Coupon::STATUS_ACTIVE)->where('created_at', '>=', $started)
            ->whereNotIn('id', EngagementAnnouncement::query()->whereNotNull('coupon_id')->select('coupon_id'))->limit(20)->get();
        foreach ($coupons as $c) {
            if (! $c->isCurrentlyValid()) {
                continue;
            }
            $brand = $c->tenant_id ? Tenant::query()->find($c->tenant_id) : null;
            if ($brand && ! in_array($brand->type, [Tenant::TYPE_MASTER, Tenant::TYPE_WHITE_LABEL], true)) {
                continue; // an agent's own coupon is for its own customers
            }
            $mods = array_values(array_intersect(self::SERVICES, (array) ($c->applicable_modules ?? [])));
            $what = $mods ? implode(', ', array_map(fn ($m) => $m === 'activity' ? 'activities' : $m.'s', $mods)) : 'every booking';
            EngagementAnnouncement::query()->create([
                'tenant_id' => $brand && $brand->type === Tenant::TYPE_WHITE_LABEL ? $brand->id : null,
                'kind' => 'coupon', 'coupon_id' => $c->id, 'coupon_code' => $c->code,
                'title' => 'New code '.$c->code.': '.$this->couponValue($c).' off '.$what,
                'body' => 'A new coupon is live: '.$this->couponValue($c).' off '.$what
                    .((float) $c->min_booking_amount > 0 ? ' on bookings over ₹'.number_format((float) $c->min_booking_amount, 0) : '')
                    .($c->valid_to ? ', valid till '.$c->valid_to->format('d M Y') : '').'. Apply it at checkout.',
                'cta_label' => 'Use the code', 'cta_path' => count($mods) === 1 ? (self::SERVICE_PATHS[$mods[0]] ?? '/') : '/',
                'audience' => 'all', 'interest' => count($mods) === 1 ? $mods[0] : null, 'activity' => 'any',
                'status' => 'scheduled', 'send_at' => $now,
            ]);
            $n++;
        }

        return $n;
    }

    /* ------------------------------------------------------------- tracking */

    public function recordClick(string $token): ?string
    {
        $m = EngagementMessage::query()->where('token', $token)->first();
        if (! $m) {
            return null;
        }
        $m->forceFill(['clicks' => $m->clicks + 1, 'clicked_at' => $m->clicked_at ?? now(), 'opened_at' => $m->opened_at ?? now()])->save();
        User::query()->whereKey($m->user_id)->update(['last_active_at' => now()]);

        return $m->target_url;
    }

    public function recordOpen(string $token): void
    {
        EngagementMessage::query()->where('token', $token)->whereNull('opened_at')->update(['opened_at' => now()]);
    }

    /** A paid booking within attribution_days of a click is that email's conversion. */
    public function attributeConversions(?CarbonInterface $now = null): int
    {
        $now ??= now();
        $days = max(1, (int) ($this->settings()['attribution_days'] ?? 7));
        $n = 0;
        $open = EngagementMessage::query()->whereNotNull('clicked_at')->whereNull('converted_at')
            ->where('clicked_at', '>=', Carbon::instance($now)->subDays($days))->orderBy('clicked_at')->limit(500)->get();
        foreach ($open as $m) {
            $booking = Booking::withoutTenantScope()->where('created_by_user_id', $m->user_id)
                ->whereIn('status', [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED])
                ->where('created_at', '>=', $m->clicked_at)->where('created_at', '<=', $m->clicked_at->copy()->addDays($days))
                ->whereNotIn('id', EngagementMessage::query()->whereNotNull('booking_id')->select('booking_id'))
                ->orderBy('created_at')->first();
            if ($booking) {
                $m->forceFill(['converted_at' => $booking->created_at, 'booking_id' => $booking->id, 'revenue' => $booking->total_amount])->save();
                $n++;
            }
        }

        return $n;
    }

    /** Sent / opened / clicked / booked / revenue per step (and per announcement). */
    public function stats(?array $tenantIds = null, int $days = 90): array
    {
        $q = EngagementMessage::query()->where('sent_at', '>=', now()->subDays($days))
            ->when($tenantIds !== null, fn ($x) => $x->whereIn('tenant_id', $tenantIds));
        $rows = (clone $q)->groupBy('step')->selectRaw('step, COUNT(*) as sent, COUNT(opened_at) as opened, COUNT(clicked_at) as clicked, COUNT(converted_at) as booked, COALESCE(SUM(revenue),0) as revenue')->get()->keyBy('step');
        $by = [];
        foreach ([...array_keys(self::STEPS), 'announcement'] as $s) {
            $r = $rows[$s] ?? null;
            $sent = (int) ($r->sent ?? 0);
            $by[$s] = ['step' => $s, 'label' => self::STEPS[$s]['label'] ?? 'Announcements', 'sent' => $sent, 'opened' => (int) ($r->opened ?? 0),
                'clicked' => (int) ($r->clicked ?? 0), 'booked' => (int) ($r->booked ?? 0), 'revenue' => round((float) ($r->revenue ?? 0), 2),
                'click_rate' => $sent ? round(100 * ($r->clicked ?? 0) / $sent, 1) : 0, 'booking_rate' => $sent ? round(100 * ($r->booked ?? 0) / $sent, 1) : 0];
        }
        $tot = (clone $q)->selectRaw('COUNT(*) as sent, COUNT(opened_at) as opened, COUNT(clicked_at) as clicked, COUNT(converted_at) as booked, COALESCE(SUM(revenue),0) as revenue')->first();

        return ['days' => $days, 'steps' => array_values($by), 'totals' => [
            'sent' => (int) $tot->sent, 'opened' => (int) $tot->opened, 'clicked' => (int) $tot->clicked, 'booked' => (int) $tot->booked, 'revenue' => round((float) $tot->revenue, 2),
        ]];
    }
}
