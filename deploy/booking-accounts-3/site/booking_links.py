"""Booking IDs that open the booking, and gateway charges in the payments list (Dec 27).

Shared by tools/booking-accounts/patch_booking_accounts.py (portal build) and
deploy/booking-accounts-3/site/apply_site3.py (the bundle already on a server),
so both make exactly the same change. Each pair is (old, new); old must be
found exactly once in the bundle.

  - Recent flight bookings: the booking ID and View open the trip
    (/manage-trip/<id>: ticket, payments, refunds, timeline). View used to go
    to the My bookings list.
  - Support tickets list: the booking ID opens the trip.
  - Payment transactions (both lists): the booking code opens the booking's
    activity and accounts page; super admins and the accounts team also get a
    "Gateway charge (MDR + GST)" column (the API sends it only to them).
"""

MARKER = 'fmt-booking-links'

PAIRS = [
    # Recent flight bookings: booking ID.
    ("(0,U.jsx)(`td`,{className:`py-2 pr-3 font-medium text-brand-navy`,children:e.booking_code??e.booking_reference.slice(0,8)})",
     "(0,U.jsx)(`td`,{className:`py-2 pr-3 font-medium text-brand-navy`,\"data-x\":`fmt-booking-links`,children:(0,U.jsx)(Mn,{to:`/manage-trip/${e.id}`,"
     "className:`hover:underline`,title:`Open the booking and ticket`,children:e.booking_code??e.booking_reference.slice(0,8)})})"),
    # Recent flight bookings: View.
    ("(0,U.jsx)(Mn,{to:`/my-bookings`,className:`text-brand-teal-dark hover:underline`,children:`View`})",
     "(0,U.jsx)(Mn,{to:`/manage-trip/${e.id}`,className:`text-brand-teal-dark hover:underline`,children:`View`})"),
    # Support tickets list.
    ("(0,U.jsx)(`td`,{className:`font-mono text-xs`,children:e.booking_code??`#${e.booking_id}`})",
     "(0,U.jsx)(`td`,{className:`font-mono text-xs`,children:e.booking_id?(0,U.jsx)(Mn,{to:`/manage-trip/${e.booking_id}`,onClick:t=>t.stopPropagation(),"
     "className:`text-brand-teal-dark hover:underline`,title:`Open the booking`,children:e.booking_code??`#${e.booking_id}`}):e.booking_code??`#${e.booking_id}`})"),
    # Payment transactions (reports): booking code.
    ("children:e.purpose===`topup`?(0,U.jsx)(Z,{tone:`gold`,children:`Wallet top-up`}):e.booking_code??e.booking_reference??`—`}",
     "children:e.purpose===`topup`?(0,U.jsx)(Z,{tone:`gold`,children:`Wallet top-up`}):e.booking_id?(0,U.jsx)(Mn,{to:`/booking-activity/${e.booking_id}`,"
     "className:`hover:underline`,title:`Open the booking's activity and accounts`,children:e.booking_code??e.booking_reference??`#${e.booking_id}`}):e.booking_code??e.booking_reference??`—`}"),
    # Payment transactions (reports): gateway charge column, header and cell.
    ("(0,U.jsx)(`th`,{className:`text-right`,children:`From wallet`}),(0,U.jsx)(`th`,{className:`text-right`,children:`Amount`})]})})",
     "(0,U.jsx)(`th`,{className:`text-right`,children:`From wallet`}),(0,U.jsx)(`th`,{className:`text-right`,children:`Amount`}),"
     "_.data.some(x=>x.mdr_total!==void 0)&&(0,U.jsx)(`th`,{className:`text-right`,children:`Gateway charge (MDR + GST)`})]})})"),
    ("(0,U.jsx)(`td`,{className:`text-right font-medium`,children:Q9(e.amount,e.currency)})]},e.id))",
     "(0,U.jsx)(`td`,{className:`text-right font-medium`,children:Q9(e.amount,e.currency)}),"
     "e.mdr_total!==void 0&&(0,U.jsx)(`td`,{className:`text-right text-xs text-slate-500`,title:e.mdr_note||``,"
     "children:e.mdr_total==null?`not set`:Q9(e.mdr_total,e.currency)})]},e.id))"),
    # Payments list on the reports dashboard: booking code.
    ("(0,U.jsx)(`td`,{className:`font-mono text-xs`,children:e.booking_code??`—`})",
     "(0,U.jsx)(`td`,{className:`font-mono text-xs`,children:e.booking_id?(0,U.jsx)(Mn,{to:`/booking-activity/${e.booking_id}`,"
     "className:`text-brand-teal-dark hover:underline`,children:e.booking_code??`#${e.booking_id}`}):e.booking_code??`—`})"),
]


def apply(s):
    """Returns the bundle with every pair applied; stops if an old text is not found exactly once."""
    if MARKER in s:
        return s
    for old, new in PAIRS:
        n = s.count(old)
        if n != 1:
            raise SystemExit(f'booking links: found {n} times, expected 1: {old[:80]}')
        s = s.replace(old, new, 1)
    return s
