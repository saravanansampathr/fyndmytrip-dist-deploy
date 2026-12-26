#!/bin/bash
# Full end-to-end run on a throwaway SQLite database:
#   1. backend unit/feature tests   2. API run (every user type × service)
#   3. browser run against frontend/ (needs Node + Playwright with Chromium)
#   4. website bookings: every service and user type from search to payment
#   5. admin settings, website pages and two-factor login in the browser
#   6. storefront run: a full booking through every template in storefront/
#   7. Phase 2/3 portal screens, and storefront banners/offers/FAQ/SEO/tags
#   8. Accounts & inventory: sharing inventories with accounts
#   9. OTA journey + axe accessibility + phone layout (e2e/ux, run `npm ci` there once)
#  10. Partner finance page (onboarding, balances, reconciliation, own markup, invoices)
#  11. Payment & SMS gateways page (partner uses ours or its own; collections)
#      Supplier routing page runs after accounts (step 8).
#  12. Margins & commissions: rule screens, paid = quoted with rules live, commission reversal
#  13. Theme studio (every template's journey on desktop + phone), OTA kit, dashboard command center
#  14. Analytics hub: analytics, bookings/group desks, holiday seasonal pricing, automations, Ctrl+K search, template full-screen preview
#  14. Saved travellers, checkout picker, Manage trip (web check-in, change requests, refund tracker)
#  15. Agent quotations (build from live fares, markup, client link, accept)
#  16. Reviews (rate finished trips, moderation, package page) and wishlist (save, price drop)
#  14. Holiday & group pricing: seasonal/departure prices, price history, group prices, 10-traveller booking, group quote, website
#  14. Storefront layout audit: every template x journey page on desktop + phone (no sideways
#      scroll, nothing cut off, no broken images, checkout bar never covers a field)
#  15. Portal layout: admin, partner and customer pages on desktop + phone (pills and buttons on
#      one line, tables fit, sidebar and side panels scroll, long tables scroll in their card)
#  16. White-label mobile apps page (partner app branding, store details, checklist, admin store steps)
#  17. Loyalty points (admin per-service programme, points at checkout, my rewards, partner page, storefront)
#  18. Service pages: one menu after login, landing page per service, hotel/bus cards, holiday photos, steppers
#  19. International card markup: admin rules, fee shown before Stripe on portal + storefront, totals
#  20. Passport upload: international flight / insurance / visa on the portal and storefront, staff page, phone
#  21. Hotels: one card per hotel, list / 3 / 4 columns, filters, property page, checkout summary, phone
#  22. Search UX: bus one way / round trip, "+ Add return", travel-date calendar, bus round trip end to end, sticky service bar
#  23. Sign-up chooser (traveller / agent), business verification, Customer journeys admin, tracked links
#  24. Approved designs: 24 templates on desktop + phone, bottom bar, D10 agent dashboard
#  25. Money flows: agent Add money (bank transfer request, finance approves / rejects), wallet
#      debit for a booking, My bookings history, cancel with refund quote, refund credit, statement download
#  26. Two-step money approval: staff asks, an accountant checks, a super admin approves (Money approvals page)
#  27. Compulsory two-factor: staff lands on Login security, sets it up, recovery codes, next sign-in asks for the code
# Usage: e2e/run.sh            (from the repo root, after `composer install` in backend/)
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/.." && pwd)
export BACKEND_DIR="$ROOT/backend"
export RESULTS_DIR="${RESULTS_DIR:-$ROOT/e2e/results}"
export E2E_DB="${E2E_DB:-$RESULTS_DIR/e2e.sqlite}"
export FX_FIXED_RATES="${FX_FIXED_RATES:-USD=0.012,EUR=0.011,GBP=0.0094,AED=0.044,SAR=0.045,SGD=0.016,AUD=0.018,CAD=0.016}"
export API_URL="${API_URL:-http://127.0.0.1:8010}" FE_URL="${FE_URL:-http://127.0.0.1:8020}" SF_URL="${SF_URL:-http://127.0.0.1:8030}"
mkdir -p "$RESULTS_DIR"
[ -f "$BACKEND_DIR/.env" ] || { cp "$BACKEND_DIR/.env.example" "$BACKEND_DIR/.env"; (cd "$BACKEND_DIR" && php artisan key:generate --force >/dev/null); }

