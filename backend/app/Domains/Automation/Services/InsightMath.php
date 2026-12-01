<?php

namespace App\Domains\Automation\Services;

/**
 * Small, dependency-free statistics used by the analytics hub and the
 * automations: trend lines, forecasts and anomaly detection. Runs on the
 * server itself, so there is no AI subscription or outside service.
 */
class InsightMath
{
    /** Least-squares line through the values: [slope, intercept]. */
    public static function linear(array $ys): array
    {
        $n = count($ys);
        if ($n < 2) {
            return [0.0, (float) ($ys[0] ?? 0)];
        }
        $sx = $sy = $sxy = $sxx = 0.0;
        foreach (array_values($ys) as $x => $y) {
            $sx += $x; $sy += $y; $sxy += $x * $y; $sxx += $x * $x;
        }
        $den = $n * $sxx - $sx * $sx;
        $slope = $den == 0.0 ? 0.0 : ($n * $sxy - $sx * $sy) / $den;

        return [$slope, ($sy - $slope * $sx) / $n];
    }

    /**
     * Forecast of the next $h values: a trend line blended with the
     * weekday pattern (bookings differ by day of week), never below zero.
     */
    public static function forecast(array $ys, int $h = 14, int $season = 7): array
    {
        $ys = array_values(array_map('floatval', $ys));
        $n = count($ys);
        if ($n === 0) {
            return array_fill(0, $h, 0.0);
        }
        [$m, $b] = self::linear($ys);
        $mean = array_sum($ys) / $n ?: 1.0;
        $idx = array_fill(0, $season, 1.0);
        if ($n >= $season * 2 && $mean > 0) {
            $sum = array_fill(0, $season, 0.0); $cnt = array_fill(0, $season, 0);
            foreach ($ys as $i => $y) {
                $fit = max(0.0001, $m * $i + $b);
                $sum[$i % $season] += $y / $fit; $cnt[$i % $season]++;
            }
            foreach ($idx as $k => $_) {
                $idx[$k] = $cnt[$k] ? max(0.2, min(3, $sum[$k] / $cnt[$k])) : 1.0;
            }
        }
        $out = [];
        for ($i = 0; $i < $h; $i++) {
            $x = $n + $i;
            $out[] = round(max(0.0, ($m * $x + $b) * $idx[$x % $season]), 2);
        }

        return $out;
    }

    public static function meanStd(array $ys): array
    {
        $n = count($ys);
        if ($n === 0) {
            return [0.0, 0.0];
        }
        $mean = array_sum($ys) / $n;
        $var = 0.0;
        foreach ($ys as $y) {
            $var += ($y - $mean) ** 2;
        }

        return [$mean, sqrt($var / max(1, $n - 1))];
    }

    /** How unusual the last value is against the ones before it (z-score). */
    public static function zLast(array $ys): ?float
    {
        $ys = array_values($ys);
        if (count($ys) < 8) {
            return null;
        }
        $last = array_pop($ys);
        [$mean, $std] = self::meanStd($ys);
        if ($std < 0.0001) {
            return $last == $mean ? 0.0 : ($last > $mean ? 3.0 : -3.0);
        }

        return round(($last - $mean) / $std, 2);
    }

    public static function pctChange(float $now, float $before): ?float
    {
        if ($before == 0.0) {
            return $now == 0.0 ? 0.0 : null;
        }

        return round(($now - $before) / abs($before) * 100, 1);
    }
}
