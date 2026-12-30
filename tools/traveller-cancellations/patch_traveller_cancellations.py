#!/usr/bin/env python3
"""Traveller cancellations page for the compiled portal (frontend/).

Run by tools/build_portal.sh after the money-approvals patch.
  - adds the FmtTravellerCancellationsPage component (traveller_cancellations.src.js)
  - routes /traveller-cancellations and adds a menu entry for FyndMyTrip
    super admins and staff (the API checks the booking.refund right).
Usage: python3 tools/traveller-cancellations/patch_traveller_cancellations.py <frontend_dir>
"""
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


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    assert 'FmtMoneyApprovalsPage' in s, 'run tools/money-approvals/patch_money_approvals.py first'
    assert 'FmtTravellerCancellationsPage' not in s, 'already patched'

    comp = (HERE / 'traveller_cancellations.src.js').read_text(encoding='utf-8').strip() + '\n'
    s = dt.sub_once(s, 'function Use(){', comp + 'function Use(){')
    s = dt.sub_once(s, "(0,U.jsx)(H,{path:`/money-approvals`,element:(0,U.jsx)(FmtMoneyApprovalsPage,{})})",
                    "(0,U.jsx)(H,{path:`/money-approvals`,element:(0,U.jsx)(FmtMoneyApprovalsPage,{})}),(0,U.jsx)(H,{path:`/traveller-cancellations`,element:(0,U.jsx)(FmtTravellerCancellationsPage,{})})")
    s = dt.sub_once(s, "{to:`/money-approvals`,label:`Money approvals`,icon:`✅`,roles:[`super_admin`,`staff`]}",
                    "{to:`/money-approvals`,label:`Money approvals`,icon:`✅`,roles:[`super_admin`,`staff`]},{to:`/traveller-cancellations`,label:`Traveller cancellations`,icon:`🧳`,roles:[`super_admin`,`staff`]}")

    print('traveller-cancellations patch applied:', dt.rename_main(assets, html_p, html, main_name, s))


if __name__ == '__main__':
    main()
