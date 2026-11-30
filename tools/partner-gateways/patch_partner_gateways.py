#!/usr/bin/env python3
"""Adds the Payment & SMS gateways page (/partner-gateways) to the compiled portal.

Staff: list of partner accounts, and for each one whether payments, SMS,
WhatsApp and email go through FyndMyTrip's accounts or the partner's own,
its keys (saved and tested), and its terms (allow own, our collection fee,
wallet or invoice settlement). Partners: the same for their own account.
Both: Collections & settlements (who collected each online payment and
what the partner owes FyndMyTrip for it).

Run by tools/build_portal.sh BEFORE patch_booking_ux.py, which renames the
bundle and marks the page noindex.
Usage: python3 tools/partner-gateways/patch_partner_gateways.py <frontend_dir>
"""
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = pathlib.Path(sys.argv[1])
MARK = '/* ===== Partner gateways page'

html = (ROOT / 'index.html').read_text(encoding='utf-8')
main = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
p = ROOT / 'assets' / main
s = p.read_text(encoding='utf-8')
if MARK in s:
    print('partner gateways already applied')
    sys.exit(0)

src = (HERE / 'partner_gateways.src.js').read_text(encoding='utf-8').strip()
# Appended at the end of the module (function declarations are hoisted).
s = s.rstrip() + '\n' + src + '\n'

route_anchor = "(0,U.jsx)(H,{path:`/admin-settings`,element:(0,U.jsx)(FmtAdminSettings,{})})"
assert s.count(route_anchor) == 1, 'route anchor'
s = s.replace(route_anchor, route_anchor + ",(0,U.jsx)(H,{path:`/partner-gateways`,element:(0,U.jsx)(FmtPartnerGateways,{})})", 1)

nav_anchor = "{to:`/admin-settings`,label:`Admin settings`,icon:`🛠`,roles:[`super_admin`,`staff`,`partner_admin`]}"
assert s.count(nav_anchor) == 1, 'nav anchor'
s = s.replace(nav_anchor, nav_anchor + ",{to:`/partner-gateways`,label:`Payment & SMS gateways`,icon:`🔀`,roles:[`super_admin`,`staff`,`partner_admin`,`agent`,`sub_agent`,`api_user`]}", 1)

p.write_text(s, encoding='utf-8')
print('partner gateways page added to', main)
