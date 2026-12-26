<?php

namespace App\Domains\WhatsApp\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\Payments\Models\PaymentMethodRoute;
use App\Domains\Payments\Models\PaymentTransaction;
use App\Domains\Payments\Services\PaymentGatewayService;
use App\Domains\WhatsApp\Models\WhatsAppConnection;
use App\Domains\WhatsApp\Models\WhatsAppConversation;
use App\Support\TenantMailBranding;
use Illuminate\Support\Facades\URL;
use Throwable;

/**
 * Paying for a held booking from a WhatsApp chat.
 *
 * The chat only ever carries a link: GET /api/whatsapp/pay/{booking}, signed
 * and valid for 24 hours. Opening it starts the booking's pending payment on
 * the payment gateway's own page (PayU, Cashfree, CCAvenue: card, UPI, net
 * banking), so card numbers, CVV and PINs are never asked for or typed in
 * WhatsApp. After paying, the customer lands on /api/whatsapp/paid, which
 * offers a button back to the same chat, and the usual "payment received" and
 * "booking confirmed" messages arrive there (NotificationService).
 */
class PayLinks
{
    /** Methods tried in order; hosted gateways show every method on their own page. */
    protected const METHODS = [PaymentMethodRoute::METHOD_UPI, PaymentMethodRoute::METHOD_DEBIT_CARD, PaymentMethodRoute::METHOD_CREDIT_CARD, PaymentMethodRoute::METHOD_NETBANKING];

    public const SAFETY = 'We never ask for card numbers, CVV, OTPs or PINs on WhatsApp.';

    public function __construct(protected PaymentGatewayService $payments, protected Conversations $conversations)
    {
    }

    public function link(Booking $booking): string
    {
        return URL::temporarySignedRoute('whatsapp.pay', now()->addHours(24), ['booking' => $booking->id]);
    }

    /** Sends the link in the chat: as a message inside the 24-hour window, else as the approved "payment pending" template. */
    public function send(WhatsAppConversation $conv, Booking $booking, ?int $userId = null): string
    {
        abort_unless($booking->status === Booking::STATUS_HELD, 422, 'Only a booking that is held and not paid yet can get a payment link.');
        $link = $this->link($booking);
        $vars = app(NotificationService::class)->bookingVars($booking);
        if ($conv->windowOpen()) {
            $this->conversations->sendText($conv, "Here is the secure payment page for booking {$booking->booking_code} ({$vars['trip']}), amount due {$vars['amount']}:\n{$link}\n\nYou pay on the payment gateway's own page (card, UPI or net banking), and the confirmation comes back to this chat. ".self::SAFETY, 'pay_link', $userId);

            return 'message';
        }
        app(NotificationService::class)->send('payment_pending', 'whatsapp', '+'.$conv->wa_id, $vars + [
            'pay_url' => $link,
            'hold_expires' => $booking->created_at->copy()->addMinutes((int) app(\App\Domains\Settings\Services\SettingsService::class)->value('platform', 'hold_expiry_minutes', 60))
                ->timezone(config('app.display_timezone', 'Asia/Kolkata'))->format('d M, h:i A'),
        ], $booking->tenant, $booking->id);

        return 'template';
    }

    /** Where the signed link sends the customer: the gateway's page, or My Trips when no online gateway is set up. */
    public function destination(Booking $booking): string
    {
        $fallback = app(NotificationService::class)->bookingVars($booking)['manage_url'];
        $txn = PaymentTransaction::withoutTenantScope()->where('booking_id', $booking->id)
            ->where('status', PaymentTransaction::STATUS_INITIATED)->latest('id')->first();
        if ($booking->status !== Booking::STATUS_HELD || ! $txn) {
            return $fallback;
        }
        $brand = TenantMailBranding::resolve($booking->tenant);
        $passenger = $booking->passengers()->orderBy('id')->first();
        $context = [
            'reference' => $booking->booking_code ?? $booking->booking_reference,
            'brand_name' => $brand['brand_name'],
            'description' => ucfirst((string) $booking->module).' booking '.($booking->booking_code ?? $booking->booking_reference),
            'email' => $booking->contact_email ?? $booking->createdBy?->email,
            'name' => $passenger ? trim(($passenger->first_name ?? '').' '.($passenger->last_name ?? '')) : (string) ($booking->guest_name ?? $booking->createdBy?->name ?? ''),
            'phone' => $booking->contact_phone ?? $booking->createdBy?->phone,
            'return_url' => URL::route('whatsapp.paid'),
        ];
        foreach (self::METHODS as $method) {
            try {
                $out = $this->payments->checkout($booking, $txn, $method, null, $context);
            } catch (Throwable) {
                continue; // no gateway for this method: try the next
            }
            $url = (string) ($out['checkout_url'] ?? $out['url'] ?? '');
            if (str_starts_with($url, 'https://')) {
                return $url;
            }
        }

        return $fallback;
    }

    /** wa.me link back to the business's chat (the platform's number, or the booking's partner's). */
    public static function backToChat(?int $tenantId): ?string
    {
        $conn = WhatsAppConnection::query()->where('status', WhatsAppConnection::STATUS_CONNECTED)
            ->where(fn ($q) => $tenantId ? $q->where('tenant_id', $tenantId)->orWhereNull('tenant_id') : $q->whereNull('tenant_id'))
            ->orderByRaw('tenant_id is null')->first();
        $digits = preg_replace('/\D/', '', (string) $conn?->display_phone_number);

        return $digits !== '' ? 'https://wa.me/'.$digits : null;
    }
}
