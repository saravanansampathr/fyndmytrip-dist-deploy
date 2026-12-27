# Travel assistant (chatbot) — website, app, WhatsApp, voice

One assistant ("brain") answers on every channel. Each channel only turns its
input into text, calls `AssistantEngine::handle()`, and shows or speaks the reply.

| Channel | Where | Code |
|---|---|---|
| Website chat window | every public page of `frontend/` (not the staff portal) and `storefront/` | `tools/assistant/fmt-assistant.src.js` → `frontend/fmt-assistant.js`, `storefront/js/fmt-assistant.js` |
| Android / iOS app | Home (chat icon) and Account → Chat with us | `mobile/app/assistant.tsx` |
| WhatsApp (wa.fyndmytrip.com) | inbound messages | call `AssistantEngine` from the WhatsApp webhook (see "WhatsApp" below) |
| Phone calls | hosted voice agent or Plivo | `AssistantVoiceController`, see [VOICE.md](VOICE.md) |

## What it does

- **Search help**: "flights Delhi to Mumbai on 20 Jan", "hotels in Goa", "bus Chennai to Bengaluru tomorrow" →
  a button to the site's own results page (the app opens its own results screen). Asks for a missing city.
- **Booking status**: "status of FMTFL25122501" → asks for the booking's email or mobile number, then shows
  status, travel date and refund progress. Signed-in owners see it at once. Three wrong tries lock lookups
  in that chat. An unknown code gets the same question, so codes can't be guessed.
- **Visa**: embassy fee (CRM → Visa fees by country), our service charge + 18% GST on it, both non-refundable,
  processing time. Countries with no fee in CRM say "on request".
