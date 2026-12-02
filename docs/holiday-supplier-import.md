# Importing supplier holiday packages

Holiday packages from our suppliers (Akbar Travels, Journeymeister, TripJack) are
imported from a JSON feed and sold at **supplier price + our margin (10%)**.

```
php artisan holiday:import feed.json --supplier=journeymeister            # dry run: shows every package and price
php artisan holiday:import feed.json --supplier=journeymeister --commit   # writes it
php artisan holiday:reprice --supplier=journeymeister --markup=12         # recalculate prices from the kept supplier price
```

Options: `--markup=10` (margin for new packages), `--status=draft|active` (new packages
start as draft, not on sale), `--share-on-platform-site`, `--images-licensed` (the supplier
lets us use these photos), `--reset-markup`, `--pause-missing`.

## How prices work

- The supplier's price per adult (twin sharing) is kept on the package as `source_price`
  (with `source_currency`, `source_url`, `supplier_package_ref`, `source_checked_at`).
  It is the package's net price; `sell_price = source_price × (1 + markup_percent/100)`.
- Occupancy prices (single, child with/without bed, infant), seasons and fixed departures
  carry the supplier's price and get the same margin.
- Re-importing updates the same package (matched on supplier + ref), logs every price
  change in the package's price history, and keeps a margin or status an admin changed.
- Our 10% is the catalogue margin. A FyndMyTrip holiday margin rule (Margins screen) adds
  on top for customers; agents and white-label partners add their own markup on top of
  our price at booking, so FyndMyTrip's margin is never reduced.
- The supplier price, page and reference are never shown on the website or app.

## Feed format

A JSON array (or `{"packages": [...]}`) of:

| field | |
|---|---|
| `ref` | supplier's package code (required, unique in the feed) |
| `name`, `price`, `duration_nights`, `duration_days` | required |
| `currency` | default INR |
| `destination_country` | 2-letter ISO code; `IN` makes it domestic |
| `destination_city`, `route_summary`, `category`, `hotel_category`, `max_pax_label` | |
| `package_type` | `tour` or `activity` |
| `tiers` | `{"adult_single": 46400, "child_with_bed": {"price": 38900, "age_label": "3-11 years"}, "infant": 5000}` |
| `departures` | `[{"date": "2026-12-26", "price": 42900, "seats": 20}]` (fixed departures) |
| `rates` | `[{"from": "2026-12-20", "to": "2027-01-05", "price": 49900, "label": "Peak"}]` |
| `inclusions`, `exclusions`, `terms` | lists (or `|`-separated text) |
| `itinerary` | `[{"day": 1, "title": "...", "description": "..."}]` — **our own words** |
| `images`, `images_licensed` | photo URLs are only used when licensed; otherwise our destination art |
| `valid_from`, `valid_to` | travel period |
| `book_from`, `book_until` | booking (sale) window; the package is not listed after `book_until` |
| `booking_cutoff_days` | each travel date / departure closes this many days before it |
| `source_url`, `status` | |

A feed with any bad row writes nothing and lists every problem.
