# WhatsApp automations for FyndMyTrip

## Recommendation

**Send from the portal through Meta's WhatsApp Cloud API directly, and add wacrm later as the team inbox if you want one.**

- **wacrm** (github.com/ArnasDon/wacrm) is MIT-licensed, so you may self-host, brand and change it freely. It is a shared WhatsApp inbox with contacts, broadcasts and no-code automations on the official Cloud API. It runs on Node.js 22 (Next.js 16) with a Supabase database, so it does not fit on the cPanel PHP hosting the portal uses. It needs a small Node server (or Hostinger Managed Node.js) and a free Supabase project.
- The portal already knows every booking, payment, refund, wallet and support event, so it is the right place to fire the automatic messages. wacrm's automations only see WhatsApp conversations, not bookings.
- Meta allows one webhook address per Meta App. While there is no wacrm, the portal receives delivery receipts and STOP replies itself. Once wacrm is installed, wacrm owns the webhook, the portal sends through wacrm's API (so every automatic message also shows in the inbox), and wacrm forwards receipts and replies back to the portal.
- Both ways are built and tested. Switching is a setting: Admin → Notification gateways → WhatsApp → provider **meta_cloud** (direct) or **wacrm**.
- White-label partners can keep using the FyndMyTrip number (messages carry their brand name) or connect their own WhatsApp number in the same screen.

## What you need to supply from Meta

