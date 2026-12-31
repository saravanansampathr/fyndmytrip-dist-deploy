<?php

namespace App\Domains\Amendments\Support;

use App\Domains\Booking\Models\Booking;

/**
 * The changes that can be asked for, per kind of booking (from the owner's
 * list on Dec 31 2026 and the amendment types TripJack's agent portal uses).
 *
 *  modules     booking modules where it applies ('*' = every one)
 *  pick        travellers / legs can be chosen (else the whole booking)
 *  fields      what the request form asks for besides the travellers
 *  held        can be asked while the booking is on hold (not yet paid)
 *  api         the supplier's amendment type when it can be done through
 *              the supplier's API (TripJack Flights: CANCELLATION, VOIDED,
 *              FULL_REFUND); null = by email or by hand
 *  money       refund | charge | either (what usually comes back)
 */
final class AmendmentTypes
{
    public const CANCELLATION = 'cancellation';
    public const DATE_CHANGE = 'date_change';
    public const NAME_CORRECTION = 'name_correction';
    public const ADD_BAGGAGE = 'add_baggage';
    public const ADD_MEAL = 'add_meal';
    public const ADD_SEAT = 'add_seat';
    public const SPECIAL_SERVICE = 'special_service';
    public const ADD_INFANT = 'add_infant';
    public const VOID = 'void';
    public const NO_SHOW = 'no_show_refund';
    public const FULL_REFUND = 'full_refund';
    public const RELEASE_HOLD = 'release_hold';
    public const OTHER = 'other';

    private const ALL = [
        self::CANCELLATION => ['label' => 'Cancel', 'modules' => '*', 'pick' => true, 'fields' => [], 'held' => false, 'api' => 'CANCELLATION', 'money' => 'refund',
            'help' => 'Cancel the whole booking, or only some travellers or flights.'],
        self::DATE_CHANGE => ['label' => 'Change date or flight', 'modules' => [Booking::MODULE_FLIGHT, Booking::MODULE_BUS, Booking::MODULE_HOTEL, Booking::MODULE_CAB, Booking::MODULE_CRUISE, Booking::MODULE_HOLIDAY, Booking::MODULE_ACTIVITY], 'pick' => true, 'fields' => ['new_date'], 'held' => false, 'api' => null, 'money' => 'charge',
            'help' => 'The airline or supplier quotes the change fee and any fare difference first.'],
        self::NAME_CORRECTION => ['label' => 'Correct a name', 'modules' => '*', 'pick' => true, 'fields' => ['corrected_names'], 'held' => true, 'api' => null, 'money' => 'charge',
            'help' => 'Spelling fixes are usually allowed; a different person is not.'],
        self::ADD_BAGGAGE => ['label' => 'Add baggage', 'modules' => [Booking::MODULE_FLIGHT], 'pick' => true, 'fields' => ['add_on'], 'held' => false, 'api' => null, 'money' => 'charge', 'help' => 'Extra check-in baggage, per traveller and flight.'],
        self::ADD_MEAL => ['label' => 'Add a meal', 'modules' => [Booking::MODULE_FLIGHT], 'pick' => true, 'fields' => ['add_on'], 'held' => false, 'api' => null, 'money' => 'charge', 'help' => 'Meal per traveller and flight.'],
        self::ADD_SEAT => ['label' => 'Choose a seat', 'modules' => [Booking::MODULE_FLIGHT], 'pick' => true, 'fields' => ['add_on'], 'held' => false, 'api' => null, 'money' => 'charge', 'help' => 'Seat per traveller and flight.'],
        self::SPECIAL_SERVICE => ['label' => 'Wheelchair or special help', 'modules' => [Booking::MODULE_FLIGHT, Booking::MODULE_CRUISE], 'pick' => true, 'fields' => ['add_on'], 'held' => true, 'api' => null, 'money' => 'either', 'help' => 'Wheelchair, medical or other help at the airport.'],
        self::ADD_INFANT => ['label' => 'Add an infant', 'modules' => [Booking::MODULE_FLIGHT], 'pick' => false, 'fields' => ['infant'], 'held' => false, 'api' => null, 'money' => 'charge', 'help' => 'An infant under 2 travelling on an adult\'s lap.'],
        self::VOID => ['label' => 'Void (same day)', 'modules' => [Booking::MODULE_FLIGHT], 'pick' => false, 'fields' => [], 'held' => false, 'api' => 'VOIDED', 'money' => 'refund', 'staff_only' => true,
            'help' => 'Cancels a ticket on the day it was issued, where the airline allows it.'],
        self::NO_SHOW => ['label' => 'No-show tax refund', 'modules' => [Booking::MODULE_FLIGHT], 'pick' => true, 'fields' => [], 'held' => false, 'api' => null, 'money' => 'refund',
            'help' => 'Taxes that can come back after a missed flight.'],
        self::FULL_REFUND => ['label' => 'Full refund (flight cancelled or changed by the airline)', 'modules' => [Booking::MODULE_FLIGHT], 'pick' => true, 'fields' => ['dgca'], 'held' => false, 'api' => 'FULL_REFUND', 'money' => 'refund',
            'help' => 'When the airline cancelled or moved the flight, or under the DGCA rules.'],
        self::RELEASE_HOLD => ['label' => 'Release the hold', 'modules' => '*', 'pick' => false, 'fields' => [], 'held' => true, 'only_held' => true, 'api' => null, 'money' => 'none',
            'help' => 'Gives the seats back. Nothing was paid, so nothing is charged.'],
        self::OTHER => ['label' => 'Something else', 'modules' => '*', 'pick' => true, 'fields' => [], 'held' => true, 'api' => null, 'money' => 'either', 'help' => 'Tell us what you need.'],
    ];

    public static function all(): array
    {
        return self::ALL;
    }

    public static function exists(string $type): bool
    {
        return isset(self::ALL[$type]);
    }

    public static function get(string $type): array
    {
        return self::ALL[$type] ?? self::ALL[self::OTHER];
    }

    public static function label(string $type): string
    {
        return self::get($type)['label'];
    }

    /** The supplier API type for this change, or null when it goes by email or by hand. */
    public static function apiType(string $type): ?string
    {
        return self::get($type)['api'] ?? null;
    }

    /** @return array<int, array{type: string, label: string, help: string, pick: bool, fields: array, money: string}> */
    public static function forBooking(Booking $booking, bool $staff = false, bool $holdsAllowed = true): array
    {
        $held = $booking->status === Booking::STATUS_HELD;
        $out = [];
        foreach (self::ALL as $type => $t) {
            if ($t['modules'] !== '*' && ! in_array($booking->module, $t['modules'], true)) {
                continue;
            }
            if (! empty($t['staff_only']) && ! $staff) {
                continue;
            }
            if ($held && (! $t['held'] || ! $holdsAllowed)) {
                continue;
            }
            if (! $held && ! empty($t['only_held'])) {
                continue;
            }
            $out[] = ['type' => $type, 'label' => $t['label'], 'help' => $t['help'], 'pick' => $t['pick'], 'fields' => $t['fields'], 'money' => $t['money']];
        }

        return $out;
    }
}
