#!/usr/bin/env python3
"""Home polish layer for the compiled portal: popular flight routes as picture
cards with our own city landmark drawings, live hotel rows (deals, top-rated,
newly added) on the hotel page, a live "Explore" block in the footer
(holiday countries and visa countries from the catalogue, international
routes, every service) that folds on a phone, the travellers pop-over
aligned to its field, and the chat button stepping aside while a search
form is on screen.

Runs after service-pages in tools/build_portal.sh:
    python3 tools/home-polish/patch_home_polish.py <built frontend dir>
Every anchor is asserted, so a changed bundle fails loudly.
"""
import hashlib
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip home polish layer'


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
        print('home polish patch already applied')
        return
    for need in ('function fmtH(', 'function fmtArtUrl(', 'function fmtFlightPath(', 'function FmtLandSection('):
        assert need in s, f'{need} missing: run booking-ux, ota-ui and service-pages first'

    src = (HERE / 'home_polish.src.js').read_text(encoding='utf-8').strip()
    s = sub_once(s, 'function Use(){', src + '\nfunction Use(){')

    # 1. Home: picture cards for the popular flight routes, above the quick links.
    s = sub_once(s, '(0,U.jsxs)(`section`,{className:u.panel,children:[(0,U.jsx)(`h2`,{className:`mb-1 text-xl font-bold text-brand-navy`,children:`Popular routes`}),(0,U.jsx)(`p`,{className:`mb-4 text-sm text-slate-500`,children:`Quick links to get you searching faster.`})',
                 '(0,U.jsx)(FmtRouteCards,{routes:sm}),(0,U.jsxs)(`section`,{className:u.panel,children:[(0,U.jsx)(`h2`,{className:`mb-1 text-xl font-bold text-brand-navy`,children:`Quick links`}),(0,U.jsx)(`p`,{className:`mb-4 text-sm text-slate-500`,children:`Routes and cities people search most.`})',
                 'home popular routes')

    # 2. Footer: live explore block above the popular routes.
    s = sub_once(s, '(0,U.jsxs)(`nav`,{"aria-label":`Popular routes`,className:`border-b border-slate-100 pb-8`',
                 '(0,U.jsx)(FmtFooterLive,{}),(0,U.jsxs)(`nav`,{"aria-label":`Popular routes`,className:`border-b border-slate-100 pb-8`',
                 'footer explore')

    # 3. Travellers & class pop-over: right edge on the field's right edge
    #    when the field is narrower than the pop-over, never off screen.
    s = sub_once(s, 'n=t.left;n+288>window.innerWidth-12&&(n=Math.max(12,t.right-288))',
                 'n=t.width>=288?t.left:t.right-288;n=Math.max(12,Math.min(n,window.innerWidth-300))',
                 'travellers pop-over')

    # 4. Visa page: a link like /visa?q=Thailand opens filtered.
    s = sub_once(s, '[e,t]=(0,x.useState)(``),[n,r]=(0,x.useState)(null),i=zi({queryKey:[`visa`,e]',
                 '[e,t]=(0,x.useState)(()=>new URLSearchParams(location.search).get(`q`)||``),[n,r]=(0,x.useState)(null),i=zi({queryKey:[`visa`,e]',
                 'visa q param')

    css = (HERE / 'home_polish.css').read_text(encoding='utf-8')
    css_name = f'fmt-home-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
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
    print(f'home polish patch applied: {new_main} {css_name}')


if __name__ == '__main__':
    main()
