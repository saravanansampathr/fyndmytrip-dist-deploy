#!/usr/bin/env python3
"""Pages from the TripJack comparison (Dec 31 2026, gaps-1 to gaps-3) for the compiled portal.

  - copies fmt-gaps.js (tools/gaps/fmt-gaps.src.js) and loads it from index.html (and seo/shell.html)
  - routes /gst-claims, /credit-bills, /tds-centre, /account-managers, /booking-finder, /download-centre (FmtGapsPage)
  - the bell in the header for every login (fmt-gaps.js mounts it itself)
  - menu: Credit bills, GST on commission, TDS centre, Manage bookings, Download centre (business logins), Account managers (staff)
  - gaps-4: /partner-staff (Staff roles and limits, after Tenants), margin by traveller type above Margin rules,
    and the code prompt when a partner admin adds a login (fmt-gaps.js)
  - staff mailbox: /mailbox (each login's own webmail), menu item before Manage bookings
  - gaps-5: /my-earnings and /gst-match (partners), /credit-suggestions (staff), after Account managers
  - dashboard: low balance banner and account manager card above the dashboard
  - offline payments: the fuller deposit form above the list
  - seo/pages.json: the new paths in routes and private (the server answers 404 for paths it doesn't list)

Works on a build (tools/build_portal.sh, before name_bundle.py) or on a server's site folder
(deploy/gaps-1). The main bundle keeps its name here; run tools/release/name_bundle.py afterwards.
Usage: python3 tools/gaps/patch_gaps.py <frontend_dir> [--check]
"""
import hashlib
import json
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = pathlib.Path(sys.argv[1])
CHECK = '--check' in sys.argv[2:]
ROUTES = ['/gst-claims', '/credit-bills', '/tds-centre', '/account-managers', '/booking-finder', '/download-centre', '/partner-staff', '/mailbox', '/my-earnings', '/gst-match', '/credit-suggestions']
WALLET_ROLES = '[`super_admin`,`staff`,`partner_admin`,`agent`,`sub_agent`,`staff_user`,`api_user`]'
PARTNER_ROLES = '[`partner_admin`,`agent`,`sub_agent`,`staff_user`,`api_user`]'

COMPONENT = (
    '/* ===== Partner finance gaps-1 (fmt-gaps.js) ===== */'
    'function FmtGapsPage({page:p}){kY({"gst-claims":`GST on commission`,"credit-bills":`Credit bills`,"tds-centre":`TDS centre`,"account-managers":`Account managers`,"booking-finder":`Manage bookings`,"download-centre":`Download centre`,"partner-staff":`Staff roles and limits`,"mailbox":`Mailbox`,"my-earnings":`My earnings`,"gst-match":`GST input credit match`,"credit-suggestions":`Suggested credit limits`}[p]||`FyndMyTrip`);'
    'let r=(0,x.useRef)(null);(0,x.useEffect)(()=>{r.current&&window.FMTGaps&&window.FMTGaps.mount(r.current,p)},[p]);'
    'return(0,U.jsx)(`div`,{ref:r,"data-testid":`fmt-gaps-`+p})}'
    'function FmtGapsSlot({page:p}){let r=(0,x.useRef)(null);(0,x.useEffect)(()=>{r.current&&window.FMTGaps&&window.FMTGaps.mount(r.current,p)},[p]);'
    'return(0,U.jsx)(`div`,{ref:r,"data-testid":`fmt-gaps-`+p,style:{marginBottom:12}})}\n'
)

