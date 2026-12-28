# WhatsApp CRM and automation (wa.fyndmytrip.com)

Customers chat with FyndMyTrip (or a white-label partner) on WhatsApp, get a
message at every stage of a booking, and agents answer in one inbox at
`https://wa.fyndmytrip.com`. It uses Meta's **WhatsApp Cloud API directly**
(no reseller such as Gupshup or Bird in between), so there is no per-message
markup beyond Meta's own charges.

## What it does

| Part | Where in the code |
|---|---|
| Business numbers (one per tenant that wants its own) | Notification gateway rows: channel `whatsapp`, provider `meta_cloud` (`config/notification_gateways.php`) |
| Meta API calls (send, templates, media, read ticks) | `app/Domains/WhatsApp/Services/MetaCloudClient.php` |
| Webhook (customer messages, delivery ticks), signature check | `app/Http/Controllers/Api/WhatsAppWebhookController.php`, `InboundHandler.php` |
| Auto-reply menu (my bookings, refund status, new trip, change/cancel, agent) | `app/Domains/WhatsApp/Services/WhatsAppBot.php` |
| Chats and messages | tables `whatsapp_conversations`, `whatsapp_messages` (migration `2024_02_01_000178`) |
| Templates (the 25 messages Meta approves) | `config/whatsapp_templates.php`, `TemplateCatalogue.php`, `TemplateManager.php` |
| Stage messages (payment, change, refund started, visa steps, enquiries) | `app/Domains/WhatsApp/Services/StageMessages.php`, `BookingLifecycle.php` |
| Agents' inbox API | `WhatsAppInboxController.php`, `WhatsAppTemplateController.php` (routes under `/api/whatsapp`) |
| Agents' inbox page (no build step) | `backend/public/wa/` (`index.html`, `wa.js` chats and templates, `wa-crm.js` broadcasts, teams and number, `wa.css`) |
| Connect a number with Meta's Embedded Signup (also one that stays on the WhatsApp Business app) | `NumberConnector.php`, `WhatsAppConnectController.php`, table `whatsapp_connections` |
| WhatsApp Business app history, contacts and phone replies (coexistence webhooks) | `AppSyncHandler.php`, table `whatsapp_contacts`, `whatsapp_messages.origin` |
| Who a chat is with: traveller (pax) or agent, and their whole history | `ContactLinker.php`, `ContactTimeline.php` |
| Teams and turn-by-turn assignment | `TeamRouter.php`, `WhatsAppTeamController.php`, tables `whatsapp_teams`, `whatsapp_team_members` |
| Broadcasts of approved offer templates | `Broadcasts.php`, `WhatsAppBroadcastController.php`, `php artisan whatsapp:broadcasts` (every minute) |
| Ticket PDF in the chat ("Get my ticket here", inbox button) | `WhatsAppBot::sendTicket`, `Conversations::sendDocument`, `BookingTicketPdf` |
| Second-part tables | migration `2024_02_01_000179` |
| Tests | `backend/tests/Feature/WhatsAppCrmTest.php`, `WhatsAppCrmConnectTest.php` (shared set-up in `WhatsAppTestCase.php`) |

### Every stage and its message

| Stage | Message (template) | Sent when |
|---|---|---|
| Search and enquiry | `enquiry_received` | holiday, visa or custom-quote enquiry with a mobile number |
| | `quote_shared` | an agent shares a quotation |
| | `abandoned_search`, `fare_drop` | marketing: only to people who opted in on WhatsApp |
| Booking and payment | `payment_pending` | booking held, not paid (every 5 minutes job) |
| | `payment_received` | payment succeeded but ticket not issued in the same request |
| | `payment_failed` | a payment attempt on a held booking fails |
| | `booking_confirmed` | ticketed (holidays and visas: confirmed) |
| | `insurance_policy_issued` | WhatsApp version of `booking_confirmed` for insurance |
| | `booking_failed` | paid but the supplier refused |
| Before the trip | `web_checkin_reminder` | WhatsApp version of the day-before reminder for flights |
| | `trip_reminder` | day before travel (other services) |
| Changes | `booking_change_requested` | staff: "Send a booking update" in the inbox |
| | `booking_changed` | a reschedule or reissue is saved |
| Cancellation and refund | `booking_cancelled`, `refund_initiated`, `refund_completed` | booking status changes |
| Visa | `visa_documents_needed`, `visa_submitted`, `visa_approved`, `visa_rejected` | staff: "Send a booking update" in the inbox |
| After the trip | `review_request`, `promotion` | marketing: opted-in only |
| Sign-in | `login_otp` | one-time sign-in code (authentication template) |
| Chat | `agent_followup` | an agent writes after the 24-hour window closed |

