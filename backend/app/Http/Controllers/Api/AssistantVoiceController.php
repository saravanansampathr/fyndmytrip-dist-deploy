<?php

namespace App\Http\Controllers\Api;

use App\Domains\Assistant\Models\AssistantConversation;
use App\Domains\Assistant\Services\AssistantEngine;
use App\Domains\Assistant\Services\AssistantSettings;
use App\Domains\Assistant\Services\Replies;
use App\Domains\Assistant\Voice\VoiceGateway;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Services\TenantContext;
use App\Http\Controllers\Controller;
use App\Support\Security\SecurityEvents;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The travel assistant on phone calls. Two ways to connect a number
 * (docs/assistant/VOICE.md):
 *
 * 1. Hosted voice agent (recommended: Bolna, or Vapi / Retell). The
 *    platform answers the call, listens and speaks in Indian languages, and
 *    sends each thing the caller says to
 *        POST /api/assistant/voice/turn
 *    with "Authorization: Bearer <tool secret>" (or an X-Assistant-Signature
 *    HMAC). It speaks our reply and transfers the call when we say so.
 *
 * 2. Plivo number straight to this server (no platform fee, turn by turn):
 *        POST /api/assistant/voice/plivo/answer   (Answer URL)
 *        POST /api/assistant/voice/plivo/input    (each spoken answer)
 *    Every request must carry Plivo's X-Plivo-Signature-V3.
 *
 * Calls can check bookings, visa facts and FAQs and pass the caller to the
 * team. Nothing on a call can pay, cancel or refund.
 */
class AssistantVoiceController extends Controller
{
    public function __construct(protected AssistantSettings $settings, protected VoiceGateway $voice, protected Replies $replies) {}

    // ---- 1. Hosted voice agent -------------------------------------------------

    public function turn(Request $request)
    {
        $this->voiceOn('hosted');
        abort_unless($this->hostedAuthorised($request), 401, 'Bad signature.');

        $data = $request->validate([
            'call_id' => ['required', 'string', 'max:100'],
            'text' => ['required', 'string', 'max:'.AssistantEngine::MAX_INPUT],
            'caller' => ['nullable', 'string', 'regex:/^\+?[0-9 ()-]{6,20}$/'],
            'language' => ['nullable', 'string', 'max:8'],
        ]);
        $site = $this->site($request);
        $c = $this->voice->conversation($data['call_id'], $site);
        $caller = isset($data['caller']) ? '+'.ltrim(preg_replace('/[^\d+]/', '', $data['caller']), '+') : null;
        $lang = isset($data['language']) ? strtolower(substr($data['language'], 0, 2)) : null;

        return response()->json(['data' => $this->voice->turn($c, $data['text'], $caller, $site, $lang)]);
    }

    /** First words of a call, for platforms that ask us for the greeting. */
    public function greeting(Request $request)
    {
        $this->voiceOn('hosted');
        abort_unless($this->hostedAuthorised($request), 401, 'Bad signature.');
        $lang = $this->startLang();
        $probe = new AssistantConversation(['tenant_id' => $this->site($request)?->id, 'channel' => 'voice']);

        return response()->json(['data' => [
            'reply' => $this->voice->speakable($this->hello($probe, $lang)),
            'locale' => VoiceGateway::LOCALES[$lang] ?? 'en-IN',
        ]]);
    }

