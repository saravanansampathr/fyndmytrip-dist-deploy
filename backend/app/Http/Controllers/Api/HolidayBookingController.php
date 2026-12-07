<?php

namespace App\Http\Controllers\Api;

use App\Domains\Auth\Services\GuestCheckoutService;
use App\Domains\Booking\Models\Booking;
use App\Domains\Holiday\Models\HolidayPackage;
use App\Domains\Holiday\Services\HolidayPricing;
use App\Domains\Pricing\Services\GroupPricingService;
use App\Domains\Suppliers\Services\MarkupService;
use App\Domains\Tenancy\Services\TenantContext;
use App\Domains\Wallet\Models\Wallet;
use App\Http\Controllers\Controller;
use App\Http\Resources\BookingResource;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Turns a browsed HolidayPackage into a real Booking (module = 'holiday'),
 * reusing the single generic booking schema per Booking's own docblock —
 * no separate holiday_bookings table. Unlike FlightBookingController::
 * hold(), there is no live supplier price-check step here (the package's
 * catalog sell_price already IS the confirmed retail price, computed at
 * +10% over the supplier net price when the package/tier was saved — see
 * HolidayPackage::priceWithMarkup()), so this goes straight from "picked a
 * package + traveler mix" to a held booking. Traveler occupancy_type is
 * holiday-specific detail that doesn't belong on the generic
 * BookingPassenger row, so it lives in metadata.travelers alongside a
 * snapshot of the itinerary at booking time (so a later catalog edit never
 * changes what a customer already booked).
 *
 * Two markup layers stack here — the backlog gap flagged as "Partners and
 * agents or Whitelabel users need option to keep markup on holidays what
 * they're getting from admin": HolidayPackage::priceWithMarkup() already
 * bakes in the DMC/admin's own catalog markup (package sell_price vs
 * net_price) — that part was already live. What was missing is a SECOND,
 * per-tenant markup on top of that catalog price, via the very same
 * MarkupRuleController/MarkupService every other module already uses
 * (module=holiday was already a selectable option there, it just had no
 * effect until now) — so an Agent or White-Label reselling this package
 * can mark it up again for their own customers, capped the same
 * ancestor-ceiling way flight markup is.
 */
class HolidayBookingController extends Controller
{
    public function __construct(protected MarkupService $markupService) {}

    public function store(Request $request, string $slug)
    {
        $booking = $this->createBookingForUser($request, $slug, $request->user());

        return response()->json(['data' => new BookingResource($booking)], 201);
    }

    /**
     * Guest checkout: no auth:sanctum on this route (see routes/api.php),
     * so a visitor can book without an account. The guest is never signed
     * in to an account: the booking is held for a private guest user with
     * no email, phone or password, the guest's email and phone go on the
     * booking as its contact details, and the token returned only works for
     * this booking's own pages. See GuestCheckoutService for why.
     */
    public function guestStore(Request $request, string $slug)
    {
        $tenant = $request->attributes->get('resolved_tenant') ?? app(TenantContext::class)->get();
        abort_if(! $tenant, 422, 'Unable to resolve which storefront this booking is for.');

        // Never signs in to an account — see GuestCheckoutService.
        $guestCheckout = app(GuestCheckoutService::class);
        $guest = $guestCheckout->validate($request);
        $request->validate(self::bookingRules());
        $this->findBookable($slug, null);

        $user = $guestCheckout->createGuest($tenant, $guest);
        try {
            $booking = $this->createBookingForUser($request, $slug, $user, asGuest: true);
        } catch (\Throwable $e) {
            $guestCheckout->discard($user);
            throw $e;
        }

        return $guestCheckout->respond($request, $user, [
            'data' => (new BookingResource($booking))->resolve($request),
        ]);
    }