Inside 24 hours of the customer's last message, the bot and agents write
freely; after that only an approved template can start the chat again
(Meta's rule).

Customers reply **STOP** to stop offers (booking messages still come) and
**START** to get offers again.

## Files, saved replies, settings (Dec 26)

Modelled on what airlines, OTAs and bus companies send (picture offers, link
buttons, PDFs to download, wallet updates):

- **Ticket PDF after the booking** (`DocumentMessages`): right after
  `booking_confirmed`, `insurance_policy_issued` or `booking_changed` goes
  out on Meta, the booking's PDF follows. Inside the 24-hour window it is a
  plain document message; after it, the approved `document_ready` template
  with the PDF as its header. Switch it off in Automations (`document_ready`).
- **Wallet credits** (`wallet_credited`): WalletNotificationService sends it
  for every credit (refund, top-up, cashback) to the wallet owner's phone.
- **Brochure offers** (`offer_brochure`): a broadcast with a PDF on top,
  uploaded in the Broadcasts tab (`POST /api/whatsapp/broadcasts/brochure`,
  PDF only, checked by UploadGuard, stored under `storage/wa-brochures`).
- **Pictures and PDFs from a chat**: the paperclip in the composer
  (`POST /api/whatsapp/conversations/{id}/attachments`, JPG/PNG up to 5 MB,
  PDF up to 10 MB, only inside the 24-hour window). Pictures show inline.
- **Saved replies**: the lightning button in the composer; managers edit them
  in Settings (`GET/PUT /api/whatsapp/quick-replies`, settings group
  `whatsapp_quick_replies`, per business).
- **Settings tab** (managers): what Meta reports for the number (name review,
  quality, messaging limit, status), which keys are saved (never their
  values), the webhook address, the WhatsApp profile (photo, about,
  description, address, email, websites, category: written to Meta's
  `whatsapp_business_profile`), the Call us number (settings group
  `whatsapp_settings`, overrides `WHATSAPP_CALL_NUMBER`) and the blue tick
  checklist.

Templates with a PDF header need a sample for approval:
`public/wa/sample-ticket.pdf` (`WHATSAPP_DOCUMENT_EXAMPLE`).

## Security

- Every webhook POST must carry `X-Hub-Signature-256` matching the number's
  Meta **app secret**; otherwise 403 and nothing is stored.
- The verify token is checked with a constant-time compare (at least 16 characters).
- Keys are stored encrypted in the database (Notification gateways), never in code or `.env.example`.
- The bot only shows a booking to the WhatsApp number that is the booking's
  contact mobile (WhatsApp proves the sender owns that number), and answers
  "not found" the same way for other people's bookings and made-up codes.
  It never changes, cancels or refunds a booking; those go to an agent.
- A partner's own number only answers for the partner's own bookings, and a
  partner's team only sees chats on its own number.
- Customer text is stored as plain text and shown with `textContent`
  (never as HTML). Database searches use bound parameters.
- Rate limits: webhook 1200/min, replies 60/min per agent, bot 6 replies a
  minute per chat (stops loops with other bots).
- Customer files (visa documents) are streamed from Meta when an agent opens
  them, never stored on the server, and only image, PDF, audio and MP4 types.
- The inbox page has a strict Content-Security-Policy and keeps the sign-in
  token in session storage only (gone when the tab closes). Two-factor
  sign-in and the "I am not a robot" check work as on the back office.

## Connecting a number (Embedded Signup, Tech Provider)

FyndMyTrip's Meta app is a **Tech Provider**, so a business connects its
number from the inbox (Number tab → *Connect WhatsApp*) without copying keys:

1. Meta's window opens (Facebook JS SDK, `FB.login` with the app's Facebook
   Login for Business configuration `META_ES_CONFIG_ID`, Embedded Signup `v5`).
   The business picks its WhatsApp account and number. A number that is on the
   **WhatsApp Business app** can stay on it ("coexistence").
