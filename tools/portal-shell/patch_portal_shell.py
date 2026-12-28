#!/usr/bin/env python3
"""Portal shell fixes for the compiled portal (Dec 23, 2026). From Saravanan:
"In Admin or Users inside Services hiding or not showing fully" and "collapse not working
on sidebar, minimise can and expand don't have a options".

- Sidebar: when collapsed, the expand arrow sits inside the sidebar under the "F" (it used
  to hang off the sidebar's edge, under the top bar, so nobody could reach it), and the "F"
  opens the sidebar too. The choice is still remembered (fyndmytrip_sidebar_collapsed).
- Service tabs: tools/portal-shell/portal_shell.css lets the row shrink, then wrap, so all
  nine services show at every width.
- One page scroll (one_scroll.src.js, Dec 23): "wherever 2 scroll comes within page its getting
  stuck". No panel, table or filter column scrolls on its own inside the page.

Runs after tools/place-photos, before tools/brand-buttons, in tools/build_portal.sh:
    python3 tools/portal-shell/patch_portal_shell.py <built frontend dir>
"""
import hashlib
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip portal shell */'


def sub_once(s, old, new, label):
    n = s.count(old)
    assert n == 1, f'{label}: expected 1, found {n}'
    return s.replace(old, new)


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    if MARK in s:
        print('portal shell patch already applied')
        return

    # Collapsed header: the "F" and the expand button stacked, both inside the sidebar.
    s = sub_once(s, '${i?`justify-center px-2 py-4`:`justify-between px-6 py-5`}',
                 '${i?`flex-col gap-2 justify-center px-2 py-3`:`justify-between px-6 py-5`}', 'collapsed header')
    s = sub_once(s, '(0,U.jsx)(`span`,{className:`text-lg font-bold text-brand-gold`,children:`F`})',
                 '(0,U.jsx)(`button`,{type:`button`,onClick:()=>a(!1),title:`Expand sidebar`,className:`fmt-side-logo text-lg font-bold text-brand-gold`,children:`F`})',
                 'F opens the sidebar')
    s = sub_once(s, '${i?`absolute -right-3 top-5 bg-brand-navy border border-white/10`:``}',
                 '${i?`fmt-side-expand`:``}', 'expand button inside the sidebar')
    s = sub_once(s, 'children:i?`›`:`‹`', 'children:i?`»`:`‹`', 'expand arrow')

    # Phone: the sticky service bar's fade goes once it is scrolled to the end.
    s = sub_once(s, 'function Use(){', MARK + '\n(function(){if(typeof document===`undefined`)return;'
                 'document.addEventListener(`scroll`,e=>{let t=e.target;if(t&&t.classList&&t.classList.contains(`fsx-svcbar-in`))'
                 't.classList.toggle(`fps-end`,t.scrollLeft+t.clientWidth>=t.scrollWidth-4)},true)})();\nfunction Use(){', 'insert point')

    # One page scroll: sticky panels fit the window, tables keep their header row, popups lock the page.
    one = (HERE / 'one_scroll.src.js').read_text(encoding='utf-8').strip()
    s = sub_once(s, 'function Use(){', one + '\nfunction Use(){', 'one page scroll')

    css = (HERE / 'portal_shell.css').read_text(encoding='utf-8')
    css_name = f'fmt-shell-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
    for old in assets.glob('fmt-shell-*.css'):
        old.unlink()
    (assets / css_name).write_text(css, encoding='utf-8')
    (assets / main_name).write_text(s, encoding='utf-8')
    html = html.replace('</head>', f'    <link rel="stylesheet" href="/assets/{css_name}">\n  </head>', 1)
    html_p.write_text(html, encoding='utf-8')
    print(f'portal shell patch applied: {css_name}')


if __name__ == '__main__':
    main()
