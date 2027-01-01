#!/usr/bin/env bash
# Rebuilds frontend/ (the compiled portal) from the original import build
# plus every patch script, in order. Run from the repo root:
#   bash tools/build_portal.sh            (OUT_DIR=/some/dir builds there instead of frontend/)
# The React source is not in this repo; see tools/frontend-margin-patch.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
git -C "$ROOT" archive 8aeb02c frontend | tar -x -C "$TMP"
python3 "$ROOT/tools/frontend-margin-patch/patch_frontend.py" "$TMP/frontend" "$TMP/out"
python3 "$ROOT/tools/guest-checkout-patch/patch_guest_checkout.py" "$TMP/out"
if [ -f "$ROOT/tools/fare-display-patch/patch_fare_display.py" ]; then
  python3 "$ROOT/tools/fare-display-patch/patch_fare_display.py" "$TMP/out"
fi
# Booking flow upgrade (confirmation, trust, mobile pay bar, landing pages,
# B2B page), then the pre-rendered SEO pages, sitemap, robots.txt, .htaccess.
# Partner finance page (must run before booking-ux, which renames the bundle).
python3 "$ROOT/tools/partner-finance/patch_partner_finance.py" "$TMP/out"
# Payment & SMS gateways: each partner uses ours or its own (before booking-ux too).
python3 "$ROOT/tools/partner-gateways/patch_partner_gateways.py" "$TMP/out"
python3 "$ROOT/tools/booking-ux/patch_booking_ux.py" "$TMP/out"
# Accounts & inventory: share inventories with each account, monitor them.
python3 "$ROOT/tools/accounts-hub/patch_accounts.py" "$TMP/out"
# Supplier routing: suppliers per service, priority, airline rules, lowest price.
python3 "$ROOT/tools/supplier-routing/patch_supplier_routing.py" "$TMP/out"
# OTA design system + home/search/results upgrades + mobile app shell.
python3 "$ROOT/tools/ota-ui/patch_ota_ui.py" "$TMP/out"
# Theme studio (template preview across the whole journey) + dashboard command center.
python3 "$ROOT/tools/admin-studio/patch_admin_studio.py" "$TMP/out"
# Analytics hub: analytics, bookings/group desks, holiday pricing, automations, Ctrl+K search.
python3 "$ROOT/tools/analytics-hub/patch_analytics_hub.py" "$TMP/out"
# Saved travellers + Manage trip (check-in links, refund tracker, change requests).
python3 "$ROOT/tools/trip-tools/patch_trip_tools.py" "$TMP/out"
# Agent quotations (builder, share link, client accept page, PDF).
python3 "$ROOT/tools/quotes/patch_quotes.py" "$TMP/out"
# Reviews (verified, moderated) and wishlist with price-drop emails.
python3 "$ROOT/tools/reviews/patch_reviews.py" "$TMP/out"
# AI & automation: briefing, forecast, auto-ticketing robot, workflow rules, Ask your data.
python3 "$ROOT/tools/ai-automation/patch_ai_automation.py" "$TMP/out"
# Holiday & group pricing: dated holiday prices, group slabs, group requests for every service.
python3 "$ROOT/tools/holiday-pricing/patch_holiday_pricing.py" "$TMP/out"
# White-label mobile apps: partner branding, store details, checklist, store steps.
python3 "$ROOT/tools/mobile-apps/patch_mobile_apps.py" "$TMP/out"
# Loyalty points: points at checkout, admin programme per service, partner page.
python3 "$ROOT/tools/loyalty/patch_loyalty.py" "$TMP/out"
# Service pages: one menu, phone stepper, landing page per service, hotel/bus cards, holiday hero.
python3 "$ROOT/tools/service-pages/patch_service_pages.py" "$TMP/out"
# Hotels like a top OTA: one card per hotel (list / 3 / 4 columns), filters, property page, checkout summary.
python3 "$ROOT/tools/hotel-ux/patch_hotel_ux.py" "$TMP/out"
# Home polish: landmark route cards, live hotel rows, live SEO footer, chat button out of the way.
python3 "$ROOT/tools/home-polish/patch_home_polish.py" "$TMP/out"
# International card markup: fee dialog before Stripe + admin rules page.
python3 "$ROOT/tools/card-fees/patch_card_fees.py" "$TMP/out"
# Traveller rules: DOB limits per adult/child/infant, 6-month passport validity.
python3 "$ROOT/tools/pax-rules/patch_pax_rules.py" "$TMP/out"
# Passport upload with auto-check (after traveller rules: fills the boxes they draw).
python3 "$ROOT/tools/passport/patch_passport.py" "$TMP/out"
# Login with OTP on the sign-in page (before bot-check, which renames the bundle).
python3 "$ROOT/tools/otp-login/patch_otp_login.py" "$TMP/out"
# Sign-up chooser (traveller / travel agent), business verification, Customer journeys admin.
python3 "$ROOT/tools/engagement/patch_engagement.py" "$TMP/out"
# Bot check: every API call carries the human pass; a refused call renews it once.
python3 "$ROOT/tools/bot-check/patch_bot_check.py" "$TMP/out"
# Holiday booking: traveller type/title/names/gender, phone country code, whole-rupee prices.
python3 "$ROOT/tools/holiday-booking/patch_holiday_booking.py" "$TMP/out"
# SEO in the app: live titles per page, destination and visa-country routes.
python3 "$ROOT/tools/seo/patch_seo_client.py" "$TMP/out"
# Import / Export on every list page (Excel, CSV, PDF; import with checks) + API client for page tools.
python3 "$ROOT/tools/data-transfer/patch_data_transfer.py" "$TMP/out"
# ID cards and business cards (/id-cards) + public QR check page (/verify-card/:token).
python3 "$ROOT/tools/id-cards/patch_id_cards.py" "$TMP/out"
# Launch readiness (/launch-readiness): what still blocks real bookings, for FyndMyTrip admins.
python3 "$ROOT/tools/launch-readiness/patch_launch_readiness.py" "$TMP/out"
# Money approvals (/money-approvals): staff money actions wait for a check and a super admin approval.
python3 "$ROOT/tools/money-approvals/patch_money_approvals.py" "$TMP/out"
# Traveller cancellations (/traveller-cancellations): staff confirm refunds for travellers cancelled one by one.
python3 "$ROOT/tools/traveller-cancellations/patch_traveller_cancellations.py" "$TMP/out"
# Overdue credit interest (Dec 31): Credit page Charge / Waive, partner wallet line.
python3 "$ROOT/tools/credit-interest/patch_credit_interest.py" "$TMP/out"
# Booking activity (/booking-activity) and Booking accounts (/booking-accounts): timeline, money statement, supplier refunds (Dec 26).
python3 "$ROOT/tools/booking-accounts/patch_booking_accounts.py" "$TMP/out"
# Premium UI: one look for search boxes, dates, sliders and header links (last UI layer).
python3 "$ROOT/tools/premium-ui/patch_premium_ui.py" "$TMP/out"
# Search UX: one way / round trip, "+ Add return", our calendar for travel dates, sticky service bar.
python3 "$ROOT/tools/search-ux/patch_search_ux.py" "$TMP/out"
# Journey UX: OTA-grade flight filters, quick filters, offers strip, checkout itinerary, coupon picker.
python3 "$ROOT/tools/journey-ux/patch_journey_ux.py" "$TMP/out"
# One FyndMyTrip logo everywhere (brand/ -> logo.png, logo-light.png).
python3 "$ROOT/tools/brand/apply_brand.py" "$TMP/out"
# Page fixes from the page-by-page audit: confirm before delete, no marketing kit for customers, Indian money format.
python3 "$ROOT/tools/page-fixes/patch_page_fixes.py" "$TMP/out"
# List kit: S.No, totals, rows per page 25/50/100/custom, pager, date/status/user/search filters on every table.
python3 "$ROOT/tools/list-kit/patch_list_kit.py" "$TMP/out"
# Results UX: slim sticky search bar after a search, dense OTA-style flight cards, logo pink only.
python3 "$ROOT/tools/results-ux/patch_results_ux.py" "$TMP/out"
# Approved UI: the 12 approved designs as 24 templates (home, phone bottom bar, B2B dashboard, palettes).
python3 "$ROOT/tools/approved-ui/patch_approved_ui.py" "$TMP/out"
# Holiday desk: itinerary and inclusions, customise a package into CRM enquiries, visa fee split, insurance dates of birth.
python3 "$ROOT/tools/holiday-desk/patch_holiday_desk.py" "$TMP/out"
# Lead capture: holiday itinerary and visa checklist by email, quick sign-up at visa Apply, CRM → Leads.
python3 "$ROOT/tools/lead-capture/patch_lead_capture.py" "$TMP/out"
# Results sorting: lowest price first on every results page, airline / operator / arrival sorts.
python3 "$ROOT/tools/results-sort/patch_results_sort.py" "$TMP/out"
# Cruise search card: destination by city, sail month, nights, cruise line.
python3 "$ROOT/tools/cruise-search/patch_cruise_search.py" "$TMP/out"
# Visa list: every country we help with (priced first, then fees on request).
python3 "$ROOT/tools/visa-list/patch_visa_list.py" "$TMP/out"
# Place photos: every route / destination card shows its own destination.
python3 "$ROOT/tools/place-photos/patch_place_photos.py" "$TMP/out"
# Portal shell: the collapsed sidebar opens again, every service tab shows at every width.
python3 "$ROOT/tools/portal-shell/patch_portal_shell.py" "$TMP/out"
# Visa fees by country: CRM page for the embassy fee shown with our charge and GST.
python3 "$ROOT/tools/visa-fees/patch_visa_fees.py" "$TMP/out"
# Search forms (Dec 25): hotel rooms with child ages, cab trip types and times, cruise / holiday adults, children, infants.
python3 "$ROOT/tools/search-forms/patch_search_forms.py" "$TMP/out"
python3 "$ROOT/tools/template-gallery/patch_template_gallery.py" "$TMP/out"
python3 "$ROOT/tools/tenant-list/patch_tenant_list.py" "$TMP/out"
# Travel assistant: chat window on public pages (search, bookings, visas, hand-off to staff).
python3 "$ROOT/tools/assistant/patch_assistant.py" "$TMP/out"
# One button colour from the logo (#ff234f): last stylesheet, wins over every layer.
python3 "$ROOT/tools/brand-buttons/patch_brand_buttons.py" "$TMP/out"
# Logo addresses carry a version, so browsers drop a cached older logo at once.
python3 "$ROOT/tools/brand/version_logo.py" "$TMP/out"
# Security layer: safe ?redirect= after sign-in, payment windows only to our API or Stripe.
python3 "$ROOT/tools/security-hardening/patch_web_security.py" "$TMP/out"
# My bookings on one row: Manage, Invoice, Download as icon buttons with tooltips (Dec 26).
python3 "$ROOT/tools/booking-list/patch_booking_list.py" "$TMP/out"
# Find my booking: guests open, download and cancel their booking from an emailed one-time link.
python3 "$ROOT/tools/manage-booking/patch_manage_booking.py" "$TMP/out"
# Analytics and ads tags (Google Analytics, Tag Manager, Google Ads, Meta Pixel) with a cookie banner (Dec 26).
python3 "$ROOT/tools/tracking/patch_tracking.py" "$TMP/out"
python3 "$ROOT/tools/agent-price/patch_agent_price.py" "$TMP/out"
# Profile pages (Dec 28): click a traveller's, login's or account's name to open its profile with edit, services and delete.
python3 "$ROOT/tools/profile/patch_profile.py" "$TMP/out"
# Mobile numbers (Dec 29): every phone box becomes country code (flag, ISO, dial code) + number, kept as +<code><number>.
python3 "$ROOT/tools/phone/patch_phone.py" "$TMP/out"
# Partner API keys (Dec 28): test or live, and partner server addresses, on Accounts > API partner > Keys.
python3 "$ROOT/tools/partner-keys/patch_partner_keys.py" "$TMP/out"
# Staff sign-in code by email (Dec 28): the second sign-in step shows the API's words when the code went by email.
python3 "$ROOT/tools/login-code/patch_login_code.py" "$TMP/out"
# Payment charges and offers (Dec 28): charge per method on the payment step (when switched on), bank / card / wallet offers, admin pages.
python3 "$ROOT/tools/payment-offers/patch_payment_offers.py" "$TMP/out"
# Checkout polish: review step opens at the top; no wallet button or wallet text for guests.
python3 "$ROOT/tools/checkout-polish/patch_checkout_polish.py" "$TMP/out"
# Holidays page filter boxes get their own names for screen readers (Dec 30).
python3 "$ROOT/tools/a11y/patch_holiday_filter_names.py" "$TMP/out"
# Single-name passports (Dec 31): "Passport has only one name" on flight passengers, filled per airline; Admin > Airline name rules.
python3 "$ROOT/tools/pax-names/patch_pax_names.py" "$TMP/out"
# Partner finance (Dec 31, TripJack gaps-1): GST on commission, credit bills, TDS centre, account managers, low balance banner, deposit form.
python3 "$ROOT/tools/gaps/patch_gaps.py" "$TMP/out"
# CRM lead to cash (Jan 2027): leads with stages and details, payment requests, the customer payment page /pay/:token.
python3 "$ROOT/tools/crm-pipeline/patch_crm.py" "$TMP/out"
# No supplier name in public files (Jan 2027, owner's rule): staff hints say "supplier" instead.
python3 "$ROOT/tools/supplier-names/patch_supplier_names.py" "$TMP/out"
# The bundle is named after its final content, so no browser keeps an older copy.
python3 "$ROOT/tools/release/name_bundle.py" "$TMP/out"
python3 "$ROOT/tools/seo/build_seo.py" "$TMP/out" "${SITE_URL:-https://demo.fyndmytrip.com}"
# Legal pages (Dec 25, needs seo/shell.html from build_seo): Pages screen with company details and visual editor, each published page at its own address, footer links.
php "$ROOT/tools/legal-pages/patch_legal_pages.php" "$TMP/out" "$ROOT/tools/legal-pages/legal_pages.src.js" apply
# Site + API addresses for this build (docs/deploy/DOMAINS.md); also moves
# every @fyndmytrip.in email to @fyndmytrip.com. For a release, rather run
# tools/domains/retarget.py --profile live|demo on a copy of frontend/.
python3 "$ROOT/tools/domains/retarget.py" "$TMP/out" --site "${SITE_URL:-https://demo.fyndmytrip.com}" --api "${API_BASE:-https://api-demo.fyndmytrip.com/api}"
# Security headers in .htaccess (needs the API address the steps above wrote).
python3 "$ROOT/tools/security-hardening/patch_web_security.py" "$TMP/out"
# Copy and clone deterrents: AI crawlers and scrapers refused, no-AI headers, picture guard (docs/security/ANTI_COPY.md).
cp "$ROOT/tools/security-hardening/fmt-guard.js" "$TMP/out/fmt-guard.js"
python3 "$ROOT/tools/security-hardening/patch_anticopy.py" "$TMP/out"
for f in "$TMP/out/assets/"index-*.js; do cp "$f" "$TMP/check.mjs"; node --check "$TMP/check.mjs"; done
rm -rf "${OUT_DIR:-$ROOT/frontend}"
cp -a "$TMP/out" "${OUT_DIR:-$ROOT/frontend}"
echo "frontend/ rebuilt: $(ls "${OUT_DIR:-$ROOT/frontend}/assets" | grep '^index-.*\.js$')"
