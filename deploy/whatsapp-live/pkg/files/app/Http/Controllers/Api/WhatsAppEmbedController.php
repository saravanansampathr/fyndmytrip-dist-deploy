<?php

namespace App\Http\Controllers\Api;

use App\Domains\Tenancy\Models\Tenant;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * The WhatsApp inbox inside the CRM (one login).
 *
 * There is no separate WhatsApp sign-in: /wa/ and GET /api/whatsapp/open send
 * everyone to the CRM's WhatsApp page (FRONTEND_URL/whatsapp), where the CRM
 * login is the only login.
 *
 * GET /api/whatsapp/embed serves the inbox page (public/wa/inbox.html), marked as embedded and
 * allowed to be shown only by the CRM websites: FRONTEND_URL, the companies'
 * own domains and WHATSAPP_EMBED_PARENTS. The CRM page (fmt-whatsapp.js) shows
 * it in a frame and hands over the CRM sign-in by postMessage; the page
 * accepts that only from the same list (public/wa/wa.js, "inside the CRM").
 * Nothing secret is in this page, and every inbox call still needs the token.
 */
class WhatsAppEmbedController extends Controller
{
    public function show(): Response
    {
        $parents = self::parents();
        $html = (string) file_get_contents(public_path('wa/inbox.html'));
        $html = preg_replace('/<html lang="en">/', '<html lang="en" data-embed="1" data-parents="'.e(implode(' ', $parents)).'">', $html, 1);

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            // Only frame-ancestors here; the page's own policy (meta tag) covers the rest.
            'Content-Security-Policy' => 'frame-ancestors '.implode(' ', $parents),
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /** The one address for WhatsApp: the CRM's own WhatsApp page. */
    public function open(): RedirectResponse
    {
        return redirect()->away(rtrim((string) config('app.frontend_url'), '/').'/whatsapp');
    }

    /** https origins of the CRM websites allowed to show the inbox. */
    public static function parents(): array
    {
        $hosts = [parse_url((string) config('app.frontend_url'), PHP_URL_HOST)];
        foreach (array_filter(array_map('trim', explode(',', (string) config('whatsapp.embed_parents')))) as $extra) {
            $hosts[] = parse_url(str_contains($extra, '://') ? $extra : 'https://'.$extra, PHP_URL_HOST);
        }
        $hosts = array_merge($hosts, Tenant::query()->where('status', Tenant::STATUS_ACTIVE)->whereNotNull('custom_domain')->limit(500)->pluck('custom_domain')->all());

        return collect($hosts)->map(fn ($h) => strtolower(trim((string) $h)))
            ->filter(fn ($h) => preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $h))
            ->unique()->map(fn ($h) => 'https://'.$h)->values()->all();
    }
}
