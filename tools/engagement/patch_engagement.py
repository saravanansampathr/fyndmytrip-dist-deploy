#!/usr/bin/env python3
"""Sign-up chooser + Customer journeys for the compiled portal (frontend/).

Run by tools/build_portal.sh after passport, before bot-check. Adds
engagement.src.js: /register becomes one form with a Traveller / Travel agent
choice (fields and labels change with the choice), /agent-signup opens it on
the agent side, /business-verification lets an instantly-created agent upload
KYC, and /customer-journeys is the admin page for the automatic emails and
announcements. The home page "New to …?" box and the login page link to the
agent side.
Usage: python3 tools/engagement/patch_engagement.py <frontend_dir>
"""
import hashlib
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = pathlib.Path(sys.argv[1])


def sub_once(s, old, new):
    assert s.count(old) == 1, (s.count(old), old[:80])
    return s.replace(old, new, 1)


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')

    s = sub_once(s, 'function Use(){', (HERE / 'engagement.src.js').read_text(encoding='utf-8').strip() + '\nfunction Use(){')
    # Sign in, sign up and partner sign-up get the site header, footer and logo (public layout Om).
    s = sub_once(s, "(0,U.jsx)(H,{path:`/login`,element:(0,U.jsx)(jm,{})}),(0,U.jsx)(H,{path:`/register`,element:(0,U.jsx)(Mm,{})}),(0,U.jsx)(H,{path:`/agent-signup`,element:(0,U.jsx)(FmtAgentSignup,{})})",
                 "(0,U.jsxs)(H,{element:(0,U.jsx)(Om,{}),children:[(0,U.jsx)(H,{path:`/login`,element:(0,U.jsx)(FmtSignIn,{})}),(0,U.jsx)(H,{path:`/register`,element:(0,U.jsx)(FmtSignup,{})}),(0,U.jsx)(H,{path:`/agent-signup`,element:(0,U.jsx)(FmtAgentSignupRoute,{})})]})")
    # "New to FyndMyTrip (Master)?": the brand name never shows the master/default suffix.
    s = sub_once(s, "function Vf(){let{data:e}=Pf();return e?.name||`FyndMyTrip`}",
                 "function Vf(){let{data:e}=Pf();return String(e?.name||`FyndMyTrip`).replace(/\\s*\\((master|default)\\)\\s*$/i,``)}")
    s = sub_once(s, "(0,U.jsx)(H,{path:`/reviews-moderation`,element:(0,U.jsx)(FmtReviewsAdminPage,{})})",
                 "(0,U.jsx)(H,{path:`/reviews-moderation`,element:(0,U.jsx)(FmtReviewsAdminPage,{})}),(0,U.jsx)(H,{path:`/customer-journeys`,element:(0,U.jsx)(FmtJourneysPage,{})}),(0,U.jsx)(H,{path:`/business-verification`,element:(0,U.jsx)(FmtBizVerify,{})})")
    s = sub_once(s, "{to:`/reviews-moderation`,label:`Reviews`,icon:`★`,roles:[`super_admin`,`staff`,`partner_admin`]}",
                 "{to:`/reviews-moderation`,label:`Reviews`,icon:`★`,roles:[`super_admin`,`staff`,`partner_admin`]},{to:`/customer-journeys`,label:`Customer journeys`,icon:`📬`,roles:[`super_admin`,`staff`,`partner_admin`]},{to:`/business-verification`,label:`Business verification`,icon:`🪪`,roles:[`agent`]}")
    # Home page "New to …?" box: say both kinds of account are free, add the agent door.
    s = sub_once(s, "children:`Create a free account to book, track your bookings, and manage payments from one place.`})",
                 "children:`Create a free account to book, track your bookings, and manage payments from one place. Travel agents get a free partner account with agent fares.`})")
    s = sub_once(s, "children:`Create free account`}),(0,U.jsx)(Mn,{to:`/login`,className:`rounded-[var(--brand-button-radius)] border border-slate-300 bg-white px-5 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50`,children:`Log in`})]})",
                 "children:`Create free account`}),(0,U.jsx)(Mn,{to:`/login`,className:`rounded-[var(--brand-button-radius)] border border-slate-300 bg-white px-5 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50`,children:`Log in`})]}),(0,U.jsx)(Mn,{to:`/register?type=agent`,\"data-testid\":`home-agent-signup`,className:`text-sm font-medium text-brand-teal-dark hover:underline`,children:`Travel agent? Create a free partner account`})")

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
    css = (HERE / 'engagement.css').read_text(encoding='utf-8')
    css_name = f'fmt-eg-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
    (assets / css_name).write_text(css, encoding='utf-8')
    html = html.replace(main_name, new_main).replace('</head>', f'    <link rel="stylesheet" href="/assets/{css_name}">\n  </head>', 1)
    html_p.write_text(html, encoding='utf-8')
    print('engagement patch applied:', new_main)


if __name__ == '__main__':
    main()
