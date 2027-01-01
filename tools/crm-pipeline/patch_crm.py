#!/usr/bin/env python3
"""CRM lead to cash (Jan 2027) for the compiled portal.

  - copies fmt-crm.js (tools/crm-pipeline/fmt-crm.src.js) and loads it from index.html (and seo/shell.html)
  - /admin/leads          the Leads list from fmt-crm.js (stage, owner, follow-up, View details, Add a lead)
                          in place of the list-only page from tools/lead-capture
  - /admin/leads/:id      one lead (details, stage and owner, follow-up, notes, quote, payment links, booking, history)
  - /payment-requests     payment links (menu item after Leads)
  - /pay/:token           the customer's payment page (public, no sign-in), next to the public quote page
  - seo/pages.json: the new paths in routes and private (the server answers 404 for paths it doesn't list)

Runs after tools/lead-capture and tools/gaps (on a build, tools/build_portal.sh, before name_bundle.py;
or on a server's site folder, deploy/crm-1). The main bundle keeps its name here; run
tools/release/name_bundle.py afterwards.
Usage: python3 tools/crm-pipeline/patch_crm.py <frontend_dir> [--check]
"""
import hashlib
import json
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = pathlib.Path(sys.argv[1])
CHECK = '--check' in sys.argv[2:]
ROLES = '[`super_admin`,`staff`,`partner_admin`]'
ROUTES = ['/admin/leads/:fmtLeadId', '/payment-requests', '/pay/:fmtPayToken']
PRIVATE = ['/admin/leads', '/payment-requests', '/pay']

COMPONENT = (
    '/* ===== CRM lead to cash (fmt-crm.js) ===== */'
    'function FmtCrmPage({page:p}){kY({leads:`Leads`,lead:`Lead`,requests:`Payment requests`,pay:`Payment`}[p]||`FyndMyTrip`);'
    'let loc=ft(),r=(0,x.useRef)(null);(0,x.useEffect)(()=>{r.current&&window.FMTCrm&&window.FMTCrm.mount(r.current,p)},[p,loc.pathname]);'
    'return(0,U.jsx)(`div`,{ref:r,"data-testid":`fmt-crm-`+p})}\n'
)

EDITS = [
    ('function Use(){', COMPONENT + 'function Use(){'),
    ('(0,U.jsx)(H,{path:`/admin/leads`,element:(0,U.jsx)(FmtLeadsPage,{})})',
     '(0,U.jsx)(H,{path:`/admin/leads`,element:(0,U.jsx)(FmtCrmPage,{page:`leads`})}),'
     '(0,U.jsx)(H,{path:`/admin/leads/:fmtLeadId`,element:(0,U.jsx)(FmtCrmPage,{page:`lead`})}),'
     '(0,U.jsx)(H,{path:`/payment-requests`,element:(0,U.jsx)(FmtCrmPage,{page:`requests`})})'),
    ('(0,U.jsx)(H,{path:`/quote/:fmtQuoteToken`,element:(0,U.jsx)(FmtPublicQuotePage,{})})',
     '(0,U.jsx)(H,{path:`/quote/:fmtQuoteToken`,element:(0,U.jsx)(FmtPublicQuotePage,{})}),'
     '(0,U.jsx)(H,{path:`/pay/:fmtPayToken`,element:(0,U.jsx)(FmtCrmPage,{page:`pay`})})'),
    ('{to:`/admin/leads`,label:`Leads`,icon:`🎯`,roles:[`super_admin`,`staff`,`partner_admin`]}',
     '{to:`/admin/leads`,label:`Leads`,icon:`🎯`,roles:[`super_admin`,`staff`,`partner_admin`]},'
     '{to:`/payment-requests`,label:`Payment requests`,icon:`💳`,roles:' + ROLES + '}'),
]


def main():
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    bundle = ROOT / 'assets' / main_name
    s = bundle.read_text(encoding='utf-8')
    if 'FmtCrmPage' in s:
        print('crm site: already in', main_name)
        return
    for need in ('function kY(', 'window.FMTApi=K'):
        if need not in s:
            raise SystemExit(f'crm site: {need} missing from {main_name}: run the earlier layers first')
    if 'function ft(){return P(dt(),`useLocation()' not in s:
        raise SystemExit('crm site: the router location hook ft() was not found: stop and check')
    for old, new in EDITS:
        n = s.count(old)
        if n != 1:
            raise SystemExit(f'crm site: anchor found {n} times (expected 1): {old[:90]}')
        s = s.replace(old, new, 1)
    if CHECK:
        print('crm site: all', len(EDITS), 'anchors found once in', main_name, '(nothing changed)')
        return

    js = (HERE / 'fmt-crm.src.js').read_text(encoding='utf-8')
    (ROOT / 'fmt-crm.js').write_text(js, encoding='utf-8')
    ver = hashlib.sha256(js.encode()).hexdigest()[:8]
    bundle.write_text(s, encoding='utf-8')
    for page in (html_p, ROOT / 'seo' / 'shell.html'):
        if not page.exists():
            continue
        h = page.read_text(encoding='utf-8')
        h = re.sub(r'<script src="/fmt-crm\.js\?v=[0-9a-f]+" defer></script>\n\s*', '', h)
        tag = re.search(r'<script type="module" crossorigin src="/assets/index-[A-Za-z0-9_-]+\.js"></script>', h)
        if tag:
            h = h.replace(tag.group(0), f'<script src="/fmt-crm.js?v={ver}" defer></script>\n    ' + tag.group(0), 1)
            page.write_text(h, encoding='utf-8')

    pj = ROOT / 'seo' / 'pages.json'
    if pj.exists():
        cfg = json.loads(pj.read_text(encoding='utf-8'))
        cfg['routes'] = sorted(set(cfg.get('routes', [])) | set(ROUTES))
        cfg['private'] = sorted(set(cfg.get('private', [])) | set(PRIVATE))
        pj.write_text(json.dumps(cfg, ensure_ascii=False, indent=1), encoding='utf-8')
    print('crm site: patched', main_name)


if __name__ == '__main__':
    main()
