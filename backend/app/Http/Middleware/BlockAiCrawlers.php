<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * AI crawlers and AI "fetch this page" agents may not read the API (prices,
 * packages, visa lists, page content). The website refuses them in its
 * .htaccess and robots.txt; this does the same for anyone calling the API
 * directly. The list is in config/security.php (ai_crawlers). Generic HTTP
 * clients are not refused here, because the phone app and partners use them.
 */
class BlockAiCrawlers
{
    public function handle(Request $request, Closure $next)
    {
        $agent = (string) $request->userAgent();
        $bots = (array) config('security.ai_crawlers', []);
        if ($agent !== '' && $bots && ! $request->is('api/partner/v1/*') && ! $request->is('api/payments/webhooks/*')) {
            foreach ($bots as $bot) {
                if ($bot !== '' && stripos($agent, $bot) !== false) {
                    return response()->json(['message' => 'Automated copying of this service is not allowed.'], 403);
                }
            }
        }

        return $next($request);
    }
}
