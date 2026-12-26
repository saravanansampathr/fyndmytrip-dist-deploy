<?php

namespace App\Domains\WhatsApp\Services;

use App\Domains\Booking\Models\Booking;
use App\Domains\Booking\Services\BookingTicketPdf;
use App\Domains\Notifications\Models\NotificationGatewayConfig;
use App\Domains\Notifications\Services\NotificationService;
use App\Domains\WhatsApp\Models\WhatsAppMessage;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The ticket, voucher or policy as a PDF in the customer's WhatsApp, right
 * after the confirmation message (and after a change), the way airlines and
 * bus companies send it: the customer downloads it straight from the chat.
 *
 * Inside the 24-hour window the file goes as a plain document message; after
 * it, as the approved "document_ready" template with the PDF on top. Can be
 * switched off in the inbox's Automations tab ("document_ready").
 */
class DocumentMessages
{
    public const EVENT = 'document_ready';

    /** Booking messages that are followed by the booking's PDF. */
    public const AFTER = ['booking_confirmed', 'insurance_policy_issued', 'booking_changed'];

    /** What the PDF is called in the message, per module. */
    public const NAMES = [
        Booking::MODULE_FLIGHT => 'e-ticket',
        Booking::MODULE_HOTEL => 'hotel voucher',
        Booking::MODULE_BUS => 'bus ticket',
        Booking::MODULE_CAB => 'cab voucher',
        Booking::MODULE_CRUISE => 'cruise ticket',
        Booking::MODULE_ACTIVITY => 'activity voucher',
        Booking::MODULE_INSURANCE => 'insurance policy',
    ];

    public function __construct(
        protected Conversations $conversations,
        protected MetaCloudClient $meta,
        protected TemplateCatalogue $catalogue,
        protected Automations $automations,
    ) {
    }

    /**
     * Called by NotificationService once a booking message went out on Meta.
     * Runs after the response where there is one, so the customer's page does
     * not wait for the PDF. Never throws.
     */
    public function queueAfter(string $event, ?int $bookingId, NotificationGatewayConfig $gateway, string $to): void
    {
        if (! $bookingId || ! in_array($event, self::AFTER, true) || $gateway->provider !== MetaCloudClient::PROVIDER) {
            return;
        }
        $run = function () use ($bookingId, $gateway, $to) {
            $booking = Booking::query()->find($bookingId);
            if ($booking) {
                $this->send($booking, $gateway, $to);
            }
        };
        app()->runningInConsole() ? $run() : app()->terminating($run);
    }

    /** Sends the booking's PDF to this number. Null when there is nothing to send or it is switched off. */
    public function send(Booking $booking, NotificationGatewayConfig $gateway, string $to, ?int $userId = null): ?WhatsAppMessage
    {
        try {
            if (! isset(self::NAMES[$booking->module]) || ! $this->automations->isOn(Conversations::tenantIdFor($gateway), self::EVENT)) {
                return null;
            }
            $pdf = app(BookingTicketPdf::class)->forBooking($booking);
            if (! $pdf) {
                return null;
            }
            $conv = $this->conversations->conversation($gateway, $to);
            $name = self::NAMES[$booking->module];
            if ($conv->windowOpen()) {
                return $this->conversations->sendDocument($conv, $pdf['data'], $pdf['mime'], $pdf['name'], 'Your '.$name.' for booking '.$booking->booking_code.'.', self::EVENT, $booking->id, $userId);
            }

            $vars = app(NotificationService::class)->bookingVars($booking, ['document_name' => $name]);
            $parts = $this->catalogue->sendParts(self::EVENT, $vars);
            if (! $parts) {
                return null;
            }
            $mediaId = $this->meta->uploadMedia($gateway, $pdf['data'], $pdf['mime'], $pdf['name']);
            $id = $this->meta->sendTemplate($gateway, $conv->wa_id, $parts['name'], $parts['language'], $parts['body'], $parts['buttons'], false,
                ['type' => 'document', 'id' => $mediaId, 'filename' => $pdf['name']]);

            return $this->conversations->recordOutbound($conv, [
                'wa_message_id' => $id,
                'type' => 'template',
                'body' => NotificationService::render($this->catalogue->forEvent(self::EVENT)['body'], $vars),
                'template_name' => $parts['name'],
                'media_id' => $mediaId,
                'media_mime' => $pdf['mime'],
                'event' => self::EVENT,
                'booking_id' => $booking->id,
                'sent_by_user_id' => $userId,
            ]);
        } catch (Throwable $e) {
            Log::warning('WhatsApp PDF for booking '.$booking->id.' not sent: '.$e->getMessage());

            return null;
        }
    }
}
