<?php

namespace App\Http\Controllers\Api;

use App\Domains\Auth\Services\GuestCheckoutService;
use App\Domains\Booking\Models\Booking;
use App\Domains\Notifications\Services\NotificationService;
use App\Http\Controllers\Controller;
use App\Support\PdfBranding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Find my booking, for people who booked as a guest (website page
 * /manage-booking).
 *
 * 1. POST /manage-booking/request {booking, email}: when the booking ID and
 *    the booking's contact email match, we email a link that works once,
 *    for 30 minutes. The answer is the same whether or not anything
 *    matched, so the page can't be used to test booking IDs or emails.
 *    A booking made from an account gets an email that says to sign in
 *    to My Trips instead: an account's bookings are managed there.
 * 2. POST /manage-booking/open {token}: the link's page swaps the token
 *    (once) for a guest session limited to that booking's own pages
 *    (RestrictGuestCheckoutSessions): view, ticket, invoice, cancel.
 * 3. GET /manage-booking/{id}: the booking, with whether it can still be
 *    cancelled online.
 */
class ManageBookingController extends Controller
{
    public const LINK_MINUTES = 30;

    protected const CACHE_PREFIX = 'manage-booking:';

    public function __construct(protected NotificationService $notifications) {}

    public function requestLink(Request $request)
    {
        $data = $request->validate([
            'booking' => ['required', 'string', 'max:40'],
            'email' => ['required', 'email', 'max:190'],
        ]);
        $code = strtoupper(trim($data['booking']));
        $email = strtolower(trim($data['email']));

        $booking = Booking::withoutTenantScope()
            ->where(fn ($q) => $q->where('booking_code', $code)->orWhere('booking_reference', $code))
            ->first();

        if ($booking && $this->emailMatches($booking, $email)
            // One email per booking a minute, so the form can't flood an inbox.
            && Cache::add(self::CACHE_PREFIX.'sent:'.$booking->id, 1, now()->addMinute())) {
            try {
                $this->sendLink($booking, $email);
            } catch (Throwable $e) {
                Log::warning("Find my booking email for booking {$booking->id} failed: ".$e->getMessage());
            }
        }

        return response()->json([
            'message' => 'If the booking ID and email match a booking, we have emailed a link to manage it. The link works once, for '.self::LINK_MINUTES.' minutes.',
        ]);
    }

    public function open(Request $request, GuestCheckoutService $guestCheckout)
    {
        $data = $request->validate(['token' => ['required', 'string', 'size:48']]);

        $bookingId = Cache::pull(self::CACHE_PREFIX.hash('sha256', $data['token']));
        $booking = $bookingId ? Booking::withoutTenantScope()->find($bookingId) : null;
        $owner = $booking?->createdBy;
        if (! $booking || ! $owner || ! $owner->is_guest) {
            return response()->json(['message' => 'This link has expired or was already used. Ask for a new one below.'], 410);
        }

        return response()->json([
            'token' => $guestCheckout->issueToken($owner),
            'booking' => $this->summary($booking),
        ]);
    }

    public function show(Request $request, int $booking)
    {
        $model = Booking::withoutTenantScope()->findOrFail($booking);
        abort_unless((int) $model->created_by_user_id === (int) $request->user()->id, 403, 'This link is for another booking.');

        return response()->json(['data' => $this->summary($model)]);
    }

    protected function emailMatches(Booking $booking, string $email): bool
    {
        $contact = strtolower(trim((string) $booking->contact_email));
        $account = strtolower(trim((string) $booking->createdBy?->email));

        return ($contact !== '' && hash_equals($contact, $email)) || ($account !== '' && hash_equals($account, $email));
    }

    protected function sendLink(Booking $booking, string $email): void
    {
        $site = rtrim((string) (PdfBranding::siteUrl($booking->tenant) ?: config('app.frontend_url')), '/');

        if ($booking->createdBy?->is_guest) {
            $token = Str::random(48);
            Cache::put(self::CACHE_PREFIX.hash('sha256', $token), $booking->id, now()->addMinutes(self::LINK_MINUTES));
            $event = 'manage_booking_link';
            $url = $site.'/manage-booking?t='.$token;
        } else {
            $event = 'manage_booking_sign_in';
            $url = $site.'/login?redirect='.rawurlencode('/my-bookings');
        }

        $vars = $this->notifications->bookingVars($booking, [
            'manage_url' => $url,
            'minutes' => (string) self::LINK_MINUTES,
        ]);
        $this->notifications->send($event, 'email', $email, $vars, $booking->tenant, $booking->id);
    }

    /** What the page shows. The contact details stay masked. */
    protected function summary(Booking $booking): array
    {
        $vars = $this->notifications->bookingVars($booking);
        $documents = [
            Booking::MODULE_FLIGHT => 'flights/bookings/%d/ticket.pdf',
            Booking::MODULE_HOTEL => 'hotels/bookings/%d/voucher.pdf',
            Booking::MODULE_BUS => 'bus/bookings/%d/ticket.pdf',
        ];
        $paid = in_array($booking->status, [Booking::STATUS_CONFIRMED, Booking::STATUS_TICKETED], true);

        return [
            'id' => $booking->id,
            'booking_code' => $vars['booking_code'],
            'module' => $booking->module,
            'service' => $vars['service'],
            'trip' => $vars['trip'],
            'travel_date' => $booking->travel_date_start?->toDateString(),
            'status' => $booking->status,
            'total_amount' => (string) $booking->total_amount,
            'currency' => $booking->currency,
            'lead_traveller' => $vars['customer_name'],
            'contact_email' => $this->mask((string) $booking->contact_email),
            'can_cancel' => MyBookingCancellationController::canCancel($booking, $booking->createdBy),
            'can_cancel_travellers' => PassengerCancellationController::canCancelTravellers($booking, $booking->createdBy),
            'travellers' => PassengerCancellationController::travellerRows($booking),
            'ticket_path' => $paid && isset($documents[$booking->module]) ? sprintf($documents[$booking->module], $booking->id) : null,
            'invoice_path' => $paid ? sprintf('bookings/%d/invoice.pdf', $booking->id) : null,
        ];
    }

    protected function mask(string $email): string
    {
        if (! str_contains($email, '@')) {
            return '';
        }
        [$name, $domain] = explode('@', $email, 2);

        return substr($name, 0, 2).str_repeat('•', max(1, min(6, strlen($name) - 2))).'@'.$domain;
    }
}
