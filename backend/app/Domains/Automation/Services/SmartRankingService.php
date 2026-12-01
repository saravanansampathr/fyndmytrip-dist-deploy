<?php

namespace App\Domains\Automation\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Models\BookingSegment;
use Illuminate\Support\Facades\Cache;

/**
 * "Recommended" ranking for flight results, the way large OTAs sort by
 * "Best": a 0-100 score per flight from price (45 %), journey time (25 %),
 * stops (15 %), a sensible departure hour (5 %), refundability and baggage
 * (5 %) and how often travellers on this route chose the airline (5 %,
 * learned from the platform's own bookings). Adds smart_score and
 * smart_tags (Cheapest, Fastest, Best value, Popular) to each offer. The
 * order of the list does not change: the website sorts by price as before,
 * and offers a "Recommended" sort using the score.
 */
class SmartRankingService
{
    /** @param array<int, array> $offers */
    public function rank(array $offers, ?string $origin = null, ?string $destination = null): array
    {
        if (count($offers) === 0) {
            return $offers;
        }
        $prices = array_map(fn ($o) => (float) ($o['gross_amount'] ?? $o['net_amount'] ?? 0), $offers);
        $durations = array_map(fn ($o) => (int) ($o['duration_minutes'] ?? 0), $offers);
        [$pMin, $pMax] = [min($prices), max($prices)];
        $validDur = array_filter($durations) ?: [0];
        [$dMin, $dMax] = [min($validDur), max($validDur)];
        $popular = $origin && $destination ? $this->airlineShare($origin, $destination) : [];

        foreach ($offers as $i => $o) {
            $price = $prices[$i];
            $dur = $durations[$i] ?: $dMax;
            $priceScore = $pMax > $pMin ? 1 - ($price - $pMin) / ($pMax - $pMin) : 1;
            $durScore = $dMax > $dMin ? 1 - ($dur - $dMin) / ($dMax - $dMin) : 1;
            $stops = (int) ($o['stops'] ?? 0);
            $stopScore = $stops === 0 ? 1 : ($stops === 1 ? 0.45 : 0.1);
            $hour = $this->departureHour($o);
            $hourScore = $hour === null ? 0.6 : (($hour >= 6 && $hour <= 21) ? 1 : 0.3);
            $comfort = (! empty($o['is_refundable']) ? 0.5 : 0) + (((int) ($o['baggage_allowance_kg'] ?? 0)) >= 15 ? 0.5 : 0.2);
            $carrier = strtoupper((string) ($o['carrier_or_provider'] ?? ''));
            $popScore = $popular[$carrier] ?? 0;

            $score = 100 * (0.45 * $priceScore + 0.25 * $durScore + 0.15 * $stopScore + 0.05 * $hourScore + 0.05 * $comfort + 0.05 * $popScore);
            $offers[$i]['smart_score'] = (int) round($score);
            $offers[$i]['smart_tags'] = [];
            if ($price <= $pMin) {
                $offers[$i]['smart_tags'][] = 'Cheapest';
            }
            if ($durations[$i] && $durations[$i] <= $dMin) {
                $offers[$i]['smart_tags'][] = 'Fastest';
            }
            if ($popScore >= 0.4) {
                $offers[$i]['smart_tags'][] = 'Popular';
            }
        }
        $best = array_keys(array_column($offers, 'smart_score'), max(array_column($offers, 'smart_score')))[0] ?? null;
        if ($best !== null) {
            array_unshift($offers[$best]['smart_tags'], 'Best value');
            $offers[$best]['smart_recommended'] = true;
        }

        return $offers;
    }

    protected function departureHour(array $o): ?int
    {
        $at = $o['segments'][0]['departure_at'] ?? $o['departure_at'] ?? null;
        if (! $at) {
            return null;
        }
        $ts = strtotime((string) $at);

        return $ts ? (int) date('G', $ts) : null;
    }

    /** Share of the route's bookings in the last 90 days per airline code (0-1), cached for an hour. */
    public function airlineShare(string $origin, string $destination): array
    {
        $key = 'smart-rank:'.strtoupper($origin).'-'.strtoupper($destination);

        return Cache::remember($key, 3600, function () use ($origin, $destination) {
            $rows = BookingSegment::query()->join('bookings', 'bookings.id', '=', 'booking_segments.booking_id')
                ->where('bookings.module', Booking::MODULE_FLIGHT)
                ->whereIn('bookings.status', [Booking::STATUS_TICKETED, Booking::STATUS_CONFIRMED])
                ->where('bookings.created_at', '>=', now()->subDays(90))
                ->where('booking_segments.origin', strtoupper($origin))->where('booking_segments.destination', strtoupper($destination))
                ->pluck('booking_segments.carrier_or_provider');
            $total = $rows->count();
            if ($total < 3) {
                return [];
            }

            return $rows->map(fn ($c) => strtoupper((string) $c))->countBy()->map(fn ($n) => round($n / $total, 3))->all();
        });
    }
}
