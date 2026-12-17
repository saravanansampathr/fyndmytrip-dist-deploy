<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * One shared "date range" filter vocabulary for every list/report screen in
 * the admin dashboard — "filters need... today, week, month quarterly,
 * half-yearly, annually and custom date" (per the backlog request), instead
 * of each controller inventing its own from/to handling. A `range` query
 * param picks a preset; `range=custom` (or an explicit from/to with no
 * range at all, for older callers) uses the given from/to verbatim.
 */
trait FiltersByDateRangePreset
{
    public const RANGE_PRESETS = ['today', 'yesterday', 'week', 'month', 'quarter', 'half_year', 'year', 'last_7', 'last_30', 'last_90', 'last_180', 'last_365', 'custom'];

    /**
     * @return array{0: Carbon, 1: Carbon, 2: string}
     */
    protected function resolveDateRangePreset(Request $request, string $default = 'month'): array
    {
        $preset = $request->filled('range') ? $request->string('range')->toString() : null;

        if ($preset === null) {
            // Back-compat: a caller that only ever sent from/to (no concept
            // of presets yet) is treated as an explicit custom range rather
            // than snapping to a preset it never asked for.
            $preset = $request->filled('from') || $request->filled('to') ? 'custom' : $default;
        }

        if (! in_array($preset, self::RANGE_PRESETS, true)) {
            $preset = $default;
        }

        $now = Carbon::now();

        if ($preset === 'custom') {
            $to = $request->filled('to') ? self::parseListDate('to', (string) $request->string('to'))->endOfDay() : $now->copy()->endOfDay();
            $from = $request->filled('from') ? self::parseListDate('from', (string) $request->string('from'))->startOfDay() : $to->copy()->subDays(29)->startOfDay();
            if ($from->gt($to)) {
                // A reversed range is a slip of the date picker, not "nothing".
                [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
            }

            return [$from, $to, $preset];
        }

        $to = $now->copy()->endOfDay();

        if ($preset === 'yesterday') {
            return [$now->copy()->subDay()->startOfDay(), $now->copy()->subDay()->endOfDay(), $preset];
        }
        if (str_starts_with($preset, 'last_')) {
            // Rolling windows: "last 90 days" includes today.
            return [$now->copy()->subDays((int) substr($preset, 5) - 1)->startOfDay(), $to, $preset];
        }

        $from = match ($preset) {
            'today' => $now->copy()->startOfDay(),
            'week' => $now->copy()->startOfWeek(),
            'month' => $now->copy()->startOfMonth(),
            'quarter' => $now->copy()->startOfQuarter(),
            'half_year' => $now->month <= 6
                ? $now->copy()->startOfYear()
                : $now->copy()->startOfYear()->addMonths(6),
            'year' => $now->copy()->startOfYear(),
            default => $now->copy()->startOfMonth(),
        };

        return [$from, $to, $preset];
    }

    /**
     * A list's from/to date, or a 422 that names the field: a typo in a
     * date box must never turn into a server error.
     */
    protected static function parseListDate(string $field, string $value): Carbon
    {
        $value = trim($value);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})([T ][0-9:.+\-Z]*)?$/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            try {
                $date = Carbon::parse($value);
                if ($date->year >= 1900 && $date->year <= 2200) {
                    return $date;
                }
            } catch (\Throwable) {
                // fall through to the validation error
            }
        }

        throw \Illuminate\Validation\ValidationException::withMessages([$field => "Enter the {$field} date as YYYY-MM-DD."]);
    }
}
