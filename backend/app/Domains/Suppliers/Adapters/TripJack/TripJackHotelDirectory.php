<?php

namespace App\Domains\Suppliers\Adapters\TripJack;

use Illuminate\Support\Facades\Cache;

/**
 * TripJack's hotel listing (v3) searches by hotel ids only, never by city.
 * This class turns the city a customer typed into TripJack hotel ids:
 *
 *   city name -> cityRegionId   GET  /hms/v3/content/fetch-city-regionIds   (paged, 2000 a page)
 *   regionId  -> tjHotelIds     POST /hms/v3/content/fetch-hotel-mapping    (paged, 2000 a page)
 *
 * The city list is big (every city TripJack has), so it is downloaded once
 * by `php artisan tripjack:hotel-cities` for the countries in
 * config('suppliers.tripjack.hotel_countries') and kept in the cache.
 * Hotel ids of a city are fetched the first time someone searches it and
 * kept for a week.
 */
class TripJackHotelDirectory
{
    public function __construct(private readonly TripJackClient $client) {}

    /**
     * Downloads the city list. Returns how many cities were kept.
     */
    public function syncCities(?callable $progress = null): int
    {
        $countries = array_map('strtoupper', (array) config('suppliers.tripjack.hotel_countries', ['INDIA']));
        $cities = [];
        $cursor = null;
        $pages = 0;
        do {
            $query = ['limit' => 2000] + ($cursor ? ['cursor' => $cursor] : []);
            $page = TripJackClient::expectOk($this->client->get('hotel_search', '/hms/v3/content/fetch-city-regionIds', $query, 60), 'hotel city list');
            foreach ((array) ($page['hotelCityRegionIds'] ?? []) as $row) {
                $country = strtoupper((string) ($row['countryName'] ?? ''));
                if ($countries !== [] && ! in_array($country, $countries, true)) {
                    continue;
                }
                $name = self::normalise((string) ($row['cityName'] ?? $row['regionName'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $cities[$name][] = ['id' => (string) $row['cityRegionId'], 'country' => $country, 'full' => (string) ($row['fullRegionName'] ?? '')];
            }
            $cursor = ($page['hasMore'] ?? false) ? ($page['nextCursor'] ?? null) : null;
            $pages++;
            if ($progress) {
                $progress($pages, count($cities));
            }
        } while ($cursor && $pages < 500);

        Cache::forever($this->key('cities'), $cities);

        return count($cities);
    }

    /** @return list<string> region ids for a typed city name (India first). */
    public function regionIds(string $city): array
    {
        $cities = Cache::get($this->key('cities'));
        if (! is_array($cities)) {
            return [];
        }
        $name = self::normalise($city);
        $matches = $cities[$name] ?? $cities[self::ALIASES[$name] ?? ''] ?? [];
        usort($matches, fn ($a, $b) => ($b['country'] === 'INDIA') <=> ($a['country'] === 'INDIA'));

        return array_values(array_unique(array_column($matches, 'id')));
    }

    /** @return list<string> TripJack hotel ids in the city, at most $limit. */
    public function hotelIds(string $city, int $limit): array
    {
        $regions = array_slice($this->regionIds($city), 0, 3);
        if ($regions === []) {
            return [];
        }
        $key = $this->key('hotels:'.implode(',', $regions));

        $ids = Cache::remember($key, now()->addDays(7), function () use ($regions) {
            $ids = [];
            for ($page = 0; $page < 5; $page++) {
                $res = TripJackClient::expectOk($this->client->post('hotel_search', '/hms/v3/content/fetch-hotel-mapping', [
                    'regionIds' => $regions, 'page' => $page, 'size' => 2000,
                ], 60), 'hotel id mapping');
                foreach ((array) ($res['hotels'] ?? []) as $h) {
                    if (! empty($h['tjHotelId'])) {
                        $ids[] = (string) $h['tjHotelId'];
                    }
                }
                if ($page + 1 >= (int) ($res['pageable']['totalPages'] ?? 1)) {
                    break;
                }
            }

            return $ids;
        });

        return array_slice((array) $ids, 0, max(1, $limit));
    }

    public function hasCities(): bool
    {
        return is_array(Cache::get($this->key('cities')));
    }

    private function key(string $what): string
    {
        return 'tripjack:'.$this->client->environment().':hoteldir:'.$what;
    }

    private static function normalise(string $city): string
    {
        $city = strtoupper(trim(preg_replace('/\s*,.*$/', '', $city)));

        return preg_replace('/[^A-Z0-9 ]/', '', $city) ?? $city;
    }

    /** Names people type that TripJack lists under another name. */
    private const ALIASES = [
        'BANGALORE' => 'BENGALURU', 'BENGALURU' => 'BANGALORE',
        'BOMBAY' => 'MUMBAI', 'MADRAS' => 'CHENNAI', 'CALCUTTA' => 'KOLKATA',
        'GURGAON' => 'GURUGRAM', 'GURUGRAM' => 'GURGAON', 'NEW DELHI' => 'DELHI', 'DELHI' => 'NEW DELHI',
        'PONDICHERRY' => 'PUDUCHERRY', 'PUDUCHERRY' => 'PONDICHERRY', 'OOTY' => 'OOTACAMUND',
        'TRIVANDRUM' => 'THIRUVANANTHAPURAM', 'COCHIN' => 'KOCHI', 'KOCHI' => 'COCHIN',
    ];
}
