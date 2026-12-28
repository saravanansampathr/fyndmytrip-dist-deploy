<?php

namespace App\Domains\Suppliers\Adapters\TripJack;

use App\Domains\Suppliers\DTOs\BookingConfirmResult;
use App\Domains\Suppliers\DTOs\BookingHoldResult;
use App\Domains\Suppliers\DTOs\FareRuleResult;
use App\Domains\Suppliers\DTOs\SearchRequest;
use Illuminate\Support\Facades\Cache;

/**
 * What every TripJack service class does, so TripJackSupplierAdapter can
 * hand a call to the right one. $id / $ref are TripJack's own ids with the
 * "fl~" style prefix already removed (see TripJackRef).
 *
 * Money rule, the same for every service: hold() never spends money at
 * TripJack (it reviews, blocks or only remembers the booking), and
 * confirm() is the one step that pays from the TripJack wallet. FyndMyTrip
 * calls confirm() only after the customer has paid.
 */
abstract class TripJackService
{
    public function __construct(protected readonly TripJackClient $client) {}

    /** @return \App\Domains\Suppliers\DTOs\SearchResultItem[] */
    abstract public function search(SearchRequest $request): array;

    abstract public function priceCheck(array $id): FareRuleResult;

    abstract public function hold(array $id, array $passengers): BookingHoldResult;

    abstract public function confirm(array $ref): BookingConfirmResult;

    abstract public function retrieve(array $ref): array;

    abstract public function cancel(array $ref): bool;

    abstract public function refundStatus(array $ref): string;

    // ---- shared helpers -------------------------------------------------

    /** Remembered state for a booking between hold() and confirm(). */
    protected function remember(string $key, array $value, int $seconds): void
    {
        Cache::put($this->cacheKey($key), $value, now()->addSeconds(max(60, $seconds)));
    }

    protected function recall(string $key): ?array
    {
        $value = Cache::get($this->cacheKey($key));

        return is_array($value) ? $value : null;
    }

    protected function cacheKey(string $key): string
    {
        return 'tripjack:'.$this->client->environment().':'.$key;
    }

    /**
     * The email and mobile TripJack sends tickets to and uses for check-in:
     * the traveller's own when the booking gave them, else the agency's
     * booking contact saved with the TripJack credentials.
     *
     * @return array{email: string, phone: string, code: string}
     */
    protected function contact(array $passengers): array
    {
        $email = null;
        $phone = null;
        foreach ($passengers as $p) {
            $email ??= $p['email'] ?? $p['contact_email'] ?? null;
            $phone ??= $p['phone'] ?? $p['mobile'] ?? $p['contact_no'] ?? $p['contact_phone'] ?? null;
        }
        $email = $email ?: $this->client->credential('booking_email', config('mail.from.address'));
        $phone = preg_replace('/[^0-9+]/', '', (string) ($phone ?: $this->client->credential('booking_phone', '')));
        $code = '+91';
        if (str_starts_with($phone, '+')) {
            // "+919500112233" -> code "+91", number "9500112233" for Indian numbers.
            if (str_starts_with($phone, '+91') && strlen($phone) === 13) {
                $phone = substr($phone, 3);
            } else {
                $code = '';
            }
        }

        return ['email' => (string) $email, 'phone' => $phone, 'code' => $code];
    }

    /** @return array{0: string, 1: string} first and last name */
    protected function names(array $passenger): array
    {
        $first = trim((string) ($passenger['first_name'] ?? ''));
        $last = trim((string) ($passenger['last_name'] ?? ''));
        if ($first === '' && $last === '') {
            $parts = preg_split('/\s+/', trim((string) ($passenger['name'] ?? 'Traveller')), 2);
            $first = $parts[0] ?? 'Traveller';
            $last = $parts[1] ?? '';
        }
        // Airlines and hotels reject an empty surname; repeat the first name.
        return [$first, $last !== '' ? $last : $first];
    }

    /**
     * Calls $check until $done says the answer is final, waiting between
     * calls as TripJack asks ("Booking Detail should be called after 5
     * seconds"). Returns the last answer.
     */
    protected function poll(callable $check, callable $done): array
    {
        $seconds = (int) config('suppliers.tripjack.poll_seconds', 5);
        $attempts = max(1, (int) config('suppliers.tripjack.poll_attempts', 3));
        $last = [];
        for ($i = 0; $i < $attempts; $i++) {
            if ($seconds > 0) {
                sleep($seconds);
            }
            $last = $check();
            if ($done($last)) {
                break;
            }
        }

        return $last;
    }

    protected static function money(mixed $value): string
    {
        return TripJackClient::money($value);
    }
}
