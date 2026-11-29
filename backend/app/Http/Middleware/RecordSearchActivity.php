<?php

namespace App\Http\Middleware;

use App\Domains\Marketing\Models\SearchEvent;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Notes a signed-in customer's successful flight/hotel/bus search for the
 * abandoned-search email. Only customers who agreed to offers are
 * recorded; guests, agents and staff never are. Never affects the search.
 */
class RecordSearchActivity
{
    public function handle(Request $request, Closure $next, string $module): Response
    {
        $response = $next($request);
        try {
            $user = $request->user('sanctum');
            if (! $user || $response->getStatusCode() !== 200 || ! ($user->marketing_consent ?? false)
                || ($user->is_guest ?? false) || ($user->role ?? null) !== 'customer' || ! $user->email) {
                return $response;
            }
            $q = $request->only(['origin', 'destination', 'departure_date', 'return_date', 'city', 'check_in_date', 'check_out_date', 'rooms', 'guests', 'adults', 'children', 'infants', 'cabin_class', 'trip_type', 'passengers']);
            $summary = $module === 'hotel' ? 'Hotels in '.($q['city'] ?? '') : trim(($q['origin'] ?? '').' → '.($q['destination'] ?? ''));
            $date = $q['departure_date'] ?? $q['check_in_date'] ?? null;
            if (trim($summary, ' →') === '' || trim($summary) === 'Hotels in') {
                return $response;
            }
            SearchEvent::query()->create([
                'tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'module' => $module,
                'query' => $q, 'summary' => mb_substr($summary, 0, 191),
                'travel_date' => $date && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date) ? $date : null,
                'searched_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }

        return $response;
    }
}
