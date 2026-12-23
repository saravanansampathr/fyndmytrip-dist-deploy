#!/usr/bin/env python3
"""Tenants page: wallet, credit and bookings for each account (Dec 23, 2026). From Saravanan:
"here we need to know the balance details too like Wallet balance, credit and total bookings".

The "Direct sub-tenants" table becomes FmtTenantTable (tenant_list.src.js): Name (with its
domain), Type, Status, Wallet, Credit (used of limit, due or overdue date), Bookings, This
month (bookings and sales), Last booking, plus Sort by and a Low balance / Credit overdue
filter. The figures come from GET /tenants (TenantController::withMoneyColumns).

Runs after tools/template-gallery in tools/build_portal.sh:
    python3 tools/tenant-list/patch_tenant_list.py <built frontend dir>
"""
import hashlib
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip tenant list */'

START = '(0,U.jsxs)(`table`,{className:`w-full text-sm`,children:[(0,U.jsx)(`thead`,{children:(0,U.jsxs)(`tr`,{className:`border-b border-slate-200 text-left text-slate-500`,children:[(0,U.jsx)(`th`,{className:`py-2`,children:`Name`}),(0,U.jsx)(`th`,{children:`Type`}),(0,U.jsx)(`th`,{children:`Status`}),(0,U.jsx)(`th`,{children:`Subdomain`}),(0,U.jsx)(`th`,{children:`Domain / DNS`})'
END = ',c.data?.data.length===0&&(0,U.jsx)(`p`,{className:`py-4 text-center text-sm text-slate-500`,children:`No sub-tenants yet.`})'


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    if MARK in s:
        print('tenant list patch already applied')
        return
    assert s.count(START) == 1, f'tenants table: found {s.count(START)}'
    a = s.index(START)
    b = s.index(END, a)
    assert b - a < 4000, 'tenants table end too far'
    s = s[:a] + '(0,U.jsx)(FmtTenantTable,{rows:c.data?.data})' + s[b:]
    assert s.count('function Use(){') == 1
    s = s.replace('function Use(){', MARK + '\n' + (HERE / 'tenant_list.src.js').read_text(encoding='utf-8') + '\nfunction Use(){')

    css = (HERE / 'tenant_list.css').read_text(encoding='utf-8')
    css_name = f'fmt-tenants-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
    for old in assets.glob('fmt-tenants-*.css'):
        old.unlink()
    (assets / css_name).write_text(css, encoding='utf-8')
    (assets / main_name).write_text(s, encoding='utf-8')
    html = html.replace('</head>', f'    <link rel="stylesheet" href="/assets/{css_name}">\n  </head>', 1)
    html_p.write_text(html, encoding='utf-8')
    print(f'tenant list patch applied: {css_name}')


if __name__ == '__main__':
    main()
