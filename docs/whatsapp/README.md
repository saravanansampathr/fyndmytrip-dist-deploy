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
| Agents' inbox page (no build step) | `backend/public/wa/` (`index.html`, `wa.js`, `wa.css`) |
| Tests | `backend/tests/Feature/WhatsAppCrmTest.php` |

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
php artisan migrate --force                                  # 3 new tables
php artisan db:seed --class=RolePermissionSeeder --force     # "WhatsApp inbox" right
php artisan optimize:clear
php artisan whatsapp:templates check                         # all ✓
```

`public/.htaccess` on the server has cPanel's own PHP lines at the bottom:
add only the 3-line `wa.` rule from this repo's copy, don't replace the file.
The packaged script `deploy/whatsapp-1/deploy-wa1.sh` does all of this with a
backup first (`demo|live check|backup|apply|verify`).

The scheduler (`schedule:run` every minute) must run for reminders and the
daily template status check; booking messages and the chat work without it.

## Checking by hand

- `php artisan whatsapp:templates export --site=https://fyndmytrip.com` prints exactly what goes to Meta.
- Admin settings → Messages → log shows every WhatsApp message with its delivery state (sent, delivered, read, failed and why).
- `GET /api/whatsapp/webhook?hub.mode=subscribe&hub.verify_token=…&hub.challenge=1` answers `1`.