EDITS = [
    ('function Use(){', COMPONENT + 'function Use(){'),
    ("(0,U.jsx)(H,{path:`/dashboard`,element:(0,U.jsx)(hY,{})})",
     "(0,U.jsx)(H,{path:`/dashboard`,element:(0,U.jsxs)(x.Fragment,{children:[(0,U.jsx)(FmtGapsSlot,{page:`dashboard`}),(0,U.jsx)(hY,{})]})})"),
    ("(0,U.jsx)(H,{path:`/offline-payments`,element:(0,U.jsx)(Zoe,{})})",
     "(0,U.jsx)(H,{path:`/offline-payments`,element:(0,U.jsxs)(x.Fragment,{children:[(0,U.jsx)(FmtGapsSlot,{page:`deposit`}),(0,U.jsx)(Zoe,{})]})})"
     + ''.join(f",(0,U.jsx)(H,{{path:`{r}`,element:(0,U.jsx)(FmtGapsPage,{{page:`{r[1:]}`}})}})" for r in ROUTES)),
    ("(0,U.jsx)(H,{path:`/markup-rules`,element:(0,U.jsx)(bae,{})})",
     "(0,U.jsx)(H,{path:`/markup-rules`,element:(0,U.jsxs)(x.Fragment,{children:[(0,U.jsx)(FmtGapsSlot,{page:`markup-types`}),(0,U.jsx)(bae,{})]})})"),
    ("{to:`/tenants`,label:`Tenants`,icon:`⌂`,roles:[`super_admin`,`staff`,`partner_admin`,`agent`]}",
     "{to:`/tenants`,label:`Tenants`,icon:`⌂`,roles:[`super_admin`,`staff`,`partner_admin`,`agent`]}"
     ",{to:`/partner-staff`,label:`Staff roles and limits`,icon:`🪪`,roles:[`super_admin`,`staff`,`partner_admin`,`agent`,`sub_agent`]}"),
    ("{to:`/credit-management`,label:`Credit management`,icon:`💳`,roles:[`super_admin`,`staff`]}",
     "{to:`/credit-management`,label:`Credit management`,icon:`💳`,roles:[`super_admin`,`staff`]}"
     f",{{to:`/credit-bills`,label:`Credit bills`,icon:`📑`,roles:{WALLET_ROLES}}}"
     f",{{to:`/gst-claims`,label:`GST on commission`,icon:`🧾`,roles:{WALLET_ROLES}}}"
     f",{{to:`/tds-centre`,label:`TDS centre`,icon:`📄`,roles:{WALLET_ROLES}}}"
     ",{to:`/account-managers`,label:`Account managers`,icon:`🤝`,roles:[`super_admin`,`staff`]}"
     f",{{to:`/my-earnings`,label:`My earnings`,icon:`💰`,roles:{PARTNER_ROLES}}}"
     f",{{to:`/gst-match`,label:`GST input credit match`,icon:`🧮`,roles:{PARTNER_ROLES}}}"
     ",{to:`/credit-suggestions`,label:`Suggested credit limits`,icon:`📈`,roles:[`super_admin`,`staff`]}"),
    ("{to:`/bookings-desk`,label:`Bookings desk`,icon:`🗂️`,roles:[`super_admin`,`staff`,`partner_admin`,`agent`,`sub_agent`]}",
     f"{{to:`/booking-finder`,label:`Manage bookings`,icon:`🔎`,roles:{WALLET_ROLES}}},"
     "{to:`/bookings-desk`,label:`Bookings desk`,icon:`🗂️`,roles:[`super_admin`,`staff`,`partner_admin`,`agent`,`sub_agent`]}"
     f",{{to:`/download-centre`,label:`Download centre`,icon:`⬇️`,roles:{WALLET_ROLES}}}"),
    # Staff mailbox (own webmail), just before Manage bookings (added by the edit above).
    ("{to:`/booking-finder`,label:`Manage bookings`",
     f"{{to:`/mailbox`,label:`Mailbox`,icon:`✉️`,roles:{WALLET_ROLES}}},{{to:`/booking-finder`,label:`Manage bookings`"),
]


def main():
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    bundle = ROOT / 'assets' / main_name
    s = bundle.read_text(encoding='utf-8')
    if 'FmtGapsPage' in s:
        print('gaps-1 site: already in', main_name)
        return
    for old, new in EDITS:
        n = s.count(old)
        if n != 1:
            raise SystemExit(f'gaps-1 site: anchor found {n} times (expected 1): {old[:90]}')
        s = s.replace(old, new, 1)
    if CHECK:
        print('gaps-1 site: all', len(EDITS), 'anchors found once in', main_name, '(nothing changed)')
        return

    js = (HERE / 'fmt-gaps.src.js').read_text(encoding='utf-8')
    (ROOT / 'fmt-gaps.js').write_text(js, encoding='utf-8')
    ver = hashlib.sha256(js.encode()).hexdigest()[:8]
    bundle.write_text(s, encoding='utf-8')
    for page in (html_p, ROOT / 'seo' / 'shell.html'):
        if not page.exists():
            continue
        h = page.read_text(encoding='utf-8')
        h = re.sub(r'<script src="/fmt-gaps\.js\?v=[0-9a-f]+" defer></script>\n\s*', '', h)
        tag = re.search(r'<script type="module" crossorigin src="/assets/index-[A-Za-z0-9_-]+\.js"></script>', h)
        if tag:
            h = h.replace(tag.group(0), f'<script src="/fmt-gaps.js?v={ver}" defer></script>\n    ' + tag.group(0), 1)
            page.write_text(h, encoding='utf-8')

    pj = ROOT / 'seo' / 'pages.json'
    if pj.exists():
        cfg = json.loads(pj.read_text(encoding='utf-8'))
        cfg['routes'] = sorted(set(cfg.get('routes', [])) | set(ROUTES))
        cfg['private'] = sorted(set(cfg.get('private', [])) | set(ROUTES))
        pj.write_text(json.dumps(cfg, ensure_ascii=False, indent=1), encoding='utf-8')
    print('gaps-1 site: patched', main_name)


if __name__ == '__main__':
    main()
