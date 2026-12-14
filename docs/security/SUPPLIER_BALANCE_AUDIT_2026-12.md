# Keeping supplier top-up money safe (December 2026)

FyndMyTrip keeps prepaid balances with Akbar, TBO, TripJack and other suppliers.
Every hold or ticket we ask a supplier for spends from that balance. This review
asked one question: **can anyone make us spend supplier money without paying us
the right amount first?** We assumed the attacker has read our website and app
code and can send any request they like.

## What we tried, and what happens now

| # | What someone could try | Before | Now |
|---|---|---|---|
| 1 | Book a fare they never searched, or make up a fare code | The supplier was asked anyway | Refused. A fare can only be booked if our own search showed it in the last 6 hours |
| 2 | Book a fare from a supplier that is switched off, or not connected | Sometimes reached the supplier | Refused |
| 3 | Search one date, then book another date (or more travellers / nights) at the old price | Booked at the cheaper searched price | Refused. Dates and traveller counts must match the search |
| 4 | Change the airline, flight or hotel details sent from the browser | Shown on the ticket as sent | Ignored. Details come from the supplier's own data |
| 5 | Supplier quietly charges more at hold time than we priced | We could absorb the difference | The hold is released straight away and the traveller is asked to search again. Nothing is charged |
| 6 | Get the auto-ticketing robot to ticket an unpaid or part-paid booking | Robot only checked "some payment exists" | Robot now tickets only when the full amount has been received |
| 7 | Use test payment keys on the live site to "pay" for free | Possible if test keys were entered by mistake | Blocked. Live refuses test keys and records an alert |
| 8 | Hold hundreds of seats or rooms to drain the balance or block stock | No limit | Customers: 3 open holds, 10 an hour. Agents: 25 open, 120 an hour. Visitors: 6 an hour. Staff are not limited |
| 9a | Pick a bus "Last row" berth, which our seat map priced 15% below the supplier's fare | We paid the supplier more than the customer paid us | Last row is now priced the same as a Double Berth, never below the supplier's fare |
| 9 | Read supplier error messages or logins from screens or replies | Supplier errors were shown in full | Travellers and agents see a plain message; details go to staff logs only. Saved logins never leave the server |

Already safe before this review (checked again): wallet balances use row locks
so two requests cannot spend the same money twice; payments are confirmed with
the gateway itself, not with what the browser says; one booking cannot be paid
or ticketed twice at the same time; partners and customers cannot see or touch
each other's bookings; refunds and manual ticketing are staff-only.

## Testing

- 15 new automatic attack tests (one per row above, plus variations) all pass.
- The full test suite passes: 437 tests.
- Website and app booking screens were checked: they already send the searched
  fare, dates and travellers, so normal customers see no change.

## Still to do (needs supplier documents)

- When the TBO and Akbar API documents arrive, check whether a low-cost-airline
  fare can change at ticket time and add the same "price rose, release it" rule there.
- On the server, `php artisan security:check` now also warns about test payment
  keys, demo suppliers left switched on, and a cache setting that would weaken
  the double-booking lock.

New optional settings (defaults are already sensible): `HOLD_LIMIT_CUSTOMER_OPEN`,
`HOLD_LIMIT_CUSTOMER_HOUR`, `HOLD_LIMIT_BUSINESS_OPEN`, `HOLD_LIMIT_BUSINESS_HOUR`,
`HOLD_LIMIT_GUEST_HOUR`.
