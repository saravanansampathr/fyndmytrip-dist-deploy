<?php

namespace App\Http\Controllers\Api;

use App\Domains\Booking\Models\Booking;
use App\Domains\WhatsApp\Services\PayLinks;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * The payment link sent in a WhatsApp chat (signed, 24 hours) and the page the
 * customer comes back to. No card or bank detail is ever asked for here: the
 * link opens the payment gateway's own page.
 */
class WhatsAppPayController extends Controller
{
    public function pay(int $booking, PayLinks $links)
    {
        $b = Booking::withoutTenantScope()->findOrFail($booking);

        return redirect()->away($links->destination($b));
    }

    public function paid(Request $request)
    {
        $ok = $request->query('status') === 'success';
        $back = PayLinks::backToChat(null);
        $title = $ok ? 'Payment received' : 'Payment not completed';
        $text = $ok
            ? 'Thank you. Your confirmation will arrive in your WhatsApp chat with us in a moment.'
            : 'The payment did not go through. If money left your account, your bank returns it automatically. You can try again from the link in your WhatsApp chat.';
        $button = $back ? '<p><a class="btn" href="'.e($back).'">Back to WhatsApp</a></p>' : '';
        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>'.e($title).'</title>'
            .'<style>body{font-family:system-ui,sans-serif;max-width:480px;margin:15vh auto;padding:0 20px;text-align:center;color:#0f172a}.btn{display:inline-block;margin-top:12px;padding:12px 22px;border-radius:10px;background:#25d366;color:#fff;text-decoration:none;font-weight:600}</style></head>'
            .'<body><h1>'.e($title).'</h1><p>'.e($text).'</p>'.$button.'<p style="color:#64748b;font-size:13px">'.e(PayLinks::SAFETY).'</p></body></html>';

        return response($html, 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer']);
    }
}
