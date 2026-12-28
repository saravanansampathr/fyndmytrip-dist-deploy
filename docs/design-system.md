# FyndMyTrip design system (portal, storefront, emails)

One set of rules for every screen a traveller, agent or partner sees, built so
each white-label partner keeps its own colours, logo and name.

## Where it lives

| Surface | Source | How it is applied |
|---|---|---|
| Portal (demo.fyndmytrip.com, B2B, admin) | `tools/ota-ui/ota_ui.css`, `ota_ui.src.js`, `patch_ota_ui.py` | Spliced into the compiled bundle by `bash tools/build_portal.sh` (never edit `frontend/assets` by hand) |
| White-label storefront (54 templates) | `storefront/css/storefront.css`, `storefront/js/recent.js`, `storefront/js/ui.js` (`applyTheme`) | Plain ES modules, no build step |
| Emails | `backend/resources/views/emails/layout.blade.php`, `EmailRenderer.php` | Applied on send to the admin-edited plain text |

## Approved templates (Dec 2026)

The 12 approved designs (D01-D12) are a family of 24 templates on top of these tokens:
4 for FyndMyTrip itself and 20 for white-label partners. See `tools/approved-ui/README.md`
for the rules and the design-to-screen table.

## Tokens

All colours derive from the tenant's brand variables, so a partner theme
(Admin → White-label → Theme) changes everything at once.

| Token | Portal value | Use |
|---|---|---|
| `--ota-primary` | `--color-brand-teal` | Active tabs, highlights |
| `--ota-primary-strong` | brand teal-dark, darkened for contrast | Text links and buttons on white (≥ 4.5:1) |
| `--ota-ink` | `--color-brand-navy` | Headings, prices, sort tab underline |
| `--ota-accent` | `--color-brand-gold` | Best-price ribbons, badges |
| `--ota-text` / `-2` / `-3` | `#0f172a` / `#475569` / `#64748b` | Body, secondary, muted (all ≥ 4.5:1 on white) |
| `--ota-line`, `--ota-soft`, `--ota-canvas` | `#e2e8f0`, `#f8fafc`, `#f5f7fb` | Borders, chips, page background |
| `--ota-ok` / `--ota-warn` / `--ota-err` (+ `-bg`) | green / amber / red | Status chips: confirmed, pending, cancelled |
| `--ota-r-sm` / `--ota-r` / `--ota-r-lg` / `--ota-r-pill` | 8 / 12 / 16 / 999 px | Inputs, cards, hero cards, chips |
| `--ota-sh-1..3` | soft → strong | Resting card, hover card, drawers and dialogs |
| `--ota-s1..s7` | 4, 8, 12, 16, 24, 32, 48 px | Spacing scale |
| `--ota-font` | Inter (self-hosted variable font, latin) → system UI | All text; prices use tabular numbers |

The storefront uses the same roles under its template variables
(`--primary`, `--accent`, `--ink`, `--muted`, `--line`, `--surface`,
`--radius`), set per template by `applyTheme()`. Text on a coloured
background picks white or near-black by real WCAG contrast.

## Components

- **Service tabs** (`FmtServiceTabs`): icon row on top of every search card,
  9 services; a 5-column grid on phones.
- **Search card**: trip type pills, From/To with swap, date, travellers & class,
  one primary button. On phones, once results show, it folds into a summary
  bar with **Modify** (`FmtSearchSummary`).
- **Recent searches** (`FmtRecent`, storefront `recent.js`): last 6 per
  service, kept only in the visitor's browser; past dates move forward on re-run.
- **Date strip** (`FmtDateStrip`): ±3 days around the searched date with the
  cheapest fare on the selected day.
- **Sort tabs** (`FmtSortTabs`): Best, Cheapest (fare), Fastest (duration),
  Earliest (time).
- **Result card**: airline/operator, times with duration line, stops, fare
  per adult, fare-family chips, seats-left urgency, View + Book.
- **Booking stepper**: Passenger details → Seats & extras → Review & pay →
  Payment → Confirmation; phones show the current step's name.
- **Trust strip** (`FmtWhyBook`), **summary trust**, **consent line**.
- **Confirmation hero**: booking ID with copy, PNR, status, calendar,
  WhatsApp share, print, next steps, help.
- **App shell**: sidebar on desktop; below 1024 px a top bar with a menu
  button opens it as a drawer (Esc or tap outside closes it).

## Rules

1. **Colour**: never hard-code a brand hex in a component; use the tokens.
   Text must reach 4.5:1 (3:1 for 18 px+ bold). `e2e/ux/quality.js` fails a
   PR that adds a critical axe issue or more serious issues than
   `e2e/ux/axe-baseline.json` allows (currently zero).
