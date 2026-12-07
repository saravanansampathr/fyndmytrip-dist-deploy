#!/usr/bin/env python3
"""Premium UI layer for the compiled portal: one look for every search box
(big field text, real "21 Dec 2026" dates, one large Search button), date
fields everywhere, sliders with arrows, visitor header links (My trips,
24/7 support) and a formatted wallet balance on the customer dashboard.

Runs last among the UI layers in tools/build_portal.sh:
    python3 tools/premium-ui/patch_premium_ui.py <built frontend dir>
Every anchor is asserted, so a changed bundle fails loudly.
"""
import hashlib
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip premium UI layer'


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
        print('premium UI patch already applied')
        return
    for need in ('function fmtH(', 'function fmtInr('):
        assert need in s, f'{need} missing: run the earlier layers first'

    src = (HERE / 'premium_ui.src.js').read_text(encoding='utf-8').strip()
    s = sub_once(s, 'function Use(){', src + '\nfunction Use(){')

    # 1. Header (visitors): My trips + 24/7 support before "For travel agents".
    s = sub_once(s, '(0,U.jsx)(Mn,{to:`/partners`,className:`fmt-nav-b2b`,children:`For travel agents`})',
                 '(0,U.jsx)(FmtUtilNav,{}),(0,U.jsx)(Mn,{to:`/partners`,className:`fmt-nav-b2b`,children:`For travel agents`})',
                 'header visitor links')

    # 2. Customer dashboard: wallet balance with Indian digit grouping.
    s = sub_once(s, 'children:t.isLoading?`…`:`₹${t.data?.balance??`0.00`}`',
                 'children:t.isLoading?`…`:fmtInr(t.data?.balance)',  # fmtInr comes from an earlier layer
                 'customer wallet balance')

    css = (HERE / 'premium_ui.css').read_text(encoding='utf-8')
    css_name = f'fmt-premium-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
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
    html = html.replace('</head>', f'    <link rel="stylesheet" href="/assets/{css_name}">\n  </head>', 1)
    html_p.write_text(html, encoding='utf-8')
    print(f'premium UI patch applied: {new_main} {css_name}')


if __name__ == '__main__':
    main()
