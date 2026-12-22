# Release l (22 Dec 2026)

What it adds, on top of release j (live) / k (demo):

- One FyndMyTrip logo with the ™ drawn in (release k), with versioned logo addresses so a cached old logo is dropped at once; the main bundle is named after its final content (tools/release/name_bundle.py).
- Travel insurance: insurance type (individual, annual multi-trip, family, friends, student) and the country the trip starts from (India by default), sent with the search and kept on the booking.
- Visa popup: key facts, price and Apply under the photo; visa types as fact rows; documents in two columns; listed visa cards open the same popup, so the grid no longer jumps.
- Leads: holiday itinerary by email (Download PDF for visitors), visa checklist by email, quick sign-up with a code at visa Apply, "Send me deals and offers" unticked by default, CRM → Leads with CSV export. New table: marketing_leads.

Files (built in /home/user/rel-l, not in git): site-demo-l.zip, site-live-l.zip, api-l.zip.

    cd ~/deploy-uploads/dec20
    bash deploy-l.sh demo check && bash deploy-l.sh demo backup && bash deploy-l.sh demo apply

The check stops if the API's InsuranceBookingController, HolidayPackageSearchController or routes/api.php differ from the versions this release was built on (api-base-l.sha256).
