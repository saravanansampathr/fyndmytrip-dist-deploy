<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Security\BotGuard;
use App\Support\Security\SecurityEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * The "I am not a robot" check shared by the website, portal and phone app
 * (see BotGuard). GET tells the page which provider/site key to show, POST
 * swaps a solved check for a 30-minute human pass, and /widget is the tiny
 * page the phone app opens in a web view to run the same check.
 */
class BotCheckController extends Controller
{
    public function __construct(protected BotGuard $guard) {}

    public function config(): JsonResponse
    {
        return response()->json($this->guard->publicConfig());
    }

    public function pass(Request $request): JsonResponse
    {
        if (! $this->guard->enabled()) {
            return response()->json(['enabled' => false, 'pass' => null]);
        }
        $data = $request->validate(['captcha_token' => ['required', 'string', 'max:4096']]);
        if (! $this->guard->verifyCaptcha($data['captcha_token'], (string) $request->ip())) {
            SecurityEvents::record('captcha_failed', ['path' => $request->path()]);

            return response()->json([
                'message' => 'Please complete the "I am not a robot" check and try again.',
                'bot_check' => true,
                'errors' => ['captcha_token' => ['Please complete the "I am not a robot" check.']],
            ], 422);
        }

        return response()->json(['enabled' => true] + $this->guard->issuePass($request));
    }

    /** Page for the phone app's web view: shows the check and hands the token back to the app. */
    public function widget(): Response
    {
        $cfg = $this->guard->publicConfig();
        $nonce = Str::random(24);
        $origins = [
            'turnstile' => 'https://challenges.cloudflare.com',
            'recaptcha' => 'https://www.google.com https://www.gstatic.com https://www.recaptcha.net',
            'hcaptcha' => 'https://js.hcaptcha.com https://hcaptcha.com https://*.hcaptcha.com',
        ][$cfg['provider'] ?? ''] ?? '';
        $json = json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $script = $cfg['enabled'] ? '<script nonce="'.$nonce.'" src="'.e($cfg['script']).'"></script>' : '';

        $html = <<<HTML
<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Security check</title>
<style>html,body{margin:0;font:15px system-ui,sans-serif;background:#fff;color:#0b2545}#w{display:flex;justify-content:center;padding:12px}p{text-align:center;margin:8px 12px}</style>
</head><body><p>Quick security check</p><div id="w"></div>
<script nonce="{$nonce}">
(function(){var cfg={$json};function send(m){try{window.ReactNativeWebView.postMessage(JSON.stringify(m))}catch(e){}}
if(!cfg.enabled){send({skip:true});return}
var opts={sitekey:cfg.site_key,callback:function(t){send({token:t})},'error-callback':function(){send({error:true})},'expired-callback':function(){send({expired:true})}};
function go(){var api=cfg.provider==='turnstile'?window.turnstile:cfg.provider==='hcaptcha'?window.hcaptcha:window.grecaptcha;if(!api||!api.render){return setTimeout(go,150)}api.render('#w',opts)}
go();})();
</script>{$script}</body></html>
HTML;

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            'Content-Security-Policy' => "default-src 'none'; script-src 'nonce-{$nonce}' {$origins}; frame-src {$origins}; connect-src {$origins}; style-src 'unsafe-inline'; img-src data: {$origins}; base-uri 'none'; form-action 'none'",
        ]);
    }
}
