<?php

namespace App\Http\Controllers\Api;

use App\Domains\Visa\Models\VisaCountryFee;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * CRM → Visa fees by country: the embassy's visa fee for Indian passport holders per
 * destination, which the website adds to our service charge and GST. Platform staff only.
 */
class VisaCountryFeeController extends Controller
{
    public function index(Request $request)
    {
        $this->guard($request);

        return response()->json(['data' => VisaCountryFee::query()->orderBy('country_code')->get()]);
    }

    public function update(Request $request, string $cc)
    {
        $this->guard($request);
        $cc = strtoupper($cc);
        abort_unless(preg_match('/^[A-Z]{2}$/', $cc) === 1, 404);
        $data = $request->validate([
            'status' => ['required', Rule::in(VisaCountryFee::STATUSES)],
            'fee_inr' => ['nullable', 'required_if:status,fee', 'numeric', 'min:0', 'max:10000000'],
            'visa_label' => ['nullable', 'string', 'max:191'],
            'fee_amount' => ['nullable', 'numeric', 'min:0'],
            'fee_currency' => ['nullable', 'string', 'size:3', 'alpha'],
            'source_url' => ['nullable', 'url:https', 'max:500'],
            'checked_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        if ($data['status'] === VisaCountryFee::STATUS_FREE) {
            $data['fee_inr'] = 0;
        }
        if (isset($data['fee_currency'])) {
            $data['fee_currency'] = strtoupper($data['fee_currency']);
        }
        $row = VisaCountryFee::query()->firstOrNew(['country_code' => $cc]);
        $row->fill($data + ['checked_on' => now()->toDateString()]);
        $row->updated_by = $request->user()->id;
        $row->save();

        return response()->json(['data' => $row->fresh()]);
    }

    protected function guard(Request $request): void
    {
        abort_unless($request->user()?->isPlatformStaff(), 403, 'Only platform admins manage visa fees.');
    }
}
