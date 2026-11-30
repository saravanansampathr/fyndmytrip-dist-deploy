# Margins & commissions: audit and test run (30 Nov 2026)

Scope: margin (markup) and commission rules on every service (flight, hotel,
bus, cab, cruise, activity, insurance, holiday, visa), for every kind of user
(direct customer, agent, sub-agent, white-label, API partner), from search
to payment, cancellation and refund. Nothing was deployed.

## Result

| Area | Cases | Result |
| --- | ---: | --- |
| Every margin type (percentage, flat per booking, flat per passenger, flat per destination) × 9 services × 5 user types | 135 | all pass |
| Targeted and dated margin rules (airline/operator/hotel, supplier, account, user, user type, service, start/end dates, inactive, B2C only, another account, international only) × 9 services | 115 | all pass |
| Parent's margin is a ceiling for its sub-agent; partner's own markup never changes what we charge | 18 | all pass |
| Every commission type (percentage, fixed per booking, fixed per traveller) × 9 services × 4 partner types (none for direct customers, capped by margin, paid to the seller) | 108 | all pass |
| Commission targeting (account, airline, supplier, service, scope), maximum per booking, dates, sub-agent uses nearest agency rule | 80 | all pass |
| Commission taken back exactly once: traveller cancels, staff refunds to wallet, staff cancels then refunds by bank × 9 services | 27 | all pass |
| TDS 2% after the yearly threshold (reversed commission excluded), 20% without PAN, statement totals | 2 | all pass |
| **Automated matrix total** (`backend/tests/Feature/MarginCommissionMatrixTest.php`) | **485** | **all pass** |
| Full backend test suite | 230 tests | all pass |
| Browser run (`e2e/ui_margin_commission_e2e.js`): admin creates margin + commission rules on the screens (desktop and phone), deletes one, then every service is booked as every user type with those rules live (paid = quoted, 28 bookings), agent commission shows in the statement, admin cancels an agent booking and the commission is taken back | 27 checks (incl. the 127-check website booking run) | all pass |

Every matrix case checks that the price on the results page is the price
charged, the margin on the booking is exactly what the rule says, and the
commission credited is exactly what the commission rule says.

## Bugs found and fixed

1. **Commission was not taken back when staff cancelled or refunded a booking**
   (only when the traveller cancelled in My Trips). Now every cancel or
   refund takes it back from the partner's wallet once.
2. **Reversed commission still counted toward the yearly TDS threshold** and
   the commission statement. Now excluded; the statement shows a "Reversed"
   column and net totals.
3. **Visa list price had no margin**, so the traveller was charged more at
   checkout than the list showed. The list now shows the price with margin.
4. **Airline / operator / provider margin rules were ignored for cabs, cruises,
   activities and insurance.** Now applied.
5. **Bus seat map ignored operator and route margin rules**, so the charge was
   higher than the seat price shown. Fixed.
6. **Flight price per adult included the whole per-booking fee for each
   adult** (2 adults showed the fee twice). The fee is now split across the
   travellers.
7. **Staff could not refund a paid holiday or visa booking.** Now they can (it
   is cancelled first, then refunded).
8. **Rule dates came back one day early** (stored in IST, shown in UTC), so a
   rule entered "from 1 Dec" showed and re-saved as 30 Nov. Fixed for margin,
   commission and partners' own markup rules.
9. **Admin screens:**
   - Margin rules: the field labelled "Specific airline/hotel/operator" saved
     the *supplier* code, so those rules never matched. Now there are two
     clear fields (airlines / operators / hotels, and supplier), start and end
     dates, and the "Check a margin" box takes airline, supplier, passengers
     and international.
   - Commission rules (admin menu): could only pick type, service and rate.
     It now has account, airline / operator / hotel, supplier, domestic /
     international, maximum per booking, dates, history and Delete, and says
     that commission is taken back on cancel / refund.

## Worth knowing (by design, not changed)

- Commission percentage is of the selling price (fare plus margin), and never
  more than the booking's margin.
- On a round trip, a "flat per booking" margin applies to each leg.
- Infants count as passengers for "flat per passenger" rules.
- Bus seat map and visa list show the full per-booking flat fee on each seat /
  applicant; the charge is never more than shown.
- Insurance is always treated as domestic for the domestic / international
  filter.
- If TDS was already deducted on a commission that is later reversed, your CA
  needs to adjust it in the TDS return; the system does not file anything.
- Prices per adult can differ from the total by 1 paisa because of rounding.

## Screenshots

In `/mnt/project-files/fyndmytrip-qa/margins-commissions/`:
`mc-01` margin form with dates, `mc-02` margin rules + check a margin,
`mc-03` commission rules, `mc-04` / `mc-05` both pages on a phone,
`mc-06` admin cancels an agent booking, `mc-07` commission statement.

## How to re-run

```
cd backend && CACHE_STORE=array php artisan test --filter=MarginCommissionMatrixTest
PRICING_REPORT_DIR=/tmp/pricing-report ... (writes one JSON line per case)
e2e/run.sh   # includes the margins & commissions browser run
```