- **Insurance, holidays, cabs, cruises, activities**: short answer + button to the page.
- **FAQ**: answers from Admin settings → Banners, offers & FAQ (a partner's FAQ first); policy questions
  link to the published policy pages.
- **Hand-off to staff**: cancellations, refunds, date/name changes, payment problems, wallet questions and
  "talk to a person" always go to the team:
  - with a booking the customer proved is theirs → **support ticket** on that booking (Support desk), high
    priority for refund/payment/cancel;
  - otherwise → **lead** in CRM → Leads (source `assistant`) with name and mobile/email.
  Staff can also reply inside the website/app chat (API below); the chat shows "Our team".
- **Languages**: English, Hindi and Tamil replies are written in `Replies.php`. Telugu, Kannada, Malayalam,
  Bengali, Marathi, Gujarati, Punjabi, Odia and Hinglish work when an AI connection is set up (the fixed
  replies are translated once and cached; the customer's data is never sent for translation). The language
  is detected from the script typed, or picked in the chat window.

## Safety rules (built into the code, not just the prompt)

1. **No card, CVV, OTP, PIN, UPI PIN, bank account or password is ever processed or stored.**
   `Guards/SensitiveDataGuard` masks them before anything else runs (card numbers checked with the Luhn
   rule); the turn stops with a safety note. Aadhaar, PAN and passport numbers are masked and the chat goes on.
   The chat window shows the masked text in the customer's own bubble too.
2. **No money actions.** There is no tool that cancels, refunds, changes, pays or tops up. Money words found by
   the rules always win over anything the AI says, and go to a person.
3. **Prompt injection.** The AI is only asked to pick one intent from a fixed list and fill a few plain
   slots (`AiPlanner`); its output is validated and anything else is dropped. Booking data is never sent to
   the AI. Every action runs in our own code with its own checks (the booking email/mobile check cannot be
   skipped by anything typed). `Guards/InjectionGuard` flags attempts for staff review (`meta.injection`).
4. **AI replies** (only for general travel chat like "best time to visit Ladakh") are cleaned of links,
   emails and phone numbers and capped in length.
5. **Multi-tenant.** A conversation belongs to the site it started on (white-label domain via
   `X-Storefront-Host`). A partner's assistant only finds bookings of that partner's account tree; partner
   admins only see their own conversations.
6. **Retention.** Conversations are deleted after 180 days (`assistant:prune`, daily 03:30; Admin can set
   7–730 days). Hand-offs live on as their lead or ticket.
7. **Rate limits / bot check**: 30 messages a minute per visitor plus the site's bot check (`captcha` middleware).

## Free voice in the chat (no call charges)

- **Website**: a mic button lets the customer talk; the browser turns speech into text (Chrome, Edge, Safari and
  Samsung Internet; Firefox has no mic button). The speaker button in the header reads replies aloud with the
  device's own voices; a spoken message switches it on. Language follows the language picker (en-IN, hi-IN,
  ta-IN, …). Chrome and Edge send the audio to Google's or Microsoft's speech service to turn it into text;
  only the text reaches our server, and the same card/OTP/password guard applies to it.
- **App**: customers talk with the mic key on their phone keyboard (Gboard, iPhone keyboard), and the speaker
  button reads replies aloud (`expo-speech`, on the phone). Needs the next app build.
- Cost: nothing for us or the customer. Hindi and Tamil voices are on most Android phones and iPhones; some
  phones or desktop browsers lack a voice for a language and then read in English.
- What can't be free: real phone-number calls (telecom per-minute charges and a monthly number rent) — see
  [VOICE.md](VOICE.md).

## Without an AI key / with one

Everything above works **with no AI connection** (free rule-based understanding). Connecting an AI in
**Admin → AI & automation** (Gemini with its free tier, any OpenAI-style API including a self-hosted model,
or Claude) adds: understanding of unusual wording, the extra Indian languages, and short travel-chat answers.
The AI is called only when the rules are unsure, so most messages cost nothing.

Free choices (prices and limits checked 25 Dec 2026; confirm before relying on them):
- **Google Gemini 2.5 Flash-Lite, free tier** (AI Studio key, no card): free, rate-limited. Google's pricing page
  says free-tier content is used to improve Google's products, so customer messages would be seen by Google.
  The paid tier ($0.10 in / $0.40 out per million tokens, a few rupees a day at this bot's size) doesn't.
- **Groq free plan** (OpenAI-style API, open models): free, with daily request caps per model (shown in the
  Groq console). Set provider `openai`, base URL `https://api.groq.com/openai/v1`.
- **Self-hosted open model** (Ollama, provider `openai` with a base URL): no per-message cost and data stays with
  you, but it needs its own server (a VPS with enough RAM), which shared cPanel hosting can't run, so it isn't free.
- **No AI at all**: everything in "What it does" still works in English, Hindi and Tamil.

## Files

```
backend/app/Domains/Assistant/
  Models/AssistantConversation.php, AssistantMessage.php
  Guards/SensitiveDataGuard.php, InjectionGuard.php
  Services/AssistantEngine.php      the brain (start here)
  Services/IntentRouter.php         free rules (English, Hinglish, Hindi/Tamil money words), date parser
  Services/AiPlanner.php            AI: intent + slots only, validated
  Services/Replies.php              every fixed sentence (en, hi, ta) + cached AI translation
  Services/LanguageDetector.php, ConversationFinder.php, AssistantSettings.php
  Tools/SearchLinks.php, BookingLookup.php, VisaInfo.php, FaqLookup.php, Handoff.php
  Voice/VoiceGateway.php            speech clean-up (spoken booking codes, emails), speakable text
backend/app/Http/Controllers/Api/
  AssistantConversationController.php   public: config, messages, conversation
  AssistantAdminController.php          staff: list, show, reply, close, settings
  AssistantVoiceController.php          calls: hosted agent + Plivo
  AssistantController.php               older /assistant/chat (kept for old cached pages)
backend/database/migrations/2024_02_01_000178_create_assistant_tables.php
backend/app/Console/Commands/PruneAssistantConversations.php
backend/tests/Feature/AssistantChatbotTest.php, AssistantVoiceTest.php
tools/assistant/fmt-assistant.src.js, patch_assistant.py    website window (wired in tools/build_portal.sh)
mobile/app/assistant.tsx                                    app screen
```

## API

Public (website/app; `X-Storefront-Host` picks the site):

| | |
|---|---|
| `GET /api/assistant/config?channel=web\|app` | `{enabled, brand, ai, languages, chips}` |
| `POST /api/assistant/messages` | `{conversation_id?, message, channel, language?}` → `{conversation_id, reply, actions[{label,url}], quick_replies[{label,text}], handoff, transfer, language, intent, user_text}` |
| `GET /api/assistant/conversations/{uuid}?after=ID` | messages so far (polled every 15 s while open for staff replies) |

Staff (signed in; platform staff see all, partner admins their own tree):

| | |
|---|---|
| `GET /api/admin/assistant/conversations?status=handoff&channel=web` | hand-offs first |
| `GET /api/admin/assistant/conversations/{id}` | with messages |
| `POST /api/admin/assistant/conversations/{id}/reply` `{text}` | shows in the customer's chat |
| `POST /api/admin/assistant/conversations/{id}/close` | |
| `GET/PUT /api/admin/assistant/settings` | PUT super admin only: `enabled`, `channels.{web,app,whatsapp,voice}`, `keep_days`, `voice.*` (secrets write-only) |

## WhatsApp (for the wa.fyndmytrip.com automation)

When an inbound text message arrives (Meta Cloud API or wacrm forward), after the signature check:

```php
$site = /* tenant that owns the WhatsApp number */;
$c = app(\App\Domains\Assistant\Services\ConversationFinder::class)
        ->forExternal('whatsapp', $fromNumber, $site);           // number stored only as a keyed hash
$out = app(\App\Domains\Assistant\Services\AssistantEngine::class)
        ->handle($c, $text, ['site' => $site, 'contact' => ['phone' => '+'.$fromNumber]]);
// send $out['reply'] as a session (free-form) message; $out['actions'] hold full https links on the site
```

Turn it on with `channels.whatsapp = true`. Replies inside Meta's 24-hour customer-service window need no
template; anything sent later must use an approved template (that is the WhatsApp task's job).

## Deploy (demo first, then live with a backup)

Backend (cPanel; same steps as every release):

1. Back up: `php artisan backup:run` (database + uploads, in `storage/app/backups`) and a copy of the files you replace.
2. Upload the new/changed files listed under "Files" (and `routes/api.php`, `routes/console.php`,
   `app/Domains/Settings/Services/SettingsService.php`, `app/Domains/Marketing/Models/Lead.php`).
3. `php artisan migrate --force` (adds `assistant_conversations`, `assistant_messages`).
4. `php artisan config:cache && php artisan route:cache`.
5. Check: `GET /api/assistant/config` answers `{"data":{"enabled":true,...}}`.

Website: the site bundle does not change. Upload `frontend/fmt-assistant.js` to the site root and add
`<script src="/fmt-assistant.js?v=<version>" defer></script>` before the `/assets/index-*.js` script tag in
`index.html` and `seo/shell.html` (what `tools/assistant/patch_assistant.py` does in the build). The script
hides the bundle's older built-in chat button and shows the new window on the same public pages; removing the
script tag brings the old one back. The template storefront (`storefront/`) already loads `js/fmt-assistant.js`.

App: the screen ships with the next app build (`mobile/`, EAS); nothing changes for the API.

To switch the chat off at once: `PUT /api/admin/assistant/settings {"channels":{"web":false}}` (the window hides).
