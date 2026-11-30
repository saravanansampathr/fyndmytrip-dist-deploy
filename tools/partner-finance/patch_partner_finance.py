#!/usr/bin/env python3
"""Adds the Partner finance page (/partner-finance) to the compiled portal.

Tabs: Create partner (one-step white-label / agent / API partner with its
first login, wallet, credit limit and API key), Balances (supplier API +
partner wallets, alert levels), Reconciliation, Pending / failed / refunds,
Commission rules (by account, airline/operator/hotel, with history) and
My markup & invoices (a partner's own markup on their customers, the
customer price of a booking, customer and partner invoices).

Run by tools/build_portal.sh BEFORE patch_booking_ux.py, which renames the
bundle and marks the page noindex.
Usage: python3 tools/partner-finance/patch_partner_finance.py <frontend_dir>
"""
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = pathlib.Path(sys.argv[1])
MARK = '/* ===== Partner finance page'

html = (ROOT / 'index.html').read_text(encoding='utf-8')
main = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
p = ROOT / 'assets' / main
s = p.read_text(encoding='utf-8')
if MARK in s:
    print('partner finance already applied')
    sys.exit(0)

src = (HERE / 'partner_finance.src.js').read_text(encoding='utf-8').strip()
# Appended at the end of the module (function declarations are hoisted), so
# the later patches' whole-bundle regex passes (e.g. ota-ui brandify) see the
# rest of the bundle exactly as they would without this page.
s = s.rstrip() + '\n' + src + '\n'

route_anchor = "(0,U.jsx)(H,{path:`/admin-settings`,element:(0,U.jsx)(FmtAdminSettings,{})})"
assert s.count(route_anchor) == 1, 'route anchor'
s = s.replace(route_anchor, route_anchor + ",(0,U.jsx)(H,{path:`/partner-finance`,element:(0,U.jsx)(FmtPartnerFinance,{})})", 1)

nav_anchor = "{to:`/admin-settings`,label:`Admin settings`,icon:`🛠`,roles:[`super_admin`,`staff`,`partner_admin`]}"
assert s.count(nav_anchor) == 1, 'nav anchor'
s = s.replace(nav_anchor, nav_anchor + ",{to:`/partner-finance`,label:`Partner finance`,icon:`₹`,roles:[`super_admin`,`staff`,`partner_admin`,`agent`,`sub_agent`,`api_user`]}", 1)

# Admin menu > Commission rules: the original page could only pick a type,
# service and rate. Use the full editor (account, airline/operator/hotel,
# supplier, dates, cap, delete, history) instead.
comm_route = "path:`/commission-rules`,element:(0,U.jsx)(Aae,{})"
assert s.count(comm_route) == 1, 'commission route'
s = s.replace(comm_route, "path:`/commission-rules`,element:(0,U.jsx)(FmtPfCommissionPage,{})", 1)

# Same file name: patch_booking_ux.py renames the bundle (and fixes the
# lazy chunks that import it) right after this.
p.write_text(s, encoding='utf-8')
print('partner finance page added to', main)
