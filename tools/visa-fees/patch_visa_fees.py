#!/usr/bin/env python3
"""Visa fees by country (Dec 23, 2026). From Saravanan: show visa fee + FyndMyTrip charge + GST
on every visa; where the CRM has no visa fee, show the actual official fee.

Adds the CRM page /admin/visa-fees (tools/visa-fees/visa_fees_admin.src.js) and its menu item for
platform staff. The visa cards and country tiles read the fees from GET /visa-service-fees
(tools/service-pages/service_pages.src.js). The fees themselves are loaded on the server with
php artisan visa:import-country-fees (data: backend/database/data/visa_country_fees.json,
built by tools/visa-fees/make_data.py).

Runs after tools/portal-shell in tools/build_portal.sh:
    python3 tools/visa-fees/patch_visa_fees.py <built frontend dir>
"""
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip visa fees by country'


def main():
    assets = ROOT / 'assets'
    html = (ROOT / 'index.html').read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    if MARK in s:
        print('visa fees patch already applied')
        return
    src = (HERE / 'visa_fees_admin.src.js').read_text(encoding='utf-8').strip()
    assert s.count('function Use(){') == 1
    s = s.replace('function Use(){', src + '\nfunction Use(){', 1)

    route = re.search(r'\(0,U\.jsx\)\(H,\{path:`/admin/visa-products`,element:\(0,U\.jsx\)\(\w+,\{\}\)\}\)', s)
    assert route, 'visa products route not found'
    s = s.replace(route.group(0), route.group(0) + ',(0,U.jsx)(H,{path:`/admin/visa-fees`,element:(0,U.jsx)(FmtVisaFeesPage,{})})', 1)
    menu = '{to:`/admin/visa-products`,label:`Manage visa products`,icon:`📄`,roles:[`super_admin`,`staff`,`partner_admin`]}'
    assert s.count(menu) == 1, 'visa products menu item not found'
    s = s.replace(menu, menu + ',{to:`/admin/visa-fees`,label:`Visa fees by country`,icon:`🛂`,roles:[`super_admin`,`staff`]}', 1)

    (assets / main_name).write_text(s, encoding='utf-8')
    print('visa fees patch applied: /admin/visa-fees (bundle renamed at the end of the build)')


if __name__ == '__main__':
    main()
