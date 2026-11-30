#!/usr/bin/env python3
"""Admin studio layer for the compiled portal: the Theme studio (preview
every storefront template's whole journey on desktop and phone before
choosing it) and the dashboard command center.

Runs after tools/ota-ui/patch_ota_ui.py (uses booking-ux's fmtH helper).
Called by tools/build_portal.sh:
    python3 tools/admin-studio/patch_admin_studio.py <built frontend dir>
Every anchor is asserted, so a changed bundle fails loudly.
"""
import hashlib
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip admin studio layer'


def sub_once(s, old, new, label=None):
    n = s.count(old)
    assert n == 1, f'{label or old[:70]!r}: expected 1, found {n}'
    return s.replace(old, new)


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    if MARK in s:
        print('admin studio patch already applied')
        return
    assert 'function fmtH(' in s, 'run tools/booking-ux first'

    src = (HERE / 'admin_studio.src.js').read_text(encoding='utf-8').strip()
    s = sub_once(s, 'function Use(){', src + '\nfunction Use(){')

    # 1. Template picker (white-label settings + platform settings): the old
    #    homepage-only preview becomes the embedded Theme studio.
    s = sub_once(s, 'function v9({templates:e,selectedId:t,onSelect:n}){',
                 'function v9(p){return fmtH(FmtStudioPicker,p)}\nfunction v9Old({templates:e,selectedId:t,onSelect:n}){')
    # Partner settings pass the partner's name and logo, so the preview shows them.
    s = sub_once(s, '(0,U.jsx)(v9,{templates:c.data?.templates??[],selectedId:a.template_id,',
                 '(0,U.jsx)(v9,{fmtBrand:{name:s.data?.name,logo_url:a.logo_url},templates:c.data?.templates??[],selectedId:a.template_id,')

    # 2. /theme-studio page + menu entry.
    s = sub_once(s, "(0,U.jsx)(H,{path:`/accounts`,element:(0,U.jsx)(FmtAccountsPage,{})})",
                 "(0,U.jsx)(H,{path:`/accounts`,element:(0,U.jsx)(FmtAccountsPage,{})}),(0,U.jsx)(H,{path:`/theme-studio`,element:(0,U.jsx)(FmtThemeStudioPage,{})})")
    s = sub_once(s, "{to:`/accounts`,label:`Accounts & inventory`,icon:`🧩`,roles:[`super_admin`,`staff`,`partner_admin`]}",
                 "{to:`/accounts`,label:`Accounts & inventory`,icon:`🧩`,roles:[`super_admin`,`staff`,`partner_admin`]},{to:`/theme-studio`,label:`Theme studio`,icon:`🎨`,roles:[`super_admin`,`staff`,`partner_admin`]}")

    # 3. Dashboard: the command center replaces the greeting and the three
    #    small cards for admin/agent roles (the rest of the page stays).
    a = s.index('function hY(){')
    head = '(0,U.jsxs)(`div`,{children:[(0,U.jsxs)(`h1`,{className:`text-2xl font-bold text-brand-navy`,children:[`Welcome back, `,e?.name]})'
    grid = ',(0,U.jsxs)(`div`,{className:`grid grid-cols-1 gap-4 sm:grid-cols-3`,children:['
    tail = ',e&&fY.includes(e.role)&&(0,U.jsx)(lY,{})'
    i = s.index(head, a); j = s.index(grid, i); k = s.index(tail, j)
    assert k - a < 6000, 'dashboard anchors drifted'
    old_head, old_grid = s[i:j], s[j + 1:k]
    s = s[:i] + 'e&&fY.includes(e.role)?fmtH(FmtCommandCenter,{user:e}):' + old_head + ',e&&fY.includes(e.role)?null:' + old_grid + s[k:]

    # --- write ---------------------------------------------------------------
    css = (HERE / 'admin_studio.css').read_text(encoding='utf-8')
    css_name = f'fmt-studio-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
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
    print(f'admin studio patch applied: {new_main} {css_name}')


if __name__ == '__main__':
    main()
