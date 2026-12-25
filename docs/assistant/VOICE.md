# Voicebot: the travel assistant on phone calls

Free option first: customers can already **talk to the chat** on the website (mic button) and in the app
(keyboard mic) and hear replies read aloud, at no cost (README, "Free voice in the chat"). This page is about
real phone calls to a number, which always carry telecom charges (per minute and a monthly number rent), so
they can't be free. Calls stay off until a provider is chosen.

Calls use the same assistant as the website (booking status, visa facts, FAQ, hand-off). On a call it
gives no links; search requests are pointed to the website/app or an agent. Money requests and
"talk to a person" create a lead (with the caller's number) and **transfer the call** to the staff
number set in the assistant settings.

The API server is shared cPanel hosting, which cannot hold live audio streams. So the part that listens
and speaks runs at a voice provider; our server only answers each turn over HTTPS.

## Provider comparison (India, prices seen 24–25 Dec 2026, before GST)

| Option | How it works | Cost per minute | Number | Indian languages | Notes |
|---|---|---|---|---|---|
| **A. Bolna + Plivo number** (recommended to start) | Bolna answers, listens, speaks; sends each caller sentence to our `/assistant/voice/turn` | Bolna from 4¢ (about ₹3.4); Plivo call ₹0.38 | Plivo ₹200/month | 22+ incl. Hindi, Tamil | Indian company, tool calling, call transfer. One review lists ₹5.52/min standard and says speech/AI may be billed on top, so budget ₹4–6/min all-in |
| **B. Plivo straight to our server** | Plivo's own speech recognition, one turn at a time (`/assistant/voice/plivo/*`) | call ₹0.38 + recognition ₹1.70 per 15 s heard (about ₹3–4/min of caller speech) | ₹200/month | English and Hindi most reliable; others depend on Plivo's voices for your account | No platform fee, slower back-and-forth (caller waits for each reply) |
| C. Exotel AgentStream + Sarvam speech | Exotel streams call audio to a voice server we would host; Sarvam speech-to-text ₹0.49/min, voice ₹2–3 per 1,000 characters | lowest at scale | Exotel plans from ₹9,999 (5 months) | best Indian-language quality (Sarvam) | Needs a VPS (not cPanel), Exotel KYC; AgentStream price only on request |
| D. Ringg AI | hosted, bundled | ₹6/min bundled | ₹499/month | Indian languages | simplest bundle, least control |

Example: 1,000 call minutes a month ≈ ₹4,000–6,000 on option A plus ₹200 for the number (plus GST).

Sources: [Plivo India voice pricing](https://www.plivo.com/voice/pricing/in/), [Sarvam API pricing](https://www.sarvam.ai/api-pricing),
[Bolna](https://www.bolna.ai/), [Exotel plans (Convo360)](https://convo360.ai/blog/exotel-pricing-india-ai-voice-calls/),
[India voice agent price comparison (Trikon)](https://www.trikon.tech/blog/ai-voice-agent-pricing-comparison-india).
Prices change; confirm on each provider's page before signing up.

Rules to keep in mind (confirm with the provider): inbound support calls on a normal number are fine;
outbound promotional AI calls need TRAI DLT registration and the 140-series; announce at the start of the
call that it may be recorded if recording is on.

## Setup, option A (hosted agent: Bolna, Vapi or Retell)

1. Admin settings (super admin), `PUT /api/admin/assistant/settings`:
   ```json
   {"channels":{"voice":true},"voice":{"provider":"hosted","tool_secret":"<long random secret, 24+ chars>",
    "transfer_number":"+91XXXXXXXXXX","language":"en-IN"}}
   ```
2. In the provider's agent, add one custom tool/function, called for **every** caller sentence:
   - `POST https://api.fyndmytrip.com/api/assistant/voice/turn`
   - header `Authorization: Bearer <tool secret>` (or `X-Assistant-Signature: sha256=<HMAC-SHA256 of the body>`)
   - for a partner's own number also `X-Storefront-Host: partner-domain.com`
   - body `{"call_id":"{{call_id}}","caller":"{{from_number}}","text":"{{user_said}}","language":"hi"}`
   - answer `{"data":{"reply":"…","transfer":false,"transfer_to":null,"language":"hi","locale":"hi-IN"}}`
3. Agent prompt: "Say exactly the `reply` from the tool, in `locale`. If `transfer` is true, transfer the
   call to `transfer_to`. Never ask for card numbers, OTPs or passwords." Optional greeting from
   `POST /api/assistant/voice/greeting`.
4. Test on demo (`api-demo.fyndmytrip.com`) with the provider's test call before buying a number.

## Setup, option B (Plivo number straight to our server)

1. Settings: `{"channels":{"voice":true},"voice":{"provider":"plivo","plivo_auth_token":"<Plivo Auth Token>","transfer_number":"+91…","language":"en-IN"}}`
2. Plivo console → Voice → Applications → new XML application:
   - Answer URL `https://api.fyndmytrip.com/api/assistant/voice/plivo/answer` (POST)
   - partner number: add `?site=partner-domain.com`
3. Link the number to the application. Every request is checked with Plivo's `X-Plivo-Signature-V3`.

## What a call can and cannot do

Can: booking status (after the caller says the booking's email or mobile, or "the number I'm calling from"
when it matches the booking), visa fees and processing time, FAQ answers, take a request for the team and
transfer the call. Cannot: take payments or card details, cancel, refund, change bookings.