2. The page gets a one-time code (30 seconds) and the account/number ids and
   posts them to `POST /api/whatsapp/connect`.
3. The server swaps the code for the business's token (`oauth/access_token`
   with `META_APP_ID` + `WHATSAPP_APP_SECRET`), checks the number is in that
   account, subscribes our app to the account's webhooks, and saves the number
   as the business's Notification gateway (provider `meta_cloud`). The
   subscription sets this account's own webhook address
   (`override_callback_uri` = `WHATSAPP_WEBHOOK_URL`, or APP_URL +
   `/api/whatsapp/webhook`, checked by Meta with `WHATSAPP_VERIFY_TOKEN`), so
   the Meta app's callback URL, which other products on the same app may use,
   is not changed. The app must be subscribed to the fields `messages`,
   `history`, `smb_app_state_sync`, `smb_message_echoes` and `account_update`
   (App dashboard → WhatsApp → Configuration → Webhook fields).
4. For a number on the WhatsApp Business app it asks Meta once for the app's
   contacts and last 6 months of 1:1 chats (`/smb_app_data`, allowed once,
   within 24 hours). They arrive as `smb_app_state_sync` and `history`
   webhooks and are stored with `origin = history` and their original time.
   Messages typed later on the phone arrive as `smb_message_echoes`
   (`origin = phone`) and make the bot step back in that chat.

Meta's own limits for such a number: group chats are not copied; broadcast
lists, disappearing and view-once messages are switched off in the phone app;
WhatsApp for Windows is unlinked; 20 messages a second. Messages sent from the
phone app stay free; messages sent from the CRM are charged by Meta.

Server settings (`.env`, never in code): `META_APP_ID`, `META_ES_CONFIG_ID`,
`WHATSAPP_APP_SECRET`, `WHATSAPP_VERIFY_TOKEN`. Meta app: allowed domain and
OAuth redirect `https://wa.fyndmytrip.com`, webhook fields `messages`,
`history`, `smb_app_state_sync`, `smb_message_echoes`, `account_update`.

## Who a chat is with

Each chat is linked once (`ContactLinker`): an agent's login or agent
company's support number under this business → *agent* (bookings shown are
the agent company's); an existing traveller account with this number →
that account; otherwise a new traveller (pax) record like guest checkout
makes (no email, phone or password, so it never blocks their own sign-up;
when they sign up with the number the chat moves to the real account). The
inbox shows the contact's bookings, booking steps, enquiries, tickets and
hand-overs newest first.

## Broadcasts

Only approved MARKETING templates, only to chats that agreed to offers
(`marketing_opt_in_at`, set when the customer sends START or an agent ticks
"Agreed to get offers" after the customer asked) and never to anyone who sent
STOP. A manager saves a draft (shows how many people), then starts it with a
confirmation; `whatsapp:broadcasts` sends about 10 a second, each person once.

A draft can carry a send time and a repeat (`repeat` = `weekly` or `monthly`,
migration 000180). When a round of a regular offer has gone out,
`Broadcasts::scheduleNextRound` schedules the next round (`repeat_of_id` = the
first broadcast) for whoever matches the filters then, started by the same
manager. Cancelling the scheduled round ends the series; a template that Meta
no longer approves also ends it.

## One-time setup (owner)

