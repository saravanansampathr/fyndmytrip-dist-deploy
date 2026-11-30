#!/usr/bin/env python3
"""Agent quotations for the compiled portal (frontend/).

Run by tools/build_portal.sh after trip-tools (reuses fmtTtPill/fmtTtDate and
the admin settings / phase 2 helpers). Adds quotes.src.js, the routes
/quotes, /quotes/new, /quotes/:fmtQuoteId, the public client page
/quote/:fmtQuoteToken and a "Quotations" menu entry for agents and staff.
Usage: python3 tools/quotes/patch_quotes.py <frontend_dir>
"""
import hashlib
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = pathlib.Path(sys.argv[1])


def sub_once(s, old, new):
    assert s.count(old) == 1, old[:80]
    return s.replace(old, new, 1)


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')

    s = sub_once(s, 'function Use(){', (HERE / 'quotes.src.js').read_text(encoding='utf-8').strip() + '\nfunction Use(){')
    s = sub_once(s, "(0,U.jsx)(H,{path:`/my-travellers`,element:(0,U.jsx)(FmtTravellersPage,{})})",
                 "(0,U.jsx)(H,{path:`/my-travellers`,element:(0,U.jsx)(FmtTravellersPage,{})}),(0,U.jsx)(H,{path:`/quotes`,element:(0,U.jsx)(FmtQuotesPage,{})}),(0,U.jsx)(H,{path:`/quotes/new`,element:(0,U.jsx)(FmtQuoteBuilderPage,{})}),(0,U.jsx)(H,{path:`/quotes/:fmtQuoteId`,element:(0,U.jsx)(FmtQuoteBuilderPage,{})})")
    s = sub_once(s, "(0,U.jsx)(H,{path:`/agent-signup`,element:(0,U.jsx)(FmtAgentSignup,{})})",
                 "(0,U.jsx)(H,{path:`/agent-signup`,element:(0,U.jsx)(FmtAgentSignup,{})}),(0,U.jsx)(H,{path:`/quote/:fmtQuoteToken`,element:(0,U.jsx)(FmtPublicQuotePage,{})})")
    s = sub_once(s, "{to:`/reports`,label:`Reports & analytics`,icon:`📊`,roles:[`super_admin`,`staff`,`partner_admin`,`agent`,`sub_agent`]}",
                 "{to:`/reports`,label:`Reports & analytics`,icon:`📊`,roles:[`super_admin`,`staff`,`partner_admin`,`agent`,`sub_agent`]},{to:`/quotes`,label:`Quotations`,icon:`📝`,roles:[`super_admin`,`staff`,`partner_admin`,`agent`,`sub_agent`,`staff_user`]}")

    new_main = f'index-{hashlib.sha256(s.encode()).hexdigest()[:8]}.js'
    for chunk in sorted(assets.glob('*.js')):
        if chunk.name == main_name:
            continue
        c = chunk.read_text(encoding='utf-8')
        if main_name in c:
            c = c.replace(main_name, new_main)
            base = chunk.name.rsplit('-', 1)[0]
            nn = f'{base}-{hashlib.sha256(c.encode()).hexdigest()[:8]}.js'
            (assets / nn).write_text(c, encoding='utf-8')
            chunk.unlink()
            s = s.replace(chunk.name, nn)
    (assets / main_name).unlink()
    (assets / new_main).write_text(s, encoding='utf-8')
    html_p.write_text(html.replace(main_name, new_main), encoding='utf-8')
    print('quotes patch applied:', new_main)


if __name__ == '__main__':
    main()
