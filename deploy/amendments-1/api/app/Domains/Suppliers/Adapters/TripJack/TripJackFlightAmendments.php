<?php

namespace App\Domains\Suppliers\Adapters\TripJack;

/**
 * TripJack Flights API v2.0.4 amendments (docs read Dec 31 2026):
 *
 *   charges  POST /oms/v1/air/amendment/amendment-charges  {bookingId, type, trips?}
 *   submit   POST /oms/v1/air/amendment/submit-amendment   {bookingId, type, remarks, trips?}
 *   details  POST /oms/v1/air/amendment/amendment-details  {amendmentId}
 *
 * type: CANCELLATION, VOIDED or FULL_REFUND. remarks is mandatory (error
 * 2556); "Refund under DGCA policy" makes TripJack process a DGCA refund by
 * itself. Scope: no trips = whole booking; trips without travellers = those
 * flights for everyone; trips with travellers = those people only.
 * amendmentStatus: REQUESTED, PENDING, SUCCESS, REJECTED.
 */
class TripJackFlightAmendments
{
    public const TYPES = ['CANCELLATION', 'VOIDED', 'FULL_REFUND'];

    public function __construct(protected readonly TripJackClient $client) {}

    public function charges(string $bookingId, string $type, array $scope): array
    {
        $res = TripJackClient::expectOk($this->client->post('flight', '/oms/v1/air/amendment/amendment-charges', $this->body($bookingId, $type, $scope), 60), 'flight amendment charges');

        return $this->read($res);
    }

    public function submit(string $bookingId, string $type, array $scope, string $remarks): array
    {
        $body = $this->body($bookingId, $type, $scope) + ['remarks' => mb_substr(trim($remarks) ?: 'Requested by FyndMyTrip on the traveller\'s request', 0, 250)];
        $res = TripJackClient::expectOk($this->client->post('flight', '/oms/v1/air/amendment/submit-amendment', $body, 90), 'flight amendment');
        if (empty($res['amendmentId'])) {
            throw new \App\Domains\Suppliers\Exceptions\SupplierException(TripJackClient::CODE, 'TripJack did not return an amendment id.');
        }

        return ['amendment_id' => (string) $res['amendmentId'], 'raw' => $res];
    }

    public function details(string $amendmentId): array
    {
        $res = TripJackClient::expectOk($this->client->post('flight', '/oms/v1/air/amendment/amendment-details', ['amendmentId' => $amendmentId], 45), 'flight amendment details');
        $out = $this->read($res);
        $out['status'] = match (strtoupper((string) ($res['amendmentStatus'] ?? 'REQUESTED'))) {
            'SUCCESS' => 'success',
            'REJECTED' => 'rejected',
            'PENDING' => 'pending',
            default => 'requested',
        };

        return $out;
    }

    protected function body(string $bookingId, string $type, array $scope): array
    {
        $type = strtoupper($type);
        if (! in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException("TripJack does not take {$type} amendments through the API.");
        }
        $body = ['bookingId' => $bookingId, 'type' => $type];
        $trips = [];
        foreach ((array) ($scope['trips'] ?? []) as $t) {
            $trip = ['src' => strtoupper((string) $t['src']), 'dest' => strtoupper((string) $t['dest']), 'departureDate' => (string) $t['departureDate']];
            $people = array_values(array_filter(array_map(fn ($p) => ['fn' => mb_strtoupper(trim((string) ($p['fn'] ?? ''))), 'ln' => mb_strtoupper(trim((string) ($p['ln'] ?? '')))], (array) ($t['travellers'] ?? [])), fn ($p) => $p['fn'] !== '' || $p['ln'] !== ''));
            if ($people) {
                $trip['travellers'] = $people;
            }
            $trips[] = $trip;
        }
        if ($trips) {
            $body['trips'] = $trips;
        }

        return $body;
    }

    /** Totals and per-traveller lines from a charges or details answer. */
    protected function read(array $res): array
    {
        $charges = isset($res['amendmentCharges']) ? (float) $res['amendmentCharges'] : null;
        $refund = isset($res['refundableAmount']) ? (float) $res['refundableAmount'] : null;
        $travellers = [];
        $sumCharges = 0.0;
        $sumRefund = 0.0;
        foreach ((array) ($res['trips'] ?? []) as $trip) {
            foreach ((array) ($trip['travellers'] ?? []) as $p) {
                $c = (float) ($p['amendmentCharges'] ?? 0);
                $r = (float) ($p['refundAmount'] ?? 0);
                $sumCharges += $c;
                $sumRefund += $r;
                $travellers[] = [
                    'trip' => strtoupper(($trip['src'] ?? '').'-'.($trip['dest'] ?? '')), 'date' => $trip['departureDate'] ?? null,
                    'name' => trim(($p['fn'] ?? '').' '.($p['ln'] ?? '')), 'charges' => TripJackClient::money($c), 'refund' => TripJackClient::money($r),
                    'total_fare' => isset($p['totalFare']) ? TripJackClient::money($p['totalFare']) : null,
                ];
            }
        }
        $charges ??= $travellers ? $sumCharges : null;
        $refund ??= $travellers ? $sumRefund : null;

        return [
            'charges' => $charges === null ? null : TripJackClient::money($charges),
            'refund' => $refund === null ? null : TripJackClient::money($refund),
            'travellers' => $travellers,
            'raw' => $res,
        ];
    }
}