1. **Meta Business portfolio** for AFYND PRIVATE LIMITED, with **business verification** done (incorporation certificate or GST certificate, and the business address and phone). Verification raises sending limits and lets the display name show.
2. **A phone number for WhatsApp**, for example a landline or a new mobile. It must not be in use on the normal WhatsApp app (or use Meta's coexistence option with the WhatsApp Business app).
3. **Display name "FyndMyTrip"**, which Meta approves (it must match the brand on fyndmytrip.com).
4. **A Meta App** (type Business) with the WhatsApp product added. From it: the **WhatsApp Business Account ID**, the **Phone number ID** and the **App secret**.
5. **A permanent access token**: Business Settings → System users → add an admin system user → assign the app and the WhatsApp account → generate a token with `whatsapp_business_messaging` and `whatsapp_business_management`.
6. **A payment method** on the WhatsApp account. Meta charges per template message; utility messages cost much less than marketing ones.
7. In the Meta App → WhatsApp → Configuration: callback URL `https://api.fyndmytrip.com/api/webhooks/whatsapp`, the verify token you typed in the portal, and subscribe to **messages**.

Then in the portal: Admin → Notification gateways → WhatsApp → **meta_cloud**, paste the five values, press **Test** (sends Meta's hello_world template to your phone). After that, submit the templates (below).

**Only if you also want the wacrm inbox:** a Supabase project (free tier is fine), a Node.js 22 host, and a subdomain such as `inbox.fyndmytrip.com`. In wacrm, create an API key with `messages:send` and `contacts:read`, and a webhook to `https://api.fyndmytrip.com/api/webhooks/wacrm` for `message.status_updated` and `message.received`.

## How the templates get to Meta

No typing in WhatsApp Manager. After WhatsApp is connected, staff run `php artisan whatsapp:templates submit` (or call the admin endpoint `POST /api/admin/whatsapp-templates/submit`). It creates all 24 templates in the WhatsApp account. Meta reviews them in minutes to 24 hours; `php artisan whatsapp:templates sync` reads back APPROVED / PENDING / REJECTED. Every template is checked against Meta's rules before it is sent (no variable at the start or end, examples for every value, no offer wording in utility templates, and so on).

Button links go to `https://api.fyndmytrip.com/api/wa/<signed code>`, which opens the right site: fyndmytrip.com, or the white-label partner's own domain. The codes are signed, so nobody can edit one to point somewhere else.

## What is sent, and when

| When | Template | Who gets it |
|---|---|---|
| Traveller signs up | fmt_account_welcome | the traveller |
| Partner applies / approved / not approved | fmt_agent_application_received / _approved / _rejected | the applicant |
| Held booking not paid after half the hold time | fmt_payment_pending | the booker |
| Paid, ticket still being issued | fmt_booking_received | the booker |
| Ticketed / confirmed | fmt_booking_confirmed | the booker |
| Paid but supplier failed | fmt_booking_failed | the booker (staff get the existing alert) |
| Cancelled | fmt_booking_cancelled | the booker |
| Day before travel | fmt_trip_reminder | the booker |
| Quote shared by an agent | fmt_quote_shared | the client |
| Refund started / refund done | fmt_refund_initiated / fmt_refund_completed | the booker |
| Any wallet credit or debit | fmt_wallet_credited / fmt_wallet_debited | the wallet owner (agents and customers) |
| Support request raised / staff reply / resolved | fmt_support_ticket_created / _reply / _resolved | whoever raised it |
| Offers (promotions:send --whatsapp) | fmt_promotion | only people who agreed to offers |
| Fare alert, wishlist price drop, abandoned search, review after the trip | fmt_fare_drop, fmt_wishlist_price_drop, fmt_abandoned_search, fmt_review_request | only people who agreed to offers |
| Sign-in code | fmt_login_otp | ready for the OTP sign-in (PR #42) once it is merged |

Rules that always apply:
- Nothing is sent until WhatsApp is connected. Every send is logged in notification_logs, with delivered and read times from Meta.
- Replying **STOP** turns off offers on WhatsApp (booking and payment updates still go). **STOP ALL** turns off everything. **START** turns them back on. Only a hash of the number is stored.
- Messages say **FyndMyTrip** (or the partner's brand), never the legal name.
- Admins can switch any message off, or point it to a different approved template, in Admin settings → Messages.

## The 24 templates
### Utility (account, booking, payment, refund, wallet, support updates)

**fmt_account_welcome**: Account created (traveller sign-up)

Header: *Your account is ready*

> Hi Priya, your FyndMyTrip account has been created with this mobile number.
> 
> Sign in any time to see your bookings, e-tickets, invoices and refunds in one place.
> 
> If you did not create this account, please write to us at care@fyndmytrip.com right away.

Button: "Open my account"

**fmt_agent_application_received**: Agent / partner application received

Header: *Application received*

> Hi Ravi, we have received the partner application for Sri Balaji Travels on FyndMyTrip.
> 
> Our team checks the business documents within 1 working day. You will get a message here as soon as the account is approved.

**fmt_agent_application_approved**: Agent / partner account approved

Header: *Partner account approved*

> Hi Ravi, the partner account for Sri Balaji Travels on FyndMyTrip is approved.
> 
> Sign in with ravi@sribalaji.in and the password you chose when you applied. You can now search, book and issue tickets for your customers.

Button: "Sign in"

**fmt_agent_application_rejected**: Agent / partner application not approved

Header: *Application update*

> Hi Ravi, we could not approve the partner application for Sri Balaji Travels on FyndMyTrip.
> 
> Reason: GST certificate is not readable
> 
> Please sign in and send the corrected details and documents, or apply again.

**fmt_payment_pending**: Payment pending on a held booking

Header: *Payment due for your booking*

> Hi Priya, your Flight booking FMT-FL-000123 for Chennai → Delhi is on hold.
> 
> Amount due: INR 6,240.00
> Pay before: 15 Dec 2026, 6:30 PM
> 
> After this time the hold is released and the fare may change.

Button: "Pay now"

**fmt_booking_received**: Payment received, ticket being issued

Header: *Payment received*

> Hi Priya, we have received INR 6,240.00 for your Flight booking FMT-FL-000123 (Chennai → Delhi).
> 
> Your ticket is being issued now. You will get the confirmation with the PNR / reference number here shortly.

**fmt_booking_confirmed**: Booking confirmed / ticket issued

Header: *Booking confirmed*

> Hi Priya, your Flight booking FMT-FL-000123 is confirmed.
> 
> Trip: Chennai → Delhi
> Travel date: 20 Dec 2026
> PNR / reference: AB12CD
> Amount paid: INR 6,240.00
> 
> Your e-ticket and invoice are in My Trips. Have a great trip!

Button: "View booking"

**fmt_booking_failed**: Booking could not be completed (money taken)

Header: *Booking not completed*

> Hi Priya, we could not complete your Flight booking FMT-FL-000123 (Chennai → Delhi).
> 
> The amount you paid is safe. Our team will either confirm the booking or refund you in full, and will update you here.
> 
> For help, call +91 44 4000 0000 and quote your booking ID.

**fmt_booking_cancelled**: Booking cancelled

Header: *Booking cancelled*

> Hi Priya, your Flight booking FMT-FL-000123 (Chennai → Delhi) has been cancelled.
> 
> Any refund due is processed as per the cancellation policy. We will message you when it is on its way.

**fmt_trip_reminder**: Trip reminder (day before travel)

Header: *Your trip is tomorrow*

> Hi Priya, a reminder that your Flight booking FMT-FL-000123 (Chennai → Delhi) is on 20 Dec 2026.
> 
> PNR / reference: AB12CD
> 
> Please carry a government photo ID. For flights, reach the airport 2 hours early (3 hours for international).

Button: "View booking"

**fmt_quote_shared**: Quotation shared with a client

Header: *Your travel quote*

> Hello Priya, here is the quote you asked for.
> 
> Trip: Kerala 5N/6D
> Quote: Q-000045
> Total: INR 54,000.00
> Valid until: 18 Dec 2026
> 
> View and accept it here: https://fyndmytrip.com/q/abc123
> 
> Prices are confirmed at the time of booking.

**fmt_refund_initiated**: Refund started

Header: *Refund started*

> Hi Priya, we have started the refund of INR 5,100.00 for booking FMT-FL-000123.
> 
> Wallet refunds show at once. Bank and card refunds usually take 5 to 7 working days after they are processed.

**fmt_refund_completed**: Refund completed

Header: *Refund processed*

> Hi Priya, the refund of INR 5,100.00 for booking FMT-FL-000123 has been processed.
> 
> Bank and card refunds can take 5 to 7 working days to show in your account.

**fmt_wallet_credited**: Wallet credited (top-up, refund, cashback)

Header: *Wallet credited*

> Hi Ravi, INR 25,000.00 has been added to your FyndMyTrip wallet (Wallet top-up).
> 
> Available balance: INR 41,250.00
> 
> If you do not recognise this, please contact support.

**fmt_wallet_debited**: Wallet debited (booking payment)

Header: *Wallet debited*

> Hi Ravi, INR 6,240.00 has been debited from your FyndMyTrip wallet (Booking FMT-FL-000123).
> 
> Available balance: INR 35,010.00
> 
> If you do not recognise this, please contact support.

**fmt_support_ticket_created**: Support request received

Header: *Request received*

> Hi Priya, we have received your request #1045 about Name correction.
> 
> Our support team will reply within 24 hours. You can follow it under Help & support in your account.

**fmt_support_ticket_reply**: New reply on a support request

Header: *New reply from support*

> Hi Priya, our team has replied to your request #1045 about Name correction.
> 
> Open Help & support in your account to read it and respond.

**fmt_support_ticket_resolved**: Support request resolved

Header: *Request resolved*

> Hi Priya, your request #1045 about Name correction has been marked as resolved.
> 
> If anything is still not right, reply on the request in Help & support and we will reopen it.

### Authentication (sign-in code)

**fmt_login_otp**: Sign-in / verification code (OTP)

> 482913 is your verification code. For your security, do not share this code. This code expires in 10 minutes.

### Marketing (only to people who agreed to offers)

**fmt_promotion**: Promotion / offer

Header: *A special offer for you*

> Hi Priya, FyndMyTrip has a new offer for you.
> 
> Up to 20% off domestic flights this weekend.
> 
> Use code FLY20 when you pay.
> 
> Reply STOP to stop offers on WhatsApp.

Button: "See offers"

**fmt_fare_drop**: Fare alert: price dropped

Header: *Price drop alert*

> Hi Priya, good news. The lowest fare for Chennai → Delhi on 20 Dec 2026 is now INR 4,980 (it was INR 5,640).
> 
> Fares change quickly.
> 
> Reply STOP to stop these alerts.

Button: "See fares"

**fmt_abandoned_search**: Abandoned search reminder

Header: *Still planning your trip?*

> Hi Priya, you were looking at flight options for Chennai → Delhi on 20 Dec 2026.
> 
> Seats and fares change quickly, so here is a quick way back to your search.
> 
> Reply STOP to stop these messages.

Button: "See fares"

**fmt_wishlist_price_drop**: Price drop on a wishlist item

Header: *Wishlist price drop*

> Hi Priya, Kerala 5N/6D from your wishlist is now INR 48,000 (it was INR 54,000).
> 
> Prices change often.
> 
> Reply STOP to stop these messages.

Button: "View it"

**fmt_review_request**: Review request after the trip

Header: *How was your trip?*

> Hi Priya, welcome back! We hope you enjoyed Hotel Sea View, Goa (booking FMT-HT-000210).
> 
> Please take a minute to rate it. Your review helps other travellers choose well.
> 
> Reply STOP to stop these messages.

Button: "Write a review"

