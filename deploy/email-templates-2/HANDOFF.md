# email-templates-2: every FyndMyTrip email in one branded layout (with the 31 Dec changes)

Asked by Saravanan, 31 Dec 2026:
1. Visa, holiday, OTP, password and every other email: proper layout, font and sizes, signature, logo, social icons, right on phone, desktop and in mail apps.
2. Then: "No IP address in Signature. Don't show mobile num in signature, instead show them a proper CTA to websites in new tab to access the contact to AI chat. Also Header & Footer or ticket, email or wherever used need a same logo with TM."

This replaces email-templates-1. The script installs over a server with or without email-templates-1.

Code: branch `claude/project-thread-x8ot5l` (draft PR 95, base `claude/project-thread-4gu75v`).
Package: `email2.tgz` (this folder), built from `deploy/email-templates-2/` in the repo.
No database change. The script sends no email.

## What changed since email-templates-1

- **The "IP address" in the signature:** the first screenshots were taken on the test machine, so the website line read `127.0.0.1:8020`. Real emails show `fyndmytrip.com` (or the partner's own domain), and the new screenshots show that too. No email shows an IP address.
- **No phone number in the signature or header.** The header says "Need help? Chat with us", and the signature has website and email only, plus a **"Chat with us or get help →"** button. Both open `https://<site>/contact-us?chat=1` in a new tab: the contact page with the AI assistant (Samira) window opened. The WhatsApp icon (if a WhatsApp number is saved) links to chat; it shows no number.
- **Body text:** the visa checklist and holiday details say "Chat with … on our website, or write to care@…" instead of the phone number. The built-in texts of the booking messages (confirmed, cancelled, failed, find my booking, partner welcome) now say "Need help? Chat with us on our website or email …". A message an admin has already edited and saved in Admin settings → Messages keeps its saved text.
- **Same logo with TM everywhere:** the email header and footer show the same FyndMyTrip wordmark with TM (`/logo-light.png`, on the navy panel, so it reads in dark mode too); a partner's own logo in both places on a partner's emails. Tickets, vouchers, policies and itineraries (PDF) already use the same wordmark with TM in their header; their footer strip now shows it too. The template storefront (`/store`) on FyndMyTrip's own hosts shows the wordmark with TM in its header and footer instead of a letter and text. The main website already uses the same files (`/logo.png`, `/logo-light.png`).
- `?chat=1` (or `#chat`) on any public page opens the assistant window: website (`fmt-assistant.js`) and storefront.

## Files

| Part | Files |
|---|---|
| API, replaced whole (checked against base0 = before email templates, or base1 = email-templates-1) | `resources/views/emails/layout.blade.php`, `app/Domains/Notifications/Services/EmailRenderer.php` |
| API, new (or the email-templates-1 copy replaced) | `app/Domains/Notifications/Services/BrandedMail.php`, `app/Console/Commands/EmailPreviews.php` |
| API, anchored edits | `edits-api-full.json` (40 edits, 17 files) on a server without email-templates-1, `edits-api-after1.json` (4 edits) on top of it; the script picks. Built-in senders → BrandedMail, `config/notification_templates.php` texts, `resources/views/pdf/partials/brand-footer.blade.php` |
| Site | `email/social/*.png` (new), `fmt-assistant.js` (2 anchored edits, `edits-site.json`; new `?v=` in `index.html`, `seo/shell.html`) |
| Storefront (`site/store`, if present) | `js/chrome.js` (`edits-store-chrome.json`), `css/polish.css` (`edits-store-polish.json`), `js/fmt-assistant.js` (`edits-store-assistant.json`). Each file is edited only if the server has it; on live and demo the storefront has no `js/fmt-assistant.js` of its own (the site's `/fmt-assistant.js` is the one), so that one is skipped. |

## Install (demo first, then live)

```bash
# upload email2.tgz to ~/deploy-uploads/ (cPanel File Manager), then in the cPanel terminal:
cd ~/deploy-uploads && mkdir -p email2 && tar xzf email2.tgz -C email2
bash email2/deploy-email2.sh demo check     # CHECK-OK (says whether email-templates-1 is there); stops on any unexpected file
bash email2/deploy-email2.sh demo backup    # ~/deploy-backups/email2-demo: api.tgz, site.tgz, db.sql.gz
bash email2/deploy-email2.sh demo apply     # renders every email with the real tenant (sends nothing), installs icons and site edits
bash email2/deploy-email2.sh demo verify    # VERIFY-OK
```
Live: the same four commands with `live`.

`check` prints where emails load the logo and icons from. If demo prints `https://fyndmytrip.com`, demo emails show the social icons only once the live site has the six PNGs.

Test after install: Visa page → a country → "Email me this checklist" to your own address; Forgot password; Login with OTP; a holiday package → "Download itinerary"; open `https://<site>/contact-us?chat=1` (the chat window opens).

## Rollback

```bash
cd ~/<demo.fyndmytrip.com|fyndmytrip.com>/api && tar xzf ~/deploy-backups/email2-<env>/api.tgz && php artisan optimize:clear && php artisan view:clear
#   on a server that had no email-templates-1, also: rm -f app/Domains/Notifications/Services/BrandedMail.php app/Console/Commands/EmailPreviews.php
cd ~/<demo.fyndmytrip.com|fyndmytrip.com>/site && tar xzf ~/deploy-backups/email2-<env>/site.tgz
```
The icons in `site/email/social/` can stay.

## Checked

- Backend tests: 786 pass, including `tests/Feature/BrandedEmailsTest.php` (no phone number shown, chat button opening in a new tab, the same logo in header and footer, code box, visa layout, partner never shows FyndMyTrip's address or links).
- 31 Dec, after the first demo check stopped on `store/js/fmt-assistant.js` (not on the server): storefront edits are now per file and skip a file the server doesn't have. Rehearsed again on a copy with email-templates-1 and no `store/js/fmt-assistant.js`: check, backup, apply, verify OK.
- Rehearsal on copies of both possible servers (before email templates, and with email-templates-1): check, backup, apply, verify OK (only the website URL checks could not be reached from the test machine). In both, the installed files are identical to the branch. The `fmt-assistant.js` edits also fit the older assistant-3 copy.
- GitHub workflow "Email previews": 51 emails × desktop, phone, phone dark mode, 0 problems.

## Screenshots and previews

- `screenshots/`: visa checklist, holiday details, sign-in code, password reset, booking confirmed and a sample partner brand, each on desktop, phone and phone dark mode.
- `previews/`: every email as an HTML file (open `index.html`). Social links in the samples are placeholders (real ones: Admin settings → Platform settings → Social links); the "partner" samples use a made-up brand.
