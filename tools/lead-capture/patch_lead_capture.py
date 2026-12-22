#!/usr/bin/env python3
"""Lead capture layer for the compiled portal (Dec 22, 2026). From Saravanan:

- Holiday package page, "Download PDF": a visitor who is not signed in gives name, email and
  mobile (with country code); the itinerary is emailed with the PDF and downloads at once
  (FmtHolidayDl, POST /packages/{slug}/enquire with itinerary_pdf).
- Visa: "Email me this checklist" in the visa popup (FmtVisaChecklistBtn, POST
  /visa-checklists/{cc}); Apply without an account signs the visitor up in one step with a code
  by email and carries on with the application (FmtQuickSignup, POST /auth/quick-signup).
- "Send me deals and offers" is a separate box, unticked by default (DPDP Act).
- CRM → Leads (/admin/leads): every lead, with the holiday or country, and a CSV export.

Runs after tools/holiday-desk in tools/build_portal.sh:
    python3 tools/lead-capture/patch_lead_capture.py <built frontend dir>
"""
import hashlib
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip lead capture layer'


def sub_once(s, old, new, label=None):
    n = s.count(old)
    assert n == 1, f'{label or old[:80]!r}: expected 1, found {n}'
    return s.replace(old, new)


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    if MARK in s:
        print('lead capture patch already applied')
        return
    for need in ('function fmtH(', 'function FmtVisaApply(', 'function FmtVisaSheet(', 'function U5(', 'function FmtHolidayEnquiriesPage('):
        assert need in s, f'{need} missing: run the earlier layers first'

    src = (HERE / 'lead_capture.src.js').read_text(encoding='utf-8').strip()
    s = sub_once(s, 'function Use(){', src + '\nfunction Use(){', 'insert point')

    # Holiday package page: Download PDF asks a visitor for their details first.
    s = sub_once(s, "(0,U.jsx)(`button`,{type:`button`,disabled:v,onClick:()=>b(B.name),className:`rounded-md border border-brand-teal px-3 py-1.5 text-sm font-medium text-brand-teal-dark hover:bg-brand-teal/5 disabled:opacity-60`,children:v?`Preparing…`:`⬇ Download PDF`})",
                 '(0,U.jsx)(FmtHolidayDl,{busy:v,slug:e,pkg:B,onDownload:()=>b(B.name)})', 'holiday download')

    # Visa Apply without an account: quick sign-up instead of "Please sign in".
    s = sub_once(s, "if(!user)return(0,U.jsxs)(`div`,{className:`mt-2 rounded-md bg-slate-50 p-3 text-xs text-slate-600`,\"data-testid\":`visa-login`,children:[`Please `,(0,U.jsx)(`a`,{href:`/login`,className:`font-medium text-brand-teal-dark underline`,children:`sign in`}),` to apply for this visa.`]});",
                 'if(!user)return(0,U.jsx)(FmtQuickSignup,{cc:p.destination_country,country:p.destination_country_name});', 'visa apply sign-up')

    # CRM → Leads page and menu entry (next to Holiday enquiries).
    s = sub_once(s, '(0,U.jsx)(H,{path:`/admin/holiday-enquiries`,element:(0,U.jsx)(FmtHolidayEnquiriesPage,{})})',
                 '(0,U.jsx)(H,{path:`/admin/holiday-enquiries`,element:(0,U.jsx)(FmtHolidayEnquiriesPage,{})}),(0,U.jsx)(H,{path:`/admin/leads`,element:(0,U.jsx)(FmtLeadsPage,{})})', 'leads route')
    s = sub_once(s, '{to:`/admin/holiday-enquiries`,label:`Holiday enquiries`,icon:`📨`,roles:[`super_admin`,`staff`,`partner_admin`]}',
                 '{to:`/admin/holiday-enquiries`,label:`Holiday enquiries`,icon:`📨`,roles:[`super_admin`,`staff`,`partner_admin`]},{to:`/admin/leads`,label:`Leads`,icon:`🎯`,roles:[`super_admin`,`staff`,`partner_admin`]}', 'leads menu')

    css = (HERE / 'lead_capture.css').read_text(encoding='utf-8')
    css_name = f'fmt-leads-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
    (assets / css_name).write_text(css, encoding='utf-8')
    (assets / main_name).write_text(s, encoding='utf-8')
    html = html.replace('</head>', f'    <link rel="stylesheet" href="/assets/{css_name}">\n  </head>', 1)
    html_p.write_text(html, encoding='utf-8')
    print(f'lead capture patch applied: {css_name} (bundle renamed at the end of the build)')


if __name__ == '__main__':
    main()
