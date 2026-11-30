<?php

namespace App\Domains\Automation\Services;

/**
 * Small, dependency-free forecasting maths (runs in PHP on any host).
 *
 * holtWinters(): additive Holt-Winters with a weekly season — level, trend
 * and day-of-week pattern — the classic method for daily sales. With less
 * than two weeks of history it falls back to a damped moving average.
 * The band is ±1.96 × the standard deviation of the one-step-ahead errors
 * (roughly a 95 % range).
 */
class Forecaster
{
    /**
     * @param  array<int, float|int>  $series  oldest first, one value per day
     * @return array{forecast: array<int,float>, lower: array<int,float>, upper: array<int,float>, method: string}
     */
    public static function holtWinters(array $series, int $horizon = 14, int $season = 7, float $alpha = 0.35, float $beta = 0.05, float $gamma = 0.3): array
    {
        $y = array_values(array_map('floatval', $series));
        $n = count($y);
        if ($n < 2 * $season) {
            return self::movingAverage($y, $horizon);
        }

        // Initial level/trend from the first two seasons, seasonal indices from the first.
        $first = array_slice($y, 0, $season);
        $second = array_slice($y, $season, $season);
        $level = array_sum($first) / $season;
        $trend = (array_sum($second) / $season - $level) / $season;
        $seasonal = array_map(fn ($v) => $v - $level, $first);

        $errors = [];
        for ($t = 0; $t < $n; $t++) {
            $s = $seasonal[$t % $season];
            $predicted = $level + $trend + $s;
            if ($t >= $season) {
                $errors[] = $y[$t] - $predicted;
            }
            $prevLevel = $level;
            $level = $alpha * ($y[$t] - $s) + (1 - $alpha) * ($level + $trend);
            $trend = $beta * ($level - $prevLevel) + (1 - $beta) * $trend;
            $seasonal[$t % $season] = $gamma * ($y[$t] - $level) + (1 - $gamma) * $s;
        }

        $sd = self::stdDev($errors);
        $out = ['forecast' => [], 'lower' => [], 'upper' => [], 'method' => 'holt_winters_weekly'];
        for ($h = 1; $h <= $horizon; $h++) {
            $f = max(0.0, $level + $h * $trend + $seasonal[($n + $h - 1) % $season]);
            $band = 1.96 * $sd * sqrt(1 + 0.1 * ($h - 1));
            $out['forecast'][] = round($f, 2);
            $out['lower'][] = round(max(0.0, $f - $band), 2);
            $out['upper'][] = round($f + $band, 2);
        }

        return $out;
    }

    /** @param array<int,float> $y */
    public static function movingAverage(array $y, int $horizon): array
    {
        $window = array_slice($y, -7);
        $avg = $window ? array_sum($window) / count($window) : 0.0;
        $sd = self::stdDev($window);

        return [
            'forecast' => array_fill(0, $horizon, round($avg, 2)),
            'lower' => array_fill(0, $horizon, round(max(0, $avg - 1.96 * $sd), 2)),
            'upper' => array_fill(0, $horizon, round($avg + 1.96 * $sd, 2)),
            'method' => 'moving_average',
        ];
    }

    /** @param array<int,float|int> $v */
    public static function mean(array $v): float
    {
        return $v ? array_sum($v) / count($v) : 0.0;
    }

    /** @param array<int,float|int> $v */
    public static function stdDev(array $v): float
    {
        $n = count($v);
        if ($n < 2) {
            return 0.0;
        }
        $m = self::mean($v);

        return sqrt(array_sum(array_map(fn ($x) => ($x - $m) ** 2, $v)) / ($n - 1));
    }

    /** How unusual $value is against $history (z-score; 0 when history is flat). */
    public static function zScore(float $value, array $history, float $minSd = 0.0): float
    {
        $sd = max(self::stdDev($history), $minSd);

        return $sd > 0 ? ($value - self::mean($history)) / $sd : 0.0;
    }
}