    /**
     * Shared by store() (logged-in customer/agent) and guestStore() (fresh
     * account just created for a guest) — everything past "who is booking
     * this" is identical either way.
     */
    protected function createBookingForUser(Request $request, string $slug, User $user, bool $asGuest = false): Booking
    {
        $package = $this->findBookable($slug, $asGuest ? null : $user);
        $data = $request->validate(self::bookingRules());
        $errors = [];
        foreach ($data['travelers'] as $i => $t) {
            if ($problem = \App\Support\TravellerRules::holidayTypeProblem($t['occupancy_type'], $t['dob'] ?? null, $data['travel_date'])) {
                $errors["travelers.$i.dob"] = 'Traveller '.($i + 1).': '.$problem;
            }
        }
        \App\Support\TravellerRules::throwIf($errors);

        $this->assertAvailable($package, $data['travel_date'], $data['travelers']);
        $priced = $this->priceTravelers($package, $data['travelers'], $user->tenant, $user, $data['travel_date']);
        ['catalog' => $catalogAmount, 'net' => $netAmount, 'travelers' => $travelers, 'reseller' => $resellerPricing] = $priced;

        $grossAmount = \Brick\Math\BigDecimal::of($resellerPricing['gross_amount']);
        $tcs = $this->taxesFor($package, (float) $resellerPricing['gross_amount'], $data['pan'] ?? null, $data['contact_email'] ?? $user->email);

        $booking = DB::transaction(function () use ($package, $data, $user, $grossAmount, $netAmount, $catalogAmount, $resellerPricing, $travelers, $tcs, $priced) {
            // Departure seats: lock the rate row and re-check, so two
            // bookings at once cannot both take the last seats.
            if ($priced['rate']) {
                \App\Domains\Holiday\Models\HolidayPackageRate::query()->lockForUpdate()->find($priced['rate']['id']);
                $this->assertAvailable($package, $data['travel_date'], $data['travelers']);
            }

            return Booking::create([
                'tenant_id' => $user->tenant_id,
                'created_by_user_id' => $user->id,
                'channel' => Booking::channelForTenant($user->tenant),
                'module' => Booking::MODULE_HOLIDAY,
                'supplier_code' => $package->supplier_code,
                'gross_amount' => (string) $grossAmount->toScale(2, \Brick\Math\RoundingMode::HALF_UP),
                // Package price + GST + TCS, collected before the booking is confirmed.
                'total_amount' => number_format($tcs['total'], 2, '.', ''),
                'supplier_net_amount' => (string) $netAmount->toScale(2, \Brick\Math\RoundingMode::HALF_UP),
                // Total markup over true supplier cost = the DMC/admin's
                // own catalog markup PLUS this tenant's reseller markup,
                // so it still reads as "full markup vs net" like every
                // other module's Booking row.
                'markup_amount' => (string) $grossAmount->minus($netAmount)->toScale(2, \Brick\Math\RoundingMode::HALF_UP),
                'travel_date_start' => $data['travel_date'],
                'travel_date_end' => \Carbon\Carbon::createFromFormat('Y-m-d', $data['travel_date'])
                    ->addDays($package->duration_nights)->toDateString(),
                'passenger_count' => count($travelers),
                'contact_email' => $data['contact_email'] ?? $user->email,
                'contact_phone' => $data['contact_phone'] ?? $user->phone,
                'currency' => $package->currency,
                'status' => Booking::STATUS_HELD,
                'metadata' => [
                    'package_id' => $package->id,
                    'package_slug' => $package->slug,
                    'package_name' => $package->name,
                    'route_summary' => $package->route_summary,
                    'hotel_category' => $package->hotel_category,
                    'itinerary_snapshot' => $package->itineraryDays->map(fn ($day) => [
                        'day_number' => $day->day_number,
                        'title' => $day->title,
                    ])->all(),
                    'travelers' => $travelers,
                    // Audit trail for the two stacked markup layers — what
                    // the tenant was charged by the platform/DMC (already
                    // inclusive of the catalog markup) vs what it then
                    // added on top for its own customer.
                    'catalog_amount' => (string) $catalogAmount->toScale(2, \Brick\Math\RoundingMode::HALF_UP),
                    'reseller_markup_amount' => $resellerPricing['markup_amount'],
                    // Which price applied: the package's base price or a
                    // month / season / departure rate (Holiday pricing).
                    'pricing_mode' => $package->pricing_mode,
                    'rate' => $priced['rate'],
                    'group_pricing' => $priced['group'],
                ] + ($tcs['gst_amount'] > 0 ? [
                    'package_gst_amount' => number_format($tcs['gst_amount'], 2, '.', ''),
                    'package_gst_rate' => $tcs['gst_rate'],
                ] : []) + ($tcs['tcs_amount'] > 0 ? [
                    'tcs_amount' => number_format($tcs['tcs_amount'], 2, '.', ''),
                    'tcs_rate' => $tcs['tcs_rate'],
                    'tcs_pan' => $tcs['pan'],
                ] : []),
            ]);
        });

        return $booking;
    }