echo "== backend tests"; (cd "$BACKEND_DIR" && CACHE_STORE=array php artisan test)

echo "== preparing database"
CACHE_STORE=file SESSION_DRIVER=file "$ROOT/e2e/reset_db.sh"

(cd "$BACKEND_DIR" && WALLET_ALLOW_FREE_TOPUP=false RATE_LIMITS_ENABLED=false CORS_ALLOWED_ORIGINS="$FE_URL,$SF_URL" CACHE_STORE=file SESSION_DRIVER=file DB_CONNECTION=sqlite DB_DATABASE="$E2E_DB" php artisan serve --host=127.0.0.1 --port="${API_URL##*:}" > "$RESULTS_DIR/serve.log" 2>&1) &
API_PID=$!
python3 "$ROOT/e2e/spa_server.py" "$ROOT/frontend" "${FE_URL##*:}" & FE_PID=$!
python3 "$ROOT/e2e/spa_server.py" "$ROOT/storefront" "${SF_URL##*:}" & SF_PID=$!
trap 'kill $API_PID $FE_PID $SF_PID 2>/dev/null; pkill -f "artisan serve --host=127.0.0.1 --port=${API_URL##*:}" 2>/dev/null || true' EXIT
sleep 3

echo "== API end-to-end"; CACHE_STORE=file python3 "$ROOT/e2e/api_e2e.py"
echo "== browser end-to-end"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/ui_e2e.js"
echo "== website bookings (every service and role, search to payment)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/ui_booking_e2e.js"
echo "== admin settings, website pages and two-factor login"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/ui_admin_e2e.js"
echo "== phase 2 and 3 screens"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/ui_phase2_e2e.js"
echo "== accounts & inventory sharing"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/ui_accounts_e2e.js"
echo "== supplier routing (lowest price across suppliers, per-service switches, airline rules, comparison)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/ui_supplier_routing_e2e.js"
echo "== storefront templates end-to-end"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/storefront_e2e.js"
echo "== storefront banners, offers, FAQ, SEO and analytics tags"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/storefront_extras_e2e.js"
echo "== OTA journey, accessibility (axe) and phone layout"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; NODE_PATH="$ROOT/e2e/ux/node_modules" node "$ROOT/e2e/ux/quality.js"
echo "== partner finance (onboarding, balances, reconciliation, own markup, two invoices)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; (cd "$BACKEND_DIR" && CACHE_STORE=file DB_CONNECTION=sqlite DB_DATABASE="$E2E_DB" php artisan tinker --execute="$(cat "$ROOT/e2e/partner_finance_seed.php")" >/dev/null); node "$ROOT/e2e/ui_partner_finance_e2e.js"
echo "== partner gateways (ours or own payment/SMS/WhatsApp/email, terms, collections)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; (cd "$BACKEND_DIR" && CACHE_STORE=file DB_CONNECTION=sqlite DB_DATABASE="$E2E_DB" php artisan tinker --execute="$(cat "$ROOT/e2e/partner_gateways_seed.php")" >/dev/null); node "$ROOT/e2e/ui_partner_gateways_e2e.js"
echo "== margins & commissions (admin rule screens, every service paid = quoted, commission earned and taken back)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/ui_margin_commission_e2e.js"
echo "== theme studio, OTA kit and dashboard command center"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; (cd "$BACKEND_DIR" && CACHE_STORE=file DB_CONNECTION=sqlite DB_DATABASE="$E2E_DB" php artisan tinker --execute="$(cat "$ROOT/e2e/partner_finance_seed.php")" >/dev/null); node "$ROOT/e2e/studio_e2e.js"
echo "== analytics hub (analytics, bookings & group desks, holiday pricing, automations, global search, template preview)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; (cd "$BACKEND_DIR" && CACHE_STORE=file DB_CONNECTION=sqlite DB_DATABASE="$E2E_DB" php artisan tinker --execute="$(cat "$ROOT/e2e/analytics_hub_seed.php")" >/dev/null); node "$ROOT/e2e/analytics_hub_e2e.js"
echo "== saved travellers + manage trip (check-in links, change requests, refund tracker)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/ui_trip_tools_e2e.js"
echo "== agent quotations (live fares, markup, client link, accept)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/ui_quotes_e2e.js"
echo "== reviews and wishlist (rate trips, moderation, package page, price drop)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; PKG_SLUG=$(cd "$BACKEND_DIR" && CACHE_STORE=file DB_CONNECTION=sqlite DB_DATABASE="$E2E_DB" php artisan tinker --execute="$(cat "$ROOT/e2e/reviews_seed.php")") BACKEND_DIR="$BACKEND_DIR" E2E_DB="$E2E_DB" node "$ROOT/e2e/ui_reviews_e2e.js"
echo "== AI & automation (insights, forecast, auto-ticketing, workflows, ask your data, optional AI)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; (cd "$BACKEND_DIR" && CACHE_STORE=file DB_CONNECTION=sqlite DB_DATABASE="$E2E_DB" php artisan tinker --execute="$(cat "$ROOT/e2e/ai_automation_seed.php")" >/dev/null); node "$ROOT/e2e/ui_ai_automation_e2e.js"
echo "== holiday & group pricing (dated prices, price history, group prices, group quotes, website)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/ui_holiday_group_pricing_e2e.js"
echo "== storefront layout audit (every template x journey page, desktop + phone)"; SF_URL="$SF_URL" node "$ROOT/e2e/layout_audit_e2e.js"
echo "== portal layout (text stays in its box, sidebar and side panels scroll, long tables scroll in their card)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/portal_layout_e2e.js"
echo "== white-label mobile apps (partner branding, icon checks, store details, checklist, send for build, admin steps)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; (cd "$BACKEND_DIR" && CACHE_STORE=file DB_CONNECTION=sqlite DB_DATABASE="$E2E_DB" php artisan tinker --execute="$(cat "$ROOT/e2e/mobile_apps_seed.php")" >/dev/null); node "$ROOT/e2e/ui_mobile_apps_e2e.js"
echo "== loyalty points (admin per-service programme, points at checkout, my rewards, partner programme, storefront)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/ui_loyalty_e2e.js"
echo "== service pages (one menu, landing per service, hotel/bus cards, holiday photos, steppers desktop + phone)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/service_pages_e2e.js"
echo "== popular visas (photo + flag cards, regions) and SEO footer"; node "$ROOT/e2e/visa_footer_e2e.js"
echo "== international card markup (admin rules, portal fee dialog in USD, storefront fee note in EUR)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/ui_card_fee_e2e.js"
echo "== passport upload (portal flight, insurance, visa, staff page, storefront guest + member, phone)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/ui_passport_e2e.js"
echo "== supplier holiday import + fixed departures (supplier price + 10%, travel-date search, departures on cards, book-by, cut-off)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; (cd "$BACKEND_DIR" && CACHE_STORE=file DB_CONNECTION=sqlite DB_DATABASE="$E2E_DB" php artisan holiday:import "$ROOT/e2e/holiday-import/sample_feed.json" --supplier=journeymeister --share-on-platform-site --commit >/dev/null); node "$ROOT/e2e/ui_holiday_departures_e2e.js"
echo "== hotels (one card per hotel, list / 3 / 4 columns, filters, property page, checkout, phone)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/hotel_ux_e2e.js"
echo "== search UX (bus one way / round trip, + Add return, calendar, full bus round trip, sticky service bar, desktop + phone)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/search_ux_e2e.js"
echo "== ID & business cards + import/export on list pages (6+6 designs, QR check page, Excel/CSV/PDF export, Excel/CSV import with row checks, phone)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/ui_cards_data_transfer_e2e.js"
echo "== sign-up chooser + customer journeys (traveller/agent sign-up, business verification, journeys admin, announcements, tracked links, phone)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/ui_engagement_e2e.js"
echo "== approved designs (24 templates on desktop + phone, bottom bar, D10 agent dashboard, filters kept)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/approved_ui_e2e.js"
echo "== money flows (agent Add money by bank transfer, finance approve / reject, booking debit, history, cancel + refund, statement download)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/money_flows_e2e.js"
echo "== two-step money approval (staff asks, accountant checks, super admin approves)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/money_approvals_e2e.js"
echo "== compulsory two-factor for admin logins (setup page, recovery codes, next sign-in)"; CACHE_STORE=file "$ROOT/e2e/reset_db.sh" >/dev/null; node "$ROOT/e2e/two_factor_required_e2e.js"