    protected function hostedAuthorised(Request $request): bool
    {
        $secret = $this->settings->voice('tool_secret');
        if ($secret === '') {
            return false;
        }
        $bearer = (string) $request->bearerToken();
        if ($bearer !== '' && hash_equals($secret, $bearer)) {
            return true;
        }
        $sig = (string) $request->header('X-Assistant-Signature', '');
        $ok = $sig !== '' && hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), $sig);
        if (! $ok) {
            SecurityEvents::record('assistant_voice_bad_signature', ['ip' => $request->ip()]);
        }

        return $ok;
    }

    // ---- 2. Plivo straight to this server ---------------------------------------

    public function plivoAnswer(Request $request)
    {
        $this->voiceOn('plivo');
        abort_unless($this->plivoAuthorised($request), 401);
        $lang = $this->startLang();
        $site = $this->site($request);
        $c = $this->voice->conversation((string) $request->input('CallUUID', 'unknown'), $site, $lang);
        $text = $this->hello($c, $lang);

        return $this->xml($this->gather($this->voice->speakable($text), VoiceGateway::LOCALES[$lang] ?? 'en-IN', 0));
    }

    public function plivoInput(Request $request)
    {
        $this->voiceOn('plivo');
        abort_unless($this->plivoAuthorised($request), 401);
        $site = $this->site($request);
        $c = $this->voice->conversation((string) $request->input('CallUUID', 'unknown'), $site);
        $locale = VoiceGateway::LOCALES[$c->language] ?? 'en-IN';
        $heard = trim((string) $request->input('Speech', ''));
        $misses = (int) $request->query('miss', 0);

        if ($heard === '') {
            $transfer = $this->settings->voice('transfer_number');
            if ($misses >= 1 && $transfer !== '') {
                return $this->xml($this->say($this->replies->say('voice_transfer', $c->language), $locale).$this->dial($transfer));
            }
            if ($misses >= 1) {
                return $this->xml($this->say($this->replies->say('voice_bye', $c->language), $locale).'<Hangup/>');
            }

            return $this->xml($this->gather($this->replies->say('voice_no_input', $c->language), $locale, $misses + 1));
        }

        $from = preg_replace('/\D/', '', (string) $request->input('From', ''));
        $out = $this->voice->turn($c, $heard, $from !== '' ? '+'.$from : null, $site);
        if ($out['transfer']) {
            return $this->xml($this->say($out['reply'].' '.$this->replies->say('voice_transfer', $out['language']), $out['locale']).$this->dial($out['transfer_to']));
        }

        return $this->xml($this->gather($out['reply'], $out['locale'], 0));
    }

    /**
     * X-Plivo-Signature-V3: base64(HMAC-SHA256(url + "." + sorted POST
     * name+value pairs + "." + nonce, auth token)). Plivo may send several
     * signatures (one per active token), comma-separated.
     */
    protected function plivoAuthorised(Request $request): bool
    {
        $token = $this->settings->voice('plivo_auth_token');
        $header = (string) $request->header('X-Plivo-Signature-V3', '');
        $nonce = (string) $request->header('X-Plivo-Signature-V3-Nonce', '');
        if ($token === '' || $header === '' || $nonce === '') {
            return false;
        }
        $params = $request->isMethod('post') ? $request->request->all() : [];
        ksort($params, SORT_STRING);
        $pairs = '';
        foreach ($params as $k => $v) {
            $pairs .= $k.(is_scalar($v) ? (string) $v : '');
        }
        $urls = array_unique([$request->fullUrl(), preg_replace('/^http:/', 'https:', $request->fullUrl())]);
        foreach ($urls as $url) {
            $base = $request->isMethod('post') ? $url.'.'.$pairs.'.'.$nonce : $url.'.'.$nonce;
            $expected = base64_encode(hash_hmac('sha256', $base, $token, true));
            foreach (explode(',', $header) as $sig) {
                if (hash_equals($expected, trim($sig))) {
                    return true;
                }
            }
        }
        SecurityEvents::record('assistant_voice_bad_signature', ['ip' => $request->ip(), 'provider' => 'plivo']);

        return false;
    }

    protected function gather(string $text, string $locale, int $misses): string
    {
        $site = request()->query('site') ? ['site' => (string) request()->query('site')] : [];
        $action = e(url('/api/assistant/voice/plivo/input').'?'.http_build_query($site + ($misses ? ['miss' => $misses] : [])));

        return '<GetInput action="'.$action.'" method="POST" inputType="speech" language="'.e($locale).'" executionTimeout="20" speechEndTimeout="2" redirect="true">'
            .$this->say($text, $locale).'</GetInput>'
            // No answer at all: Plivo carries on here, so ask once more.
            .'<Redirect method="POST">'.e(url('/api/assistant/voice/plivo/input').'?'.http_build_query($site + ['miss' => $misses + 1])).'</Redirect>';
    }

    protected function say(string $text, string $locale): string
    {
        return '<Speak language="'.e($locale).'">'.e($text).'</Speak>';
    }

    protected function dial(string $number): string
    {
        return '<Dial><Number>'.e($number).'</Number></Dial>';
    }

    protected function xml(string $inner): Response
    {
        return response('<?xml version="1.0" encoding="UTF-8"?><Response>'.$inner.'</Response>', 200)->header('Content-Type', 'text/xml');
    }

    protected function voiceOn(string $provider): void
    {
        abort_unless($this->settings->channelOn('voice') && ($this->settings->all()['voice']['provider'] ?? 'none') === $provider, 404);
    }

    /**
     * The site (white-label partner) a number belongs to: the platform's
     * X-Storefront-Host header, or ?site=partner-domain.com on the Plivo
     * answer URL (Plivo can't send headers). Unknown domains fall back to
     * the main site.
     */
    protected function site(Request $request): ?Tenant
    {
        $domain = strtolower(trim((string) $request->query('site', '')));
        if ($domain !== '' && preg_match('/^[a-z0-9.-]{3,190}$/', $domain)) {
            $t = Tenant::query()->where('custom_domain', $domain)->first();
            if ($t) {
                return $t;
            }
        }

        return app(TenantContext::class)->get();
    }

    protected function startLang(): string
    {
        $locale = $this->settings->voice('language') ?: 'en-IN';

        return array_search($locale, VoiceGateway::LOCALES, true) ?: 'en';
    }

    /** The call's first words, with the assistant's name when one is set. */
    protected function hello(AssistantConversation $c, string $lang): string
    {
        $engine = app(AssistantEngine::class);
        $name = $engine->assistantName($c);
        $vars = ['brand' => $engine->brand($c), 'name' => $name];

        return $this->replies->say(str_ends_with($name, ' assistant') ? 'voice_greeting' : 'voice_greeting_named', $lang, $vars);
    }
}
