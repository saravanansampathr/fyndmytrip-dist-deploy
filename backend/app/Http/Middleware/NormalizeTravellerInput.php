<?php

namespace App\Http\Middleware;

use App\Support\Phone;
use App\Support\Travellers\PassengerTitle;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Owner's rules of 29 Dec 2026, applied once for every API write, so the
 * website, phone web, white-label sites, the app and the partner API all
 * behave the same:
 *  - Booking forms send only the prefix (Mr, Mrs, Ms, Master, Miss): each
 *    traveller's gender is filled in from it when none was sent.
 *  - Mobile numbers come from a country code + number control and are kept
 *    in one format, E.164 (+919840594820). A bare Indian number from an old
 *    form or app build is read as +91. Unreadable input is left as typed,
 *    so the endpoint's own validation answers.
 */
class NormalizeTravellerInput
{
    protected const PEOPLE = ['passengers', 'travellers', 'travelers', 'guests', 'pax'];

    protected const PHONES = ['phone', 'contact_phone', 'guest_phone', 'mobile', 'mobile_number', 'emergency_phone', 'admin_phone', 'card_phone', 'whatsapp_number', 'customer_phone', 'lead_phone'];

    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->method(), ['POST', 'PUT', 'PATCH'], true) && ! $this->skipped($request)) {
            $changes = [];
            foreach (self::PHONES as $key) {
                $v = $request->input($key);
                if (is_string($v) && $v !== '') {
                    $changes[$key] = Phone::normalise($v);
                }
            }
            // One traveller sent on its own (saved travellers, profile edits).
            if (is_string($request->input('title')) && $request->has('first_name') && ! $request->filled('gender')) {
                $gender = PassengerTitle::genderFor($request->input('title'));
                if ($gender !== null) {
                    $changes['gender'] = $gender;
                }
            }
            foreach (self::PEOPLE as $key) {
                $people = $request->input($key);
                if (! is_array($people) || ! array_is_list($people)) {
                    continue;
                }
                $people = PassengerTitle::fillGenders($people);
                foreach ($people as $i => $p) {
                    foreach (['phone', 'mobile', 'contact_phone'] as $pk) {
                        if (is_array($p) && is_string($p[$pk] ?? null) && $p[$pk] !== '') {
                            $people[$i][$pk] = Phone::normalise($p[$pk]);
                        }
                    }
                }
                $changes[$key] = $people;
            }
            if ($changes) {
                $request->merge($changes);
            }
        }

        return $next($request);
    }

    /** Sign-in and password steps compare exactly what was typed; leave them alone. */
    protected function skipped(Request $request): bool
    {
        return $request->is('api/auth/login', 'api/auth/otp/*', 'api/auth/forgot-password', 'api/auth/reset-password', 'api/auth/change-password', 'api/webhooks/*', 'api/wa/*');
    }
}
