# email-templates-1: every FyndMyTrip email in one branded layout

Asked by Saravanan, 31 Dec 2026: visa, holiday, OTP, password and every other email
need a proper layout with font and sizes, signature, logo and social icons, and must
read well on phone, desktop and in mail apps.

Code: branch `claude/project-thread-x8ot5l` (based on the audit line, `claude/project-thread-4gu75v`).
Package: `email1.tgz` (this folder), built from `deploy/email-templates-1/` in the repo.
No database change. The script sends no email.

## What changes

| Part | Files |
|---|---|
| Layout (replaced whole) | `resources/views/emails/layout.blade.php`, `app/Domains/Notifications/Services/EmailRenderer.php` |
| New | `app/Domains/Notifications/Services/BrandedMail.php` (sends a built-in email in the layout), `app/Console/Commands/EmailPreviews.php` (`php artisan email:previews <folder>`) |
| Anchored edits (38 in 15 files, `edits-email1.json`) | Visa checklist, holiday details and customise request, sign-up code, password reset, wallet and credit terms, offline payment, group bookings (flights, hotels), partner applications, KYC reminders, corporate trips, login change notice, scheduled reports, morning briefing |
| Site (new static files) | `email/social/{facebook,instagram,x,linkedin,youtube,whatsapp}.png` |

The 33 messages in Admin settings → Messages (booking confirmed, OTP, refunds, reminders,
offers, journeys...) keep their text; they get the new layout automatically.

### The layout

- Header: logo on the brand colour (white FyndMyTrip wordmark; a partner's own logo sits on a white panel), helpline on the right, pink line under it.
- Badge (for example "Visa checklist"), large heading, greeting.
- One-time codes (sign-in, sign-up, password reset) in a large code box.
- The plain text becomes: "Label: value" lines → details table; short lines ending in ":" → headings; "-" lines → bullet list; "+" lines → green ticks (holiday inclusions); the first link → button.
- Signature: "Warm regards, FyndMyTrip Visa desk" (Holiday desk, Accounts team... by email type), support email, phone, website.
- Footer: social icons, safety line, registered office, "© 2026 FyndMyTrip · a product of AFYND PRIVATE LIMITED", unsubscribe on offers.
- Phone: full width, bigger text, details table stacks, full-width button. Dark mode colours for Apple Mail and Outlook; Gmail's own dark mode keeps the navy header and white logo readable. Outlook desktop gets a proper rounded button (VML).
- Every email still carries a plain-text part with the same signature.

### Data it uses (no new settings)

- Social icons appear only for links saved in **Admin settings → Platform settings → Social links** (https links; WhatsApp from the WhatsApp number). Nothing is invented: with no links saved, no icons.
- Registered office from **Admin settings → Pages → Company details**. A white-label partner shows only its own address, never FyndMyTrip's.
- Logo and icon images load from `PLATFORM_SITE_URL` (else `FRONTEND_URL`). The script's `check` prints which one. On demo, if it prints `https://fyndmytrip.com`, the icons appear once the live site has the six PNGs (they are new, unused files, safe to copy there).

### Fixes from the 31 Dec screenshot

- "Hi Saravanna": the name came from what was typed in the visa form. Now a signed-in traveller is greeted by their account's first name, and a typed name is capitalised and initials/titles are skipped ("s. saravanan" → "Hi Saravanan,").
- The "Mail Delivery Subsystem" message under it: our code sends one copy only, to the address typed in the form, with no copy to anyone else. A bounce that lands in the same Gmail conversation is usually Gmail forwarding that message on to another address, which refused it. Its first lines (who refused and why) are needed to say more.

## Install (demo first, then live on Saravanan's yes)

```bash
# upload email1.tgz to ~/deploy-uploads/ (cPanel File Manager), then in the cPanel terminal:
cd ~/deploy-uploads && mkdir -p email1 && tar xzf email1.tgz -C email1
bash email1/deploy-email1.sh demo check     # CHECK-OK; stops if any file isn't the expected version
bash email1/deploy-email1.sh demo backup    # ~/deploy-backups/email1-demo: api.tgz, db.sql.gz
bash email1/deploy-email1.sh demo apply     # renders every email with the real tenant (sends nothing), then installs the icons
bash email1/deploy-email1.sh demo verify    # VERIFY-OK
```

Live: the same four commands with `live`, only after Saravanan says yes.

Test on demo after install: Visa page → a country → "Email me this checklist" to your own address; Forgot password; Login with OTP; holiday package → "Download itinerary".

## Rollback

```bash
cd ~/<demo.fyndmytrip.com|fyndmytrip.com>/api && tar xzf ~/deploy-backups/email1-<demo|live>/api.tgz \
  && rm -f app/Domains/Notifications/Services/BrandedMail.php app/Console/Commands/EmailPreviews.php \
  && php artisan optimize:clear && php artisan view:clear
```
The icons in `site/email/social/` can stay.

## Checked

- Backend tests: 780 pass, plus `tests/Feature/BrandedEmailsTest.php` (visa checklist layout and plain text, account-name greeting, reset and sign-up code box, every admin message in the layout, partner never shows FyndMyTrip's address or links).
- Rehearsal on a copy of the base code: check, backup, apply, verify all OK (only the website URL checks could not be reached from the test machine); edits applied give files identical to the branch, and they also apply on the single-name-passport branch's AuthController.
- GitHub workflow "Email previews": 51 emails × desktop, phone, phone dark mode, 0 problems (no sideways scrolling, every image loads, every email has the signature).

## Screenshots and previews

- `screenshots/`: visa checklist, holiday details, sign-in code, password reset, booking confirmed and a sample partner brand, each on desktop, phone and phone dark mode. (The website line in the signature reads 127.0.0.1:8020 in these because they were taken on the test server; real emails show fyndmytrip.com.)
- `previews/`: every email as an HTML file (open `index.html` in a browser). The social links in the samples are placeholders; the "partner" samples use a made-up brand to show how a white-label tenant looks.