1. **Meta**: in Meta Business Suite → WhatsApp Manager, note the number's
   *Phone number ID* and the *WhatsApp Business Account ID*. In Business
   settings → System users, create a system user, give it the WhatsApp
   account, and generate a permanent token with `whatsapp_business_messaging`
   and `whatsapp_business_management`. In the Meta app (developers.facebook.com)
   → App settings → Basic, copy the *App secret*.
2. **Back office** → Admin settings → Notification gateways → WhatsApp →
   provider **Meta WhatsApp Cloud API**: paste the five values (make up a
   long random verify token). Press *Test*: it shows the number's name.
3. **Webhook** in the Meta app → WhatsApp → Configuration:
   callback `https://wa.fyndmytrip.com/api/whatsapp/webhook`, verify token
   as above, subscribe to the `messages` field.
4. **Templates**: in the inbox → Templates → *Send for approval* (or
   `php artisan whatsapp:templates submit --gateway=ID --yes`). Meta answers
   within minutes to a day; *Check Meta's decisions* (also daily at 06:20).
5. **Inbox**: give agents the "WhatsApp inbox" right (Admin settings → Roles;
   staff and partner admins have it by default).

A white-label partner with its own number does steps 1 to 4 for its own
account (Partner settings → messaging → own provider).

## wa.fyndmytrip.com (cPanel)

Create the subdomain `wa.fyndmytrip.com` with its **document root set to the
API's `public` folder** (the same folder as `api.fyndmytrip.com`). Nothing is
copied: the same Laravel app answers, `/` shows the inbox
(`public/.htaccess` rule for `wa.*` hosts) and `/api/...` is the API. Then
issue the SSL certificate (cPanel → SSL/TLS Status → Run AutoSSL).

If the "I am not a robot" check is on, add `wa.fyndmytrip.com` to the
allowed hostnames of the captcha widget (Cloudflare Turnstile / Google
reCAPTCHA / hCaptcha dashboard).

## Deploy

```bash
cd backend
php artisan migrate --force                                  # whatsapp tables (000178, 000179)
php artisan db:seed --class=RolePermissionSeeder --force     # "WhatsApp inbox" right
php artisan optimize:clear
php artisan whatsapp:templates check                         # all ✓
```

`public/.htaccess` on the server has cPanel's own PHP lines at the bottom:
add only the 3-line `wa.` rule from this repo's copy, don't replace the file.
The packaged script `deploy/whatsapp-1/deploy-wa1.sh` does all of this with a
backup first (`demo|live check|backup|apply|verify`).

The scheduler (`schedule:run` every minute) must run for reminders, the
daily template status check and broadcasts; booking messages and the chat
work without it.

## Checking by hand

- `php artisan whatsapp:templates export --site=https://fyndmytrip.com` prints exactly what goes to Meta.
- Admin settings → Messages → log shows every WhatsApp message with its delivery state (sent, delivered, read, failed and why).
- `GET /api/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=…&hub.challenge=1` answers `1`.

## WhatsApp as a paid add-on per tenant (Dec 28)

- The platform super admin switches WhatsApp on for a tenant when creating it (tick "WhatsApp add-on",
  price per month) or later from the Tenants list (WhatsApp column). Kept in `tenants.config.addons.whatsapp`
  by `App\Domains\WhatsApp\Services\WhatsAppAddon`; API `PUT /api/tenants/{id}/whatsapp-addon`.
- Without it, the tenant's logins get a clear 403 (`addon_required`) on every `/api/whatsapp/...` address
  (`App\Http\Middleware\RequireWhatsAppAddon`), and their travellers' messages go from the platform number.
- With it, the tenant's admin links their own number in the inbox's Number tab (their own permanent key and
  PIN, their own Meta payment method). From then on their travellers' messages go from their number.
- Switching off pauses the tenant's number (not deleted); switching on again brings it back.
- Billing per tenant (Saravanan: "Need a option on both"): `billing` = `wallet` (taken from the tenant's wallet
  each month, ledger type `addon_fee`) or `invoice` (listed "To invoice" for us), switchable any time on the
  Tenants list. `php artisan whatsapp:addon-charges` runs daily at 06:40 (routes/console.php), one row per tenant
  per month in `whatsapp_addon_charges`, never charged twice; a low wallet stays "Due" and is tried again daily.
