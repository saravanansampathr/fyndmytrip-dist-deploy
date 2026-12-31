<?php

namespace App\Domains\Travellers\Services;

use App\Domains\Travellers\Models\AirlineNameRule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Passengers whose passport shows only one name (Dec 31 2026).
 *
 * The passenger form sends name_case (no_surname or no_first_name) and
 * passport_name (the one name). Here the two name boxes are filled the way
 * the airline of each flight wants (AirlineNameRule), so the name the
 * supplier gets always follows the rule, whatever the browser or app sent.
 * A round trip on two airlines gets each airline's own format.
 *
 * The same rules run in the browser (tools/pax-names/pax_names.src.js,
 * storefront/js/pax-names.js) and the app (mobile/src/singleName.ts) to fill
 * the boxes as the traveller types; keep the four in step.
 */
class SingleNameService
{
    public const CACHE_KEY = 'airline-name-rules:v1';

    private const TITLES = ['Mr' => 'MR', 'Mrs' => 'MRS', 'Ms' => 'MS', 'Miss' => 'MISS', 'Master' => 'MSTR', 'Dr' => 'DR'];

    /**
     * Every active rule by airline code, "*" included. Cached; the admin page
     * clears it on every change.
     *
     * @return array<string, array<string, mixed>>
     */
    public function rules(): array
    {
        if (! Schema::hasTable('airline_name_rules')) {
            return [AirlineNameRule::DEFAULT_CODE => $this->fallback()];
        }

        return Cache::remember(self::CACHE_KEY, 600, function () {
            $rows = AirlineNameRule::query()->where('is_active', true)->orderBy('airline_code')->get();
            $out = [];
            foreach ($rows as $r) {
                $out[$r->airline_code] = [
                    'code' => $r->airline_code,
                    'airline' => $r->airline_name,
                    'no_surname' => $r->no_surname_rule,
                    'no_first_name' => $r->no_first_name_rule,
                    'first_filler' => $r->first_filler ?: 'FNU',
                    'last_filler' => $r->last_filler ?: 'LNU',
                    'note' => $r->note,
                ];
            }
            $out[AirlineNameRule::DEFAULT_CODE] ??= $this->fallback();

            return $out;
        });
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** The rule for an airline code; the "*" row when the airline has none. */
    public function ruleFor(?string $code): array
    {
        $rules = $this->rules();
        $code = strtoupper(trim((string) $code));

        return $rules[$code] ?? $rules[AirlineNameRule::DEFAULT_CODE];
    }

    /**
     * The airline that sells a flight leg: the first segment's airline code,
     * or the letters before the number in its flight number ("6E 2134",
     * "AI-101", "EK0500").
     */
    public function airlineOf(array $segments): ?string
    {
        $first = $segments[0] ?? [];
        if (! is_array($first)) {
            return null;
        }
        $code = strtoupper(trim((string) ($first['airline_code'] ?? '')));
        if (preg_match('/^[A-Z0-9]{2,3}$/', $code)) {
            return $code;
        }
        if (preg_match('/^\s*([A-Z0-9]{2})\s*-?\s*\d/i', (string) ($first['flight_number'] ?? ''), $m)) {
            return strtoupper($m[1]);
        }

        return null;
    }

    /**
     * Passengers with their names filled for the airline of this leg.
     * Passengers who did not tick a single-name box are returned as they came.
     *
     * @param  array<int, array<string, mixed>>  $passengers
     * @return array<int, array<string, mixed>>
     *
     * @throws ValidationException when a single-name passenger has no name
     */
    public function forLeg(array $passengers, array $segments): array
    {
        $code = $this->airlineOf($segments);

        return array_map(fn (array $p, int $i) => $this->apply($p, $code, $i), $passengers, array_keys($passengers));
    }

    /** One passenger's names for one airline. */
    public function apply(array $p, ?string $airlineCode, int $index = 0): array
    {
        $case = $p['name_case'] ?? null;
        if (! in_array($case, AirlineNameRule::CASES, true)) {
            unset($p['name_case'], $p['passport_name']);

            return $p;
        }
        $name = $this->clean($p['passport_name'] ?? '') ?: $this->clean($case === 'no_surname' ? ($p['first_name'] ?? '') : ($p['last_name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(["passengers.$index.passport_name" => 'Passenger '.($index + 1).': type the name exactly as it is printed in the passport.']);
        }
        $rule = $this->ruleFor($airlineCode);
        [$first, $last] = $this->fill($rule, $case, $name, (string) ($p['title'] ?? ''), (string) ($p['first_name'] ?? ''), (string) ($p['last_name'] ?? ''));
        if ($first === '' || $last === '') {
            $box = $first === '' ? 'first name' : 'last name';
            throw ValidationException::withMessages(["passengers.$index.".($first === '' ? 'first_name' : 'last_name') => 'Passenger '.($index + 1).": {$rule['airline']} needs another name from the passport in the {$box} box, for example the father's name."]);
        }
        $p['first_name'] = $first;
        $p['last_name'] = $last;
        $p['passport_name'] = $name;

        return $p;
    }

    /**
     * The two boxes for one rule. Pure: the same steps as the browser and app.
     *
     * @return array{0: string, 1: string}
     */
    public function fill(array $rule, string $case, string $name, string $title = '', string $typedFirst = '', string $typedLast = ''): array
    {
        $how = $rule[$case] ?? 'fnu_first';
        $titleCode = self::TITLES[$title] ?? 'MR';
        [$first, $last] = match ($how) {
            'repeat' => [$name, $name],
            'lnu_last' => [$name, $rule['last_filler'] ?? 'LNU'],
            'title_first' => [$titleCode, $name],
            'other_name' => $case === 'no_surname'
                ? [$name, $this->other($typedLast, $name, $rule)]
                : [$this->other($typedFirst, $name, $rule), $name],
            default => [$rule['first_filler'] ?? 'FNU', $name],
        };
        // Airline systems need at least two letters in the last name: "U" goes as "UU".
        if (mb_strlen($last) === 1) {
            $last .= $last;
        }

        return [$first, $last];
    }

    /** The other name the traveller typed, unless it is only the single name or a filler again. */
    private function other(string $typed, string $name, array $rule): string
    {
        $typed = $this->clean($typed);
        $fillers = array_map('strtoupper', [$name, $rule['first_filler'] ?? 'FNU', $rule['last_filler'] ?? 'LNU', 'FNU', 'LNU', 'MR', 'MRS', 'MS']);

        return in_array(strtoupper($typed), $fillers, true) ? '' : $typed;
    }

    private function clean(mixed $v): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) $v));
    }

    /** Used before the migration has run: the format most airlines publish. */
    private function fallback(): array
    {
        return ['code' => '*', 'airline' => 'Every other airline', 'no_surname' => 'fnu_first', 'no_first_name' => 'fnu_first', 'first_filler' => 'FNU', 'last_filler' => 'LNU', 'note' => null];
    }
}
