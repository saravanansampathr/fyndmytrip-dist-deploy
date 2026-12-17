<?php

namespace App\Http\Controllers\Api;

use App\Domains\Marketing\Models\NewsletterSubscriber;
use App\Domains\Privacy\Models\ConsentLog;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * The "Unsubscribe" link in offer, abandoned-search and fare-alert emails.
 * The link is signed (no login needed, cannot be forged for someone else)
 * and turns off offers and journey emails for that email address: the
 * newsletter row, the account's marketing consent and journey emails, with a consent log entry as proof.
 */
class EmailPreferencesController extends Controller
{
    public static function link(string $email): string
    {
        return URL::signedRoute('email.unsubscribe', ['e' => strtolower(trim($email))]);
    }

    public function unsubscribe(Request $request)
    {
        $email = (string) $request->query('e');
        NewsletterSubscriber::query()->where('email', $email)->whereNull('unsubscribed_at')->update(['unsubscribed_at' => now()]);
        // Journey emails (welcome tips, "need help?") stop too.
        User::query()->where('email', $email)->where('engagement_opt_out', false)->update(['engagement_opt_out' => true]);
        User::query()->where('email', $email)->where('marketing_consent', true)->get()->each(function (User $u) use ($request) {
            $u->forceFill(['marketing_consent' => false])->save();
            ConsentLog::query()->create(['user_id' => $u->id, 'tenant_id' => $u->tenant_id, 'email' => $u->email, 'purpose' => 'marketing', 'granted' => false,
                'ip' => $request->ip(), 'user_agent' => mb_substr((string) $request->userAgent(), 0, 255)]);
        });

        return response('<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><title>Unsubscribed</title>'
            .'<body style="font-family:system-ui,sans-serif;max-width:480px;margin:15vh auto;padding:0 20px;color:#0f172a">'
            .'<h1 style="font-size:22px">You are unsubscribed</h1><p>We will not send offers, tips or reminders about searches to this email any more. '
            .'Booking confirmations and tickets will still arrive.</p></body>', 200, ['Content-Type' => 'text/html; charset=utf-8']);
    }
}
