<?php

namespace App\Http\Controllers\Api;

use App\Domains\Travellers\Models\AirlineNameRule;
use App\Domains\Travellers\Services\SingleNameService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Airline name rules (Dec 31 2026): how each airline wants the name of a
 * passenger whose passport shows only one name.
 *
 *  GET /flights/name-rules            public: the active rules, for the passenger form
 *  GET /admin/airline-name-rules      FyndMyTrip team: every row with its source
 *  POST/PUT/DELETE ...                super admin only, because the rule decides
 *                                     the name printed on the ticket
 */
class AirlineNameRuleController extends Controller
{
    public function __construct(private SingleNameService $names) {}

    public function public()
    {
        return response()->json([
            'data' => array_values($this->names->rules()),
            'default' => $this->names->ruleFor(null),
        ])->header('Cache-Control', 'public, max-age=300');
    }

    public function index(Request $request)
    {
        $this->guardView($request);

        return response()->json([
            'data' => AirlineNameRule::query()->orderByRaw("airline_code = '*' DESC")->orderBy('airline_name')->get(),
            'options' => [
                'rules' => [
                    'repeat' => 'The one name in both boxes',
                    'fnu_first' => 'First name: FNU, last name: the one name',
                    'lnu_last' => 'First name: the one name, last name: LNU',
                    'title_first' => 'First name: the title (MR, MRS, MS), last name: the one name',
                    'other_name' => 'Another name from the passport (such as the father\'s name) in the empty box',
                ],
                'source_types' => ['airline' => 'Airline\'s own page', 'secondary' => 'Travel agency or OTA page', 'none' => 'No source found'],
                'confidence' => ['high' => 'High', 'medium' => 'Medium', 'low' => 'Low'],
            ],
            'can_edit' => $request->user()->isSuperAdmin(),
        ]);
    }

    public function store(Request $request)
    {
        $this->guardEdit($request);
        $row = AirlineNameRule::query()->create($this->validated($request) + ['updated_by_user_id' => $request->user()->id]);
        $this->names->forget();

        return response()->json(['data' => $row], 201);
    }

    public function update(Request $request, AirlineNameRule $airlineNameRule)
    {
        $this->guardEdit($request);
        $data = $this->validated($request, $airlineNameRule);
        if ($airlineNameRule->airline_code === AirlineNameRule::DEFAULT_CODE) {
            // The default row stays the default and stays on.
            $data['airline_code'] = AirlineNameRule::DEFAULT_CODE;
            $data['is_active'] = true;
        }
        $airlineNameRule->update($data + ['updated_by_user_id' => $request->user()->id]);
        $this->names->forget();

        return response()->json(['data' => $airlineNameRule->fresh()]);
    }

    public function destroy(Request $request, AirlineNameRule $airlineNameRule)
    {
        $this->guardEdit($request);
        abort_if($airlineNameRule->airline_code === AirlineNameRule::DEFAULT_CODE, 422, 'The default rule is used for every airline without its own row, so it can be changed but not removed.');
        $airlineNameRule->delete();
        $this->names->forget();

        return response()->json(null, 204);
    }

    protected function guardView(Request $request): void
    {
        abort_unless($request->user()?->isPlatformStaff(), 403, 'Only the FyndMyTrip team sees the airline name rules.');
    }

    protected function guardEdit(Request $request): void
    {
        abort_unless($request->user()?->isSuperAdmin(), 403, 'Only a super admin changes airline name rules, because they decide the name printed on the ticket.');
    }

    protected function validated(Request $request, ?AirlineNameRule $row = null): array
    {
        $request->merge([
            'airline_code' => strtoupper(trim((string) $request->input('airline_code', $row?->airline_code))),
            'first_filler' => strtoupper(trim((string) ($request->input('first_filler') ?: 'FNU'))),
            'last_filler' => strtoupper(trim((string) ($request->input('last_filler') ?: 'LNU'))),
        ]);
        $d = $request->validate([
            'airline_code' => ['required', 'regex:/^([A-Z0-9]{2,3}|\*)$/', Rule::unique('airline_name_rules', 'airline_code')->ignore($row?->id)],
            'airline_name' => ['required', 'string', 'max:80'],
            'no_surname_rule' => ['required', Rule::in(AirlineNameRule::RULES)],
            'no_first_name_rule' => ['required', Rule::in(AirlineNameRule::RULES)],
            'first_filler' => ['required', 'regex:/^[A-Z]{1,10}$/'],
            'last_filler' => ['required', 'regex:/^[A-Z]{2,10}$/'],
            'note' => ['nullable', 'string', 'max:500'],
            'source_url' => ['nullable', 'url:https', 'max:300'],
            'source_type' => ['nullable', Rule::in(AirlineNameRule::SOURCE_TYPES)],
            'confidence' => ['nullable', Rule::in(AirlineNameRule::CONFIDENCE)],
            'is_active' => ['nullable', 'boolean'],
        ], [
            'airline_code.regex' => 'Use the airline\'s 2-letter code, such as 6E or EK.',
            'airline_code.unique' => 'This airline already has a rule. Change that row instead.',
            'first_filler.regex' => 'The first-name filler is letters only, such as FNU.',
            'last_filler.regex' => 'The last-name filler is 2 to 10 letters, such as LNU.',
        ]);
        $d['source_type'] ??= 'airline';
        $d['confidence'] ??= 'high';
        $d['is_active'] ??= true;

        return $d;
    }
}