2. **Brand name**: never type "FyndMyTrip" into visible text. The portal
   rewrites the compiled bundle's strings to `fmtBN()` (the tenant's name).
3. **Touch**: buttons ≥ 40 px and inputs ≥ 44 px tall on phones; inputs use
   16 px text so iOS does not zoom.
4. **Focus**: every interactive element shows a 2 px brand outline on keyboard focus.
5. **Motion**: respects `prefers-reduced-motion`.
6. **Money**: always through the currency formatter (`Zf().format` in the
   portal, `money()` in the storefront) so multi-currency keeps working.
   GST display follows the B2C/B2B rule (B2C: one Base Fare; B2B: fee + 18% GST breakup).
7. **Phones first**: no page may scroll sideways at 390 px (checked in CI).
8. **English only**, sentence case, plain words, no jargon in customer text.

## Premium layer (December 2026)

`tools/premium-ui/` (portal) runs last among the UI layers and gives every
screen the same finish:

- **Search box** (flights, hotels, buses, cabs, cruises, activities,
  insurance, and the same box on results pages): each field is a white tile
  with one small-caps caption and the value in big bold text; one large
  rounded Search button, centred on desktop and full width on phones. Any
  form whose submit button starts with "Search" or "Modify" gets this look,
  so a new service's form follows it without extra work. On results pages
  the box folds to a compact bar on desktop.
- **Dates**: every date field shows "21 Dec 2026" (with the weekday in the
  search box) instead of the browser's own format; the whole field opens the
  calendar.
- **Selects and inputs**: one height, 10 px radius, one chevron, one focus ring.
- **Sliders**: route, hotel and deal rows scroll sideways with snap and
  arrow buttons on desktop, swipe on phones.
- **Header**: visitors also see My trips and 24/7 support next to Log in.

The app (`mobile/`) uses the same ideas: gradient brand header
(`grad()` in `src/theme.ts`, built from the brand colour so partner apps
keep theirs), a search bar on Home, offer carousel with dots, photo holiday
cards, route cards, an active-tab pill and messages that appear at the top
so they never cover Pay or Continue.

## Search layer (December 2026)

`tools/search-ux` runs right after the premium layer in `tools/build_portal.sh`.

- **Trip type.** Bus has a One way / Round trip toggle (`FmtTripType`). In one way the
  return column shows "+ Add return" (`FmtAddReturn`); tapping it switches to round trip
  and opens the return calendar. Flights (search page and every home box) show the same
  "+ Add return" in one way. A round trip cannot be searched without a return date.
- **Calendar.** Every travel date inside a search box (and the holiday Travel from/to)
  opens our calendar: two months on desktop, a one-month bottom sheet on phones, chips
  (Today, Tomorrow, Day after, This weekend; for a return: Same day, Next day, +2 days,
  +1 week; for hotel check-out: 1/2/3 nights, 1 week), range shading, keyboard (arrows,
  Enter, Escape), past days disabled, `min`/`max` respected. Picking a start date opens
  the end date next and moves it if it would fall before the start. It sets the value
  like typing does, so React keeps the state. Birth, passport, checkout, admin and
  partner date fields keep the normal field.
- **Sticky service bar.** Once the service icons scroll under the header, a bar with the
  same icons stays under the sticky header (desktop and phone). Its links forward the
  click to the real tab, then go back to the search box.
- **Tiles.** A tile with two dates (or a date and "+ Add return") gets `.fsx-dates`: two
  captioned columns, short dates ("9 Dec ’26"). The Search button text is centred.

Tests: `e2e/search_ux_e2e.js` (also in `e2e/run.sh`).

## Emails

Every message in Admin settings → Messages is sent as branded HTML plus the
plain text. Admins keep writing plain text:

- `Label: value` lines become the details table.
- The first link becomes the button (`Book now: https://…` → **Book now**).
- The closing brand-name line moves into the header.
- Offers, abandoned-search and fare-alert emails get a signed one-click
  unsubscribe link (also turns off `users.marketing_consent`, logged in `consent_logs`).

Automations (scheduler, `php artisan schedule:run` every minute):

| Message | When | Who |
|---|---|---|
| Booking confirmed / cancelled / refund / failed | on the event | traveller (email, SMS, WhatsApp) |
| Trip reminder | 09:00 the day before travel | traveller |
| Payment pending | half-way through a held fare's hold time | signed-in customer or agent |
| Abandoned search | 2–26 h after a search with no booking, max one per 3 days | signed-in customers who agreed to offers |
| Promotion | `php artisan promotions:send --title= --text= --code= [--tenant=] [--dry-run]` | newsletter subscribers + customers who agreed to offers |
| Fare drop | every 6 h | customers with a fare alert |
