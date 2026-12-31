<?php

namespace App\Domains\Amendments\Services;

use App\Domains\Amendments\Models\Amendment;
use App\Domains\Amendments\Support\AmendmentTypes;
use App\Domains\Suppliers\Services\SupplierOrchestrator;
use Illuminate\Support\Collection;

/**
 * Talks to the supplier's API for an amendment, where the API can take it
 * (today: TripJack flights cancel / void / full refund, and the mock
 * airline on demo). Everything else goes by email or by hand.
 */
class SupplierAmendmentService
{
    public function __construct(protected SupplierOrchestrator $orchestrator) {}

    /** The supplier API type when this amendment can go through the API, else null. */
    public function apiTypeFor(Amendment $a): ?string
    {
        $type = AmendmentTypes::apiType($a->type);
        $b = $a->booking;
        if (! $type || ! $b->supplier_code || ! $b->supplier_booking_ref || ! empty($b->metadata['leg_supplier_refs']) || ! $b->tenant) {
            return null;
        }

        return $this->orchestrator->supportsAmendment($b->tenant, $b->supplier_code, $b->supplier_booking_ref, $type) ? $type : null;
    }

    /** @return array{charges: ?string, refund: ?string, travellers: array, raw: array} */
    public function charges(Amendment $a, string $apiType): array
    {
        $b = $a->booking;

        return (array) $this->orchestrator->amendment($b->tenant, $b->supplier_code, 'charges', $b->supplier_booking_ref, ['type' => $apiType, 'scope' => $this->scope($a)]);
    }

    /** @return array{amendment_id: string, raw: array} */
    public function submit(Amendment $a, string $apiType): array
    {
        $b = $a->booking;
        $remarks = ! empty($a->details['dgca']) ? 'Refund under DGCA policy' : 'FyndMyTrip '.$a->reference.': '.mb_substr((string) ($a->reason ?: AmendmentTypes::label($a->type)), 0, 180);

        return (array) $this->orchestrator->amendment($b->tenant, $b->supplier_code, 'submit', $b->supplier_booking_ref, ['type' => $apiType, 'scope' => $this->scope($a), 'remarks' => $remarks]);
    }

    /** @return array{status: string, charges: ?string, refund: ?string, travellers: array, raw: array}|null */
    public function details(Amendment $a): ?array
    {
        $b = $a->booking;
        if (! $a->supplier_ref || ! $b->supplier_code || ! $b->supplier_booking_ref || ! $b->tenant) {
            return null;
        }

        return $this->orchestrator->amendment($b->tenant, $b->supplier_code, 'details', $b->supplier_booking_ref, ['amendment_id' => $a->supplier_ref]);
    }

    /**
     * What the change covers, in the supplier's words: no trips = the whole
     * booking; trips = those journeys; travellers on a trip = those people.
     */
    public function scope(Amendment $a): array
    {
        if (! $a->passenger_ids && ! $a->segment_ids) {
            return [];
        }
        $people = $a->passenger_ids ? $a->passengers()->map(fn ($p) => ['fn' => (string) ($p->first_name ?: $p->name), 'ln' => (string) $p->last_name])->values()->all() : [];
        $all = $a->booking->segments()->orderBy('sequence')->get();
        $chosen = $a->segment_ids ? $all->whereIn('id', $a->segment_ids)->pluck('id')->all() : $all->pluck('id')->all();
        $trips = [];
        foreach ($this->journeys($all) as $legs) {
            if (! array_intersect($legs->pluck('id')->all(), $chosen)) {
                continue;
            }
            $first = $legs->first();
            $trip = ['src' => $first->origin, 'dest' => $legs->last()->destination, 'departureDate' => $first->departure_at?->toDateString()];
            if ($people) {
                $trip['travellers'] = $people;
            }
            $trips[] = $trip;
        }

        return $trips ? ['trips' => $trips] : [];
    }

    /**
     * Legs grouped into journeys: a connection is a stop of under 24 hours;
     * a longer gap starts the next journey (the return).
     *
     * @return Collection<int, Collection>
     */
    public function journeys(Collection $legs): Collection
    {
        $out = collect();
        $cur = collect();
        $prev = null;
        foreach ($legs as $leg) {
            if ($prev && $leg->departure_at && $prev->arrival_at && $prev->arrival_at->diffInHours($leg->departure_at, false) >= 24) {
                $out->push($cur);
                $cur = collect();
            }
            $cur->push($leg);
            $prev = $leg;
        }
        if ($cur->isNotEmpty()) {
            $out->push($cur);
        }

        return $out;
    }
}
