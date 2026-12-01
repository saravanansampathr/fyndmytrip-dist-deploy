#!/usr/bin/env python3
"""AI & automation page for the compiled portal (frontend/).

Runs after tools/admin-studio in tools/build_portal.sh (uses booking-ux's
fmtH helper and the accounts route anchor). Adds ai_automation.src.js, its
stylesheet, the /ai-automation route and a menu entry for super admins and
platform staff. Usage: python3 tools/ai-automation/patch_ai_automation.py <frontend_dir>
"""
import hashlib
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = pathlib.Path(sys.argv[1])
MARK = '/* ===== AI & automation'


def sub_once(s, old, new):
    assert s.count(old) == 1, old[:80]
    return s.replace(old, new, 1)


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    if MARK in s:
        print('ai automation patch already applied')
        return
    assert 'function fmtH(' in s, 'run tools/booking-ux first'

    s = sub_once(s, 'function Use(){', (HERE / 'ai_automation.src.js').read_text(encoding='utf-8').strip() + '\nfunction Use(){')
    s = sub_once(s, "(0,U.jsx)(H,{path:`/accounts`,element:(0,U.jsx)(FmtAccountsPage,{})})",
                 "(0,U.jsx)(H,{path:`/accounts`,element:(0,U.jsx)(FmtAccountsPage,{})}),(0,U.jsx)(H,{path:`/ai-automation`,element:(0,U.jsx)(FmtAiAutomationPage,{})})")
    s = sub_once(s, "{to:`/accounts`,label:`Accounts & inventory`,icon:`🧩`,roles:[`super_admin`,`staff`,`partner_admin`]}",
                 "{to:`/ai-automation`,label:`AI & automation`,icon:`✨`,roles:[`super_admin`,`staff`]},{to:`/accounts`,label:`Accounts & inventory`,icon:`🧩`,roles:[`super_admin`,`staff`,`partner_admin`]}")

    css = (HERE / 'ai_automation.css').read_text(encoding='utf-8')
    css_name = f'fmt-ai-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
    (assets / css_name).write_text(css, encoding='utf-8')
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
    html = html.replace(main_name, new_main)
    html = html.replace('</head>', f'  <link rel="stylesheet" href="/assets/{css_name}">\n  </head>', 1)
    html_p.write_text(html, encoding='utf-8')
    print(f'ai automation patch applied: {new_main} {css_name}')


if __name__ == '__main__':
    main()