- Wallets are only charged while the platform switch `whatsapp_settings.addon_wallet_charging` is on (WhatsApp >
  Settings > "WhatsApp add-on fees", FyndMyTrip super admin only). It is off by default; on live it stays off
  until Saravanan says yes. The same card lists this month's fees and has "Mark invoiced".
- Portal layer: `tools/whatsapp-addon` (runs after `tools/tenant-list`). Demo package: `deploy/whatsapp-11/wa11.zip`.

## Monthly spend limit with Meta (Dec 28)

Meta bills each WhatsApp number per delivered message by category. Inbox → Settings →
"Monthly spend limit with Meta" shows this month's estimate for the chosen number and
lets its managers set a limit.

- **Estimate** (`app/Domains/WhatsApp/Services/WhatsAppSpend.php`): outgoing messages the
  CRM sent this calendar month (not failed, not typed on the phone app), by category:
  template → its Meta category (Templates tab answer, else `config/whatsapp_templates.php`),
  anything else → service (first 1,000 a month free). Times the rates in
  `whatsapp_settings.rates`, plus GST. Meta's invoice is the final figure.
- **Rates**: India INR list rates from 1 Oct 2026 are the defaults (marketing 0.8631,
  utility / authentication / service 0.1150, GST 18%). Meta changes rates only on
  1 Jan / 1 Apr / 1 Jul / 1 Oct; a FyndMyTrip super admin updates them in the same card.
- **Limit** (`whatsapp_spend_caps.gw_<gateway id>`, `PUT /api/whatsapp/settings/spend-cap`):
  0 means none. A partner manages its own number's limit; only platform staff see the
  platform number.
- **At the limit**: starting a broadcast is refused (also when the broadcast alone would
  go past what is left); a broadcast already sending stops and skips the rest with the
  reason; automatic offer messages (fare drop, unfinished search) are held. Booking
  updates, codes and replies always go.
- **Alerts**: the every-minute `whatsapp:broadcasts` run emails once a month at the alert
  level (80% unless changed) and once at the limit: platform number → Monitoring alert
  emails and super admins; partner number → the partner's admins.
- **Meta's own guard**: choose prepaid (UPI top-up) when adding the payment method in
  WhatsApp Manager and Meta itself stops sending at zero balance (failed status, error
  131042). That choice can't be changed later.

Tests: `tests/Feature/WhatsAppSpendTest.php`.

## Contacts, safe broadcasts and results (Dec 28)

- **Add contacts from a file** (Broadcasts tab): CSV with name, phone, type, consent, consent_source; up to 5,000 rows. Only consent = yes can get offers; STOP is never undone by a file; nobody is messaged. Added contacts stay out of the chat list until a message goes or comes (search finds them). Sample: `/wa/contacts-sample.csv`.
- **Other ways contacts arrive**: anyone who writes to the number, booking and enquiry contacts when a message goes to them, and the phone's address book when a number is connected with coexistence. Offers need consent: the website/app opt-in box, START in the chat, an agent ticking "Agreed to get offers", or the import.
- **Safety**: offers only to people who agreed and have not sent STOP; one offer per person every `whatsapp.broadcasts.min_days_between_offers` days (default 3); optional test batch, then Continue; a broadcast pauses itself when Meta's quality rating is not green or more than 20% of messages fail; Meta's 131050 ("turned off offers from businesses") marks the person opted out; quality or daily-limit changes email managers.
- **Results per broadcast**: sent, delivered, read, failed (with reasons), skipped, replied (within 3 days) and sent STOP. Meta does not report who blocked the number or marked a message as spam; those only lower the quality rating shown on the tab.
- Deploy package: `deploy/whatsapp-safety-1` (apply.sh checks every file's version first, backs up files and the database, runs one migration).