    public static function bookingRules(): array
    {
        return [
            'travel_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'contact_email' => ['nullable', 'email', 'max:191'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            'travelers' => ['required', 'array', 'min:1', 'max:'.self::MAX_TRAVELLERS],
            'travelers.*.name' => ['required', 'string', 'max:191'],
            'travelers.*.occupancy_type' => ['required', 'in:adult_sharing,adult_single,child_with_bed,child_without_bed,infant'],
            'travelers.*.dob' => \App\Support\TravellerRules::dobRule(),
            'travelers.*.title' => ['nullable', 'in:Mr,Mrs,Ms,Miss,Master,Dr'],
            'travelers.*.first_name' => ['nullable', 'string', 'max:80'],
            'travelers.*.last_name' => ['nullable', 'string', 'max:80'],
            'travelers.*.gender' => ['nullable', 'in:male,female,other'],
            'travelers.*.nationality' => ['nullable', 'string', 'size:2'],
            // PAN of the buyer, for TCS on overseas packages.
            'pan' => ['nullable', 'string', 'regex:/^[A-Za-z]{5}[0-9]{4}[A-Za-z]$/'],
        ];
    }

    /**
     * GST and TCS added on top of the package price, as Tax settings say:
     * GST on every package, TCS on overseas ones (on the total with GST).
     *
     * @return array{price: float, gst_rate: float, gst_amount: float, tcs_rate: float, tcs_amount: float, total: float, pan: ?string}
     */
    protected function taxesFor(HolidayPackage $package, float $amount, ?string $pan, ?string $email): array
    {
        $tax = app(\App\Domains\Settings\Services\TaxService::class);
        $international = $package->booking_scope === HolidayPackage::SCOPE_INTERNATIONAL;
        $pan = $pan ? strtoupper($pan) : null;
        $already = $international && $pan ? $tax->overseasPackageSpendThisYear($pan, $email) : ($international ? PHP_FLOAT_MAX / 4 : 0.0);

        return $tax->holidayTaxes($amount, $international, $already) + ['pan' => $international ? $pan : null];
    }

    protected function findBookable(string $slug, ?User $user): HolidayPackage
    {
        return HolidayPackage::query()
            ->where('slug', $slug)
            ->where('status', HolidayPackage::STATUS_ACTIVE)
            ->visibleTo($user)
            ->with(['itineraryDays', 'priceTiers'])
            ->firstOrFail();
    }

    /**
     * POST /packages/{slug}/quote — the exact amount a booking for this
     * traveller mix will be charged (occupancy prices plus the viewer's
     * margin), so the package page shows the real total before booking.
     */
    public function quote(Request $request, string $slug)
    {
        $user = $request->user('sanctum');
        $tenant = $user?->tenant ?? $request->attributes->get('resolved_tenant') ?? app(TenantContext::class)->get();
        abort_if(! $tenant, 422, 'Unable to resolve which storefront this quote is for.');

        $data = $request->validate([
            'travel_date' => ['nullable', 'date_format:Y-m-d'],
            'travelers' => ['required', 'array', 'min:1', 'max:'.self::MAX_TRAVELLERS],
            'travelers.*.occupancy_type' => ['required', 'in:adult_sharing,adult_single,child_with_bed,child_without_bed,infant'],
        ]);

        $package = $this->findBookable($slug, $user);
        $date = $data['travel_date'] ?? null;
        $priced = $this->priceTravelers($package, $data['travelers'], $tenant, $user, $date);
        $unavailable = $date ? app(HolidayPricing::class)->unavailableReason($package, $date, $this->countTravellers($data['travelers'])) : null;

        $tcs = $this->taxesFor($package, (float) $priced['reseller']['gross_amount'], $request->input('pan'), $user?->email);

        return response()->json(['data' => [
            // Package price, then GST and TCS on top (shown line by line).
            'price_amount' => number_format($tcs['price'], 2, '.', ''),
            'gst_rate' => $tcs['gst_rate'],
            'gst_amount' => number_format($tcs['gst_amount'], 2, '.', ''),
            'tcs_rate' => $tcs['tcs_rate'],
            'tcs_amount' => number_format($tcs['tcs_amount'], 2, '.', ''),
            'total_amount' => number_format($tcs['total'], 2, '.', ''),
            'currency' => $package->currency,
            'travelers' => array_map(fn ($t) => ['occupancy_type' => $t['occupancy_type'], 'price' => $t['price']], $priced['travelers']),
            'travel_date' => $date,
            'rate' => $priced['rate'],
            'group_pricing' => $priced['group'],
            'available' => $unavailable === null,
            'unavailable_reason' => $unavailable,
        ]]);
    }

    /** Groups book up to this many travellers on one booking. */
    public const MAX_TRAVELLERS = 60;

    /** Infants ride along: they never count towards a group size or seats. */
    protected function countTravellers(array $travelers): int
    {
        return count(array_filter($travelers, fn ($t) => ($t['occupancy_type'] ?? '') !== 'infant'));
    }

    protected function assertAvailable(HolidayPackage $package, string $date, array $travelers): void
    {
        $reason = app(HolidayPricing::class)->unavailableReason($package, $date, $this->countTravellers($travelers));
        if ($reason) {
            throw ValidationException::withMessages(['travel_date' => $reason]);
        }
    }

