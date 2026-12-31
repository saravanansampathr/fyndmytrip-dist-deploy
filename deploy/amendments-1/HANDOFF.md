# amendments-1: the amendment desk (31 Dec 2026)

## What it does
- **Anyone who booked asks for a change** on a held, confirmed or ticketed booking:
  My Trips → *Request a change* (travellers and partners), *Changes & cancellations*
  menu → `/amendments`, guest *Find my booking* → *Ask for a change*, staff on the desk.
  Types: cancel (whole booking, some travellers, or some journeys), date change, name
  correction, add baggage, meal, seat, special help, add infant, void (staff only),
  no-show tax refund, full refund (DGCA), release a hold, something else.
- **Each request** gets a reference `AMD` + date + number, is assigned in turn to active
  staff with the booking.manage or booking.refund right, and goes to the supplier at once:
  - TripJack flights, cancel / void / full refund: TripJack's amendment API gives the
    charges; the quote goes to the customer by itself; on *Accept* it is submitted to TripJack.
  - Anything else: emailed to the supplier's amendment address (Amendment desk → Settings,
    `SUPPLIERCODE = email`, for example `TRIPJACK = …`), else raised by hand.
- **Follow-up** (`php artisan amendments:follow-up`, every 15 minutes in the schedule):
  polls TripJack, emails suppliers who have not answered every 2 hours, escalates after
  6 hours (assigned person + escalation emails), flags expired quotes, assigns new requests.
- **Customer decides**: the quote shows airline charges, our fee + GST, and what they pay or
  get back. Nothing changes and nothing is charged before *Accept*.
- **Staff complete it** (`/amendment-desk` → Complete): refunds through the existing refund
  paths (wallet or card/UPI; some travellers through the 30 Dec traveller-cancellation record),
  charges from the wallet that paid for the booking, or marked collected / waived, new date,
  PNR and ticket numbers saved. Money approvals apply (kind *Complete an amendment*).
- **GST**: our fee gets a debit note (series `FDN`), refunds a credit note (`FCN`). GSTR-1
  lists debit notes in cdnr / cdnur with note type D. Fee is 0 until set in Settings.
- The 30 Dec *Traveller cancellations* page and Manage trip change requests keep working and
  now also show on the desk.

## Owner's choices (31 Dec)
Defaults kept: everyone can ask; TripJack quotes and submits by itself; bookers may release
holds and ask for changes before paying; fee 0 (18% GST on top once set); chase every 2 h,
escalate after 6 h. Supplier amendment emails: the owner adds them in Settings.

## Install (demo first, then live on the owner's yes)
```
# upload amendments1.tgz to ~/deploy-uploads/
cd ~/deploy-uploads && mkdir -p amendments1 && tar xzf amendments1.tgz -C amendments1
bash amendments1/deploy-amendments1.sh demo check     # must end CHECK-OK
bash amendments1/deploy-amendments1.sh demo backup    # site, api, pages.json, database
bash amendments1/deploy-amendments1.sh demo apply     # must end APPLY-OK
bash amendments1/deploy-amendments1.sh demo verify    # must end VERIFY-OK
```
Same with `live`. Needs audit-5, credit-interest-1 and email-templates-2 already on the server.
`check` stops, changing nothing, if any file or bundle piece is not the expected one.

## Files
- `api/`: new files (copied as they are): `app/Domains/Amendments/**`, the two controllers,
  the follow-up command, `SupportsAmendments`, `TripJackFlightAmendments`, migration 000204.
- `edits-amendments1.json`: 33 anchored edits in 20 existing files (routes, money approvals,
  settings, tax and invoice, traveller cancellations, refunds, TripJack and mock adapters,
  orchestrator, notification texts, customer session list). Applied by `apply_edits.php`;
  other releases' changes in the same files stay.
- `site/patch_amendments.py` + `site/amendments.src.js`: screens added to the server's bundle,
  then `site/name_bundle.py` names it by content. `site/fmt-manage-booking.js.new` replaces
  `.old` (guest page). robots.txt and seo/pages.json get `/amendments` and `/amendment-desk`.

## Rollback
See the top of `deploy-amendments1.sh`. Backups: `~/deploy-backups/amendments1-<env>/`.

## After install, on demo
1. Super admin: Amendment desk → Settings: add supplier emails, escalation emails, fees.
2. A demo flight booking with the mock airline: Request a change → Cancel → the quote appears
   at once (Rs 1,500 a traveller-journey) → Accept → desk → Complete → wallet refund.
3. A date change: email goes to the supplier address; record their answer; customer accepts;
   Complete with *wallet* → debit note FDN… if a fee is set.

## Not in this release
- App screens (Android / iOS) ride with the next app build; the app can use the same API
  (`/api/my-bookings/{id}/amendments`, `/api/amendments/...`).
- TripJack's add-on (SSR) and auto-reissue APIs: date changes and add-ons go by email for now.
- GST on supplier change charges is passed through as is; the CA should confirm the treatment
  of our fee (debit note) and of interest-like charges.

Source: branch `claude/project-thread-grff4a`, PR #96. Tests: `backend/tests/Feature/AmendmentDeskTest.php`.
