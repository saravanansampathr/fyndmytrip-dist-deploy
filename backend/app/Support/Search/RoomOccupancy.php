<?php

namespace App\Support\Search;

use Illuminate\Validation\ValidationException;

/**
 * Hotel rooms as the big OTAs ask for them (Saravanan, Dec 25 2026): each
 * room has its own adults and children, and every child its age (0-17), so
 * "2 adults + 1 child aged 6" in room 1 and "2 adults" in room 2 reach the
 * supplier exactly. Sent as room_occupancy on hotel search and hold:
 *
 *   room_occupancy: [{adults: 2, children: 1, child_ages: [6]}, {adults: 2, children: 0}]
 *
 * When it is sent, rooms = its length and guests = every adult and child.
 * Older clients that send only rooms + guests keep working.
 */
final class RoomOccupancy
{
    public const MAX_ADULTS_PER_ROOM = 8;

    public const MAX_CHILDREN_PER_ROOM = 4;

    public const MAX_CHILD_AGE = 17;

    /** Validation rules, merged into the controller's own. */
    public static function rules(int $maxRooms): array
    {
        return [
            'room_occupancy' => ['nullable', 'array', 'min:1', "max:{$maxRooms}"],
            'room_occupancy.*.adults' => ['required_with:room_occupancy', 'integer', 'min:1', 'max:'.self::MAX_ADULTS_PER_ROOM],
            'room_occupancy.*.children' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_CHILDREN_PER_ROOM],
            'room_occupancy.*.child_ages' => ['nullable', 'array', 'max:'.self::MAX_CHILDREN_PER_ROOM],
            'room_occupancy.*.child_ages.*' => ['required', 'integer', 'min:0', 'max:'.self::MAX_CHILD_AGE],
        ];
    }

    /**
     * The rooms as clean arrays ([] when none were sent). Every child needs
     * an age: suppliers price a child by age.
     *
     * @return list<array{adults:int,children:int,child_ages:list<int>}>
     */
    public static function from(array $data): array
    {
        $rooms = [];
        foreach ($data['room_occupancy'] ?? [] as $i => $room) {
            $children = (int) ($room['children'] ?? 0);
            $ages = array_map('intval', array_values($room['child_ages'] ?? []));
            if (count($ages) !== $children) {
                throw ValidationException::withMessages([
                    "room_occupancy.{$i}.child_ages" => ['Please choose the age of every child in room '.($i + 1).'.'],
                ]);
            }
            $rooms[] = ['adults' => (int) $room['adults'], 'children' => $children, 'child_ages' => $ages];
        }

        return $rooms;
    }

    public static function guests(array $rooms): int
    {
        return array_sum(array_map(fn ($r) => $r['adults'] + $r['children'], $rooms));
    }

    public static function adults(array $rooms): int
    {
        return array_sum(array_column($rooms, 'adults'));
    }

    /** "2 rooms · 4 adults · 1 child (6)" for vouchers and the CRM. */
    public static function label(array $rooms): string
    {
        $adults = self::adults($rooms);
        $ages = array_merge(...array_map(fn ($r) => $r['child_ages'], $rooms ?: [['child_ages' => []]]));
        $parts = [count($rooms).' room'.(count($rooms) === 1 ? '' : 's'), $adults.' adult'.($adults === 1 ? '' : 's')];
        if ($ages) {
            $parts[] = count($ages).' child'.(count($ages) === 1 ? '' : 'ren').' ('.implode(', ', $ages).')';
        }

        return implode(' · ', $parts);
    }
}
