#!/usr/bin/env python3
"""Booking activity and Booking accounts pages for the compiled portal (frontend/).

Run by tools/build_portal.sh right after the money-approvals patch.
  - builds fmt-booking-accounts.js in the web root from fmt-booking-accounts.src.js
  - routes /booking-activity, /booking-activity/:id and /booking-accounts
  - menu: "Booking activity" for FyndMyTrip, partner and agent logins (the API
    hides supplier money and margin from partners and agents), "Booking
    accounts" for FyndMyTrip super admins and staff.
  - booking IDs that open the booking, gateway charges in the payments list
    (booking_links.py, shared with the server update)
Usage: python3 tools/booking-accounts/patch_booking_accounts.py <frontend_dir>
"""
import hashlib
import importlib.util
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = pathlib.Path(sys.argv[1])

spec = importlib.util.spec_from_file_location('dt', HERE.parent / 'data-transfer' / 'patch_data_transfer.py')
dt = importlib.util.module_from_spec(spec)
sys.argv, _argv = [sys.argv[0], str(ROOT)], sys.argv
spec.loader.exec_module(dt)
sys.argv = _argv
sys.path.insert(0, str(HERE))
import booking_links  # noqa: E402

COMPONENT = (
    '/* ===== Booking activity / accounts (fmt-booking-accounts.js) ===== */'
    'function FmtBookingActivityPage(){kY(`Booking activity`);let r=(0,x.useRef)(null);'
    '(0,x.useEffect)(()=>{r.current&&window.FMTBookingAccounts&&window.FMTBookingAccounts.mountActivity(r.current)},[]);'
    'return(0,U.jsx)(`div`,{ref:r,className:`mx-auto max-w-7xl`})}\n'
    'function FmtBookingAccountsPage(){kY(`Booking accounts`);let r=(0,x.useRef)(null);'
    '(0,x.useEffect)(()=>{r.current&&window.FMTBookingAccounts&&window.FMTBookingAccounts.mountAccounts(r.current)},[]);'
    'return(0,U.jsx)(`div`,{ref:r,className:`mx-auto max-w-7xl`})}\n'
)
MA_ROUTE = "(0,U.jsx)(H,{path:`/money-approvals`,element:(0,U.jsx)(FmtMoneyApprovalsPage,{})})"
MA_MENU = "{to:`/money-approvals`,label:`Money approvals`,icon:`✅`,roles:[`super_admin`,`staff`]}"


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    assert 'FmtMoneyApprovalsPage' in s, 'run tools/money-approvals/patch_money_approvals.py first'
    assert 'FmtBookingAccountsPage' not in s, 'already patched'

    s = dt.sub_once(s, 'function Use(){', COMPONENT + 'function Use(){')
    s = dt.sub_once(s, MA_ROUTE, MA_ROUTE +
                    ",(0,U.jsx)(H,{path:`/booking-activity`,element:(0,U.jsx)(FmtBookingActivityPage,{})})"
                    ",(0,U.jsx)(H,{path:`/booking-activity/:id`,element:(0,U.jsx)(FmtBookingActivityPage,{})})"
                    ",(0,U.jsx)(H,{path:`/booking-accounts`,element:(0,U.jsx)(FmtBookingAccountsPage,{})})")
    s = dt.sub_once(s, MA_MENU,
                    "{to:`/booking-accounts`,label:`Booking accounts`,icon:`📒`,roles:[`super_admin`,`staff`]},"
                    "{to:`/booking-activity`,label:`Booking activity`,icon:`🧾`,roles:[`super_admin`,`staff`,`partner_admin`,`agent`,`sub_agent`]},"
                    + MA_MENU)
    s = booking_links.apply(s)

    js = (HERE / 'fmt-booking-accounts.src.js').read_text(encoding='utf-8')
    (ROOT / 'fmt-booking-accounts.js').write_text(js, encoding='utf-8')
    ver = hashlib.sha256(js.encode()).hexdigest()[:8]
    tag = f'<script type="module" crossorigin src="/assets/{main_name}"></script>'
    html = dt.sub_once(html, tag, f'<script src="/fmt-booking-accounts.js?v={ver}" defer></script>\n    {tag}')

    print('booking-accounts patch applied:', dt.rename_main(assets, html_p, html, main_name, s))


if __name__ == '__main__':
    main()