    /**
     * Prices every traveller for the travel date (base price, or the month /
     * season / departure rate covering it — HolidayPricing), then the group
     * price for the party size (GroupPricingService, on the catalogue price,
     * never below supplier cost), then this account's own margin on top.
     *
     * @return array{catalog: \Brick\Math\BigDecimal, net: \Brick\Math\BigDecimal, travelers: array, reseller: array{gross_amount: string, markup_amount: string}, rate: ?array, group: ?array}
     */
    protected function priceTravelers(HolidayPackage $package, array $travelersIn, $tenant, ?User $user, ?string $date = null): array
    {
        // "Gross" here is the tenant's own COST — the admin/DMC's catalog
        // price, already inclusive of the platform's own markup — not yet
        // what the tenant charges its customer. That comes from applying
        // this tenant's own MarkupRule (if any) on top.
        $pricing = app(HolidayPricing::class);
        $catalogAmount = \Brick\Math\BigDecimal::zero();
        $netAmount = \Brick\Math\BigDecimal::zero();
        $groupCatalog = \Brick\Math\BigDecimal::zero();
        $groupNet = \Brick\Math\BigDecimal::zero();
        $travelers = [];
        $rate = null;

        foreach ($travelersIn as $traveler) {
            $price = $pricing->priceFor($package, $traveler['occupancy_type'], $date);
            $catalogAmount = $catalogAmount->plus($price['sell_price']);
            $netAmount = $netAmount->plus($price['net_price']);
            if ($traveler['occupancy_type'] !== 'infant') {
                $groupCatalog = $groupCatalog->plus($price['sell_price']);
                $groupNet = $groupNet->plus($price['net_price']);
            }
            if ($price['rate_id']) {
                $rate = ['id' => $price['rate_id'], 'label' => $price['rate_label']];
            }

            $travelers[] = [
                'name' => $traveler['name'] ?? null,
                'title' => $traveler['title'] ?? null,
                'first_name' => $traveler['first_name'] ?? null,
                'last_name' => $traveler['last_name'] ?? null,
                'gender' => $traveler['gender'] ?? null,
                'nationality' => isset($traveler['nationality']) ? strtoupper($traveler['nationality']) : null,
                'occupancy_type' => $traveler['occupancy_type'],
                'dob' => $traveler['dob'] ?? null,
                'price' => $price['sell_price'],
            ];
        }

        $group = null;
        $groupSize = $this->countTravellers($travelersIn);
        $grouping = app(GroupPricingService::class);
        $slab = $tenant ? $grouping->resolve($tenant, Booking::MODULE_HOLIDAY, $groupSize, [
            'user' => $user,
            'role' => $this->markupRoleFor($user),
            'product_id' => $package->id,
            'is_international' => $package->booking_scope === HolidayPackage::SCOPE_INTERNATIONAL,
            'travel_date' => $date,
        ]) : null;
        if ($slab) {
            $saving = $grouping->discount($slab, (string) $groupCatalog, (string) $groupNet, $groupSize, $groupSize);
            if ((float) $saving > 0) {
                $catalogAmount = $catalogAmount->minus($saving);
                $group = $grouping->describe($slab, $saving, $groupSize, $package->currency ?: 'INR');
            }
        }

        $resellerPricing = $this->markupService->applyMarkup(
            $tenant,
            Booking::MODULE_HOLIDAY,
            $this->markupRoleFor($user),
            (string) $catalogAmount->toScale(2, \Brick\Math\RoundingMode::HALF_UP),
            [
                'passenger_count' => count($travelers),
                'destination' => $package->destination_city ?? $package->route_summary,
                'is_international' => $package->booking_scope === HolidayPackage::SCOPE_INTERNATIONAL,
                'supplier_code' => $package->supplier_code,
                'user' => $user,
            ],
        );

        return ['catalog' => $catalogAmount, 'net' => $netAmount, 'travelers' => $travelers, 'reseller' => $resellerPricing, 'rate' => $rate, 'group' => $group];
    }

    /**
     * Mirrors FlightBookingController::markupRoleFor() — kept as a small
     * per-controller duplicate rather than a shared trait, matching this
     * codebase's existing tolerance for the same 4-line role mapping
     * appearing per booking controller.
     */
    protected function markupRoleFor(?User $user): string
    {
        return match ($user?->role) {
            User::ROLE_AGENT, User::ROLE_PARTNER_ADMIN => 'agent',
            User::ROLE_SUB_AGENT => 'sub_agent',
            default => 'b2c',
        };
    }
}
