# Booking flow vs the big OTAs: traveller rules, round trips, gaps

December 2026. We walked every service end to end (search, list, details,
traveller details, payment, confirmation) and compared it with what the market
leaders do (MakeMyTrip, EaseMyTrip, Yatra, Cleartrip, Goibibo for flights and
hotels; redBus, AbhiBus for buses; Atlys for visas; the big insurers'
travel plans). Layout, copy and artwork stay our own.

Code: `backend/app/Support/TravellerRules.php` (one set of rules for every
service), `tools/pax-rules/` (portal layer), `storefront/js/pax.js`,
`mobile/src/paxRules.ts`. Tests: `backend/tests/Feature/TravellerRulesTest.php`,
`e2e/ui_booking_e2e.js`, `e2e/storefront_e2e.js`.

## Traveller rules (fixed in this change)

| Rule the big portals apply | Before | Now |
| --- | --- | --- |
| Date of birth can never be today or a future date | Any date allowed, picker opened on future years | Picker stops at yesterday and at 1900; the API refuses today/future (`before_or_equal:today` + age checks) |
| Flights: adult 12+, child 2-11 on the travel date | Type was not checked against DOB | Checked on the first travel date; picker only offers dates in the allowed window |
| Flights: infant under 2 for the whole journey | Not checked | Checked on the last travel date (return or last leg), so a baby who turns 2 before the return books as a child |
| Child and infant need a DOB | Optional | Required on portal, storefront, app and API |
| International flight: passport number, DOB and expiry are mandatory | Expiry optional | Required for every passenger |
| Passport valid 6 months after travel | Checked against the outbound date only | 6 months after the LAST travel date: return date for round trips, last leg for multi-city |
| Visa: passport valid 6 months after travel | Not checked | Expiry required, at least travel date + 6 months; issue date not in the future |
| Overseas insurance: passport details | Name only | Outside India: DOB, passport number and expiry (trip end + 6 months) required; within India unchanged |
| Holidays: child 2-11, infant under 2 | Occupancy not checked | DOB asked for each child and infant and checked against the travel date |
| Passport issue date | Any date | Not in the future, not before the DOB, before the expiry |
| Title per passenger type | Child rows started as "Mr" | Child and infant rows start as "Master" (Miss selectable) |

Every rule shows inline under the field before the traveller presses
Continue (red message, plus a hint line with the allowed range), and the API
enforces the same numbers so a white-label or API customer cannot bypass them.

## Adult, child, infant per service

| Service | What the leaders show | Ours |
| --- | --- | --- |
| Flights | Adults 12+, Children 2-11, Infants under 2, max 9 seats, infants ≤ adults | Same, with age bands under each counter |
| Hotels | Rooms, adults per room, children with age of each child (0-17) | Same; child age can now be 0 |
| Holidays | Adults, child with bed, child without bed, infant | Same; DOB per child/infant |
| Bus | Seats only (no age types) | Same |
| Trains/cabs | Passenger count | Same |
| Insurance | Travellers with DOB (age drives premium) | Travellers with DOB; passport too when overseas |
| Visa | Applicants with passport details | Same, with 6-month check |
| Activities/cruise | Adults, children | Same |

## Round trip and multi-city listing

| Flow | Leaders | Ours | Status |
| --- | --- | --- | --- |
| Bus one way | List with filters, seat map, boarding/dropping points | Same (PR #34) | Done |
| Bus round trip | Onward and return tabs; pick both, pay once | Return date on search, onward/return tabs, return listing, "Book return bus" after the onward ticket | Added here. Pays as two tickets |
| Flight round trip (domestic) | Side-by-side onward/return lists with a combined price bar | Leg 1 of 2, then leg 2, one checkout | Gap (layout) |
| Flight round trip (international) | Combined fares listed as one card | Combined per leg, one checkout | Gap (combined fares need supplier support) |
| Flight multi-city | Up to 5-6 legs, leg by leg, one checkout | Up to 6 legs, leg by leg, one checkout | Matches |

## Remaining gaps (not in this change)

1. **Domestic flight round trip side-by-side list.** Today it is two steps
   (leg 1, then leg 2) with one checkout. The leaders show both lists at once
   with a sticky total. Portal-only change, medium size.
2. **Bus round trip in one payment.** The return bus is booked as a second
   ticket after the first. A single cart for both legs needs one hold covering
   two supplier bookings.
3. **Storefront and mobile flights: children and infants.** The white-label
   storefront and the app book adults only for flights; the portal has all
   three types. The rules are in place on both, the counters are not.
4. **Passport upload and OCR**, and **Stripe multi-currency with a separate
   markup for international cards**: handled in their own pieces of work. The
   passport fields used here (`document_number`, `passport_issue_date`,
   `passport_expiry_date`, `passport_country`) are the ones the upload flow fills.
5. **Insurance plan detail page.** The plan card lists cover headlines; the
   leaders open a full benefits table with sum insured per cover.

Service landing and detail pages for visa, hotels, holidays and insurance were
done in PR #34 (`docs/service-pages.md`).
