# Service pages: what the big OTAs do, and what we use

December 2026. Each service in the portal now has its own landing page, and the
hotel, bus and holiday pages have richer results and details. This note records
the patterns we studied in the market leaders for each service and which ones we
adopted. The layout, copy and artwork are our own; no competitor branding,
logos, photos or text are used.

Code: `tools/service-pages/` (portal layer, runs last in `tools/build_portal.sh`),
`tools/service-pages/make_art.py` (original SVG artwork), `storefront/js/ota.js`
and `storefront/css/polish.css` (white-label storefront), `HolidayPackage::coverImageUrl`
(API artwork fallback). Test: `e2e/service_pages_e2e.js`.

## Every service

| Pattern seen across the leaders | Our version |
| --- | --- |
| One menu of services. Logged-in headers carry the account, not a second row of services | Header service links hide on any page that shows the big service tabs (home, all 9 service pages), for guests, customers, agents and partners. Account, bookings and dashboards keep the header menu. Storefront templates do the same (rail templates keep their side menu instead). |
| Each service has its own hero, headline and selling points | Per-service headline, lead, 3 selling-point chips and original artwork; accent colour per service on top of the brand theme. |
| Below the search: popular routes/destinations, how it works, why book, FAQ | Data-driven sections per service (tiles, chips, feature cards, steps, comparison table, FAQ). They make way for results after a search and sit after the list on Holidays and Visa. |
| Checkout progress shown as "Step 2 of 4" on phones | Phone stepper: step count, current step name, next step and a segmented bar. Desktop keeps numbered steps with names. |

## Per service

**Flights** (MakeMyTrip, Goibibo, EaseMyTrip, Cleartrip): popular routes with
one-tap search, special fares, nearby airports, fare calendar, seats/meals/baggage
at checkout, web check-in and refund status in My Trips. We show route tiles that
open our route pages, plus the features we really have (special fares, nearby
airports, date strip, add-ons, saved travellers, manage trip).

**Hotels** (MakeMyTrip, Goibibo, OYO, FabHotels, Booking.com): photo-led result
cards, location line, star rating, room type and meal plan, free cancellation
in green, "only N rooms left", per-night and total price, taxes stated. Landing:
top destinations, why book, FAQ. All adopted. We do not show review
scores until we have real reviews for hotels.

**Bus** (redBus, AbhiBus, Paytm Bus): big departure/arrival times with duration
between, boarding and dropping point names, bus type line (brand, A/C, sleeper),
seats left (red when few), "starts from" for sleepers, seat layout inline,
ladies seats, cancellation terms up front, popular routes, bus-type guide. All
adopted. Live tracking and operator ratings are not shown because our suppliers
do not send them yet.

**Holidays** (MakeMyTrip, Thomas Cook, SOTC, Yatra): large photo hero with title
and route, duration/destination/hotel facts, "included" icons (flights, stay,
meals, transfers, sightseeing), day-wise itinerary, inclusions/exclusions,
price per person in a sticky card, explore by destination and theme. All
adopted; destination tiles fill the package search and theme chips open the list filtered by that theme.

**Cabs** (Savaari, MakeMyTrip cabs, Ola Outstation): trip types (airport, one-way,
round trip, hourly), car guide by seats, what the fare includes. Adopted.

**Cruises** (Cordelia, cruise sections of OTAs): cabin guide, what the fare
includes, documents. Adopted.

**Activities** (Klook, Thrillophilia, GetYourGuide): category cards, instant
vouchers, weather policy. Adopted.

**Insurance** (Acko/Digit travel, OTA add-on pages): what is covered, domestic vs
international comparison, claim steps. Adopted.

**Visa** (Atlys, VFS-style OTA visa pages): popular countries, 4-step process,
document checklist, processing-time and fee FAQ. Adopted, with the visa list laid
out the way Atlys shows it (Saravanan's reference): country cards with an
estimated "by" date, entry/stay/validity and price per traveller; details with the
visa at a glance, an application timeline, the documents checklist and what is
included. We do not copy their money-back or guaranteed-by-date promises: dates
are labelled estimates and the FAQ says the embassy decides. Country tiles fill the
visa search.

**Grid or list**: hotel, holiday and visa results show a card grid by default with
a Grid/List switch, remembered per service on that device.

## Photos

Sample packages pointed at a random stock-photo service, which sometimes returns
nothing (the Goa photo on demo). The API now answers those links, and empty
covers, with our own artwork from `backend/public/img/destinations/`, and the
portal swaps any photo that fails to load for artwork of that place. Real photos
uploaded in Admin → Holiday packages are always shown as they are.
