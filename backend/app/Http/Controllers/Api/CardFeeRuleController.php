<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ListsRecords;
use App\Domains\Booking\Models\Booking;
use App\Domains\Payments\Models\CardFeeRule;
use App\Domains\Payments\Services\CardFeeService;
use App\Domains\Payments\Services\CurrencyService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * Admin → Payments → International card markup. Platform staff set the
 * extra margin added when a customer pays by a card issued outside India
 * (Stripe), per service and per charge currency. See CardFeeService.
 */
class CardFeeRuleController extends Controller
{
    use ListsRecords;

    public const MODULES = [
        Booking::MODULE_FLIGHT, Booking::MODULE_HOTEL, Booking::MODULE_BUS, Booking::MODULE_CAB,
        Booking::MODULE_HOLIDAY, Booking::MODULE_INSURANCE, Booking::MODULE_VISA, Booking::MODULE_CRUISE, Booking::MODULE_ACTIVITY,
    ];

    public function index(Request $request)
    {
        $this->guard($request);

        $rules = CardFeeRule::query()->orderByRaw('module IS NULL DESC')->orderBy('module')->orderByRaw('currency IS NULL DESC')->orderBy('currency');
        $this->applyListFilters($rules, $request, ['status' => 'is_active', 'active' => true, 'search' => ['module', 'currency', 'audience', 'payment_method', 'notes']]);

        return $this->listResponse($rules, $request, null, [
            'options' => [
                'modules' => self::MODULES,
                'currencies' => app(CurrencyService::class)->enabled(),
                'audiences' => ['all' => 'Everyone', 'b2c' => 'Direct customers (B2C)', 'b2b' => 'Partners (B2B)'],
            ],
        ]);
    }

    public function store(Request $request)
    {
        $this->guard($request);

        return response()->json(['data' => CardFeeRule::query()->create($this->validated($request))], 201);
    }

    public function update(Request $request, CardFeeRule $cardFeeRule)
    {
        $this->guard($request);
        $cardFeeRule->update($this->validated($request));

        return response()->json(['data' => $cardFeeRule->fresh()]);
    }

    public function destroy(Request $request, CardFeeRule $cardFeeRule)
    {
        $this->guard($request);
        $cardFeeRule->delete();

        return response()->json(null, 204);
    }

    /** Try a rule set: the markup on an amount for a service, currency and audience. */
    public function preview(Request $request)
    {
        $this->guard($request);
        $d = $request->validate([
            'module' => ['required', 'in:'.implode(',', self::MODULES)],
            'currency' => ['nullable', 'string', 'size:3'],
            'audience' => ['nullable', 'in:b2c,b2b'],
            'amount' => ['required', 'numeric', 'min:1', 'max:100000000'],
        ]);
        $booking = new Booking(['module' => $d['module'], 'channel' => ($d['audience'] ?? 'b2c') === 'b2b' ? 'agent' : Booking::CHANNEL_DIRECT]);
        $q = app(CardFeeService::class)->quote($booking, CardFeeService::METHOD, $d['currency'] ?? null, number_format((float) $d['amount'], 2, '.', ''));

        return response()->json(['data' => $q + ['total' => number_format((float) $d['amount'] + (float) $q['fee'], 2, '.', '')]]);
    }

    protected function guard(Request $request): void
    {
        abort_unless($request->user()?->isPlatformStaff(), 403, 'Only platform admins manage the international card markup.');
    }

    protected function validated(Request $request): array
    {
        if (is_string($request->input('currency'))) {
            $request->merge(['currency' => strtoupper(trim($request->input('currency'))) ?: null]);
        }
        $d = $request->validate([
            'module' => ['nullable', 'in:'.implode(',', self::MODULES)],
            'currency' => ['nullable', 'string', 'size:3', 'in:'.implode(',', CurrencyService::SUPPORTED)],
            'audience' => ['nullable', 'in:'.implode(',', CardFeeRule::AUDIENCES)],
            'percent' => ['required', 'numeric', 'min:0', 'max:25'],
            'fixed_amount' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'min_fee' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'max_fee' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:190'],
        ]);
        $d['module'] ??= null;
        $d['currency'] ??= null;
        $d['audience'] ??= 'all';
        $d['fixed_amount'] ??= 0;
        $d['min_fee'] ??= 0;
        $d['is_active'] ??= true;
        $d['payment_method'] = CardFeeService::METHOD;

        return $d;
    }
}
