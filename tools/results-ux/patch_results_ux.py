#!/usr/bin/env python3
"""Results UX layer for the compiled portal (Dec 2026, after Saravanan said the results page
"look like AI work", that the search card and results were "merging" with a scrolling issue,
and that buttons must use the logo's own pink, not another red):

- Once flight or bus results show, the hero and big search card fold away and a slim sticky
  bar shows the route, date and travellers with "Modify search" (FmtResBar).
- Flight cards become one dense row like the leading Indian OTAs: airline logo, times,
  duration and stops, fare and Book, with fare facts and "Flight details" under it.
- The filter rail sticks under the bar and scrolls on its own; on phones the Filters button
  becomes a bottom bar so it no longer covers the cards.
- Buttons and accents use the logo pink #FF234F (navy #1E1C66 as the second colour).

Runs after tools/list-kit in tools/build_portal.sh:
    python3 tools/results-ux/patch_results_ux.py <built frontend dir>
Every anchor is asserted, so a changed bundle fails loudly.
"""
import hashlib
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip results UX layer'
# Brand pinks and reds that earlier layers used for buttons and accents. Error reds
# (#b91c1c, #dc2626, #ef4444) stay: they mark errors, not the brand.
BRAND_REDS = {'#e01141': '#e8173f', '#e11d48': '#ff234f', '#be123c': '#e8173f'}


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
        print('results UX patch already applied')
        return
    for need in ('function fmtH(', 'function FxDealHint(', 'function FmtOfferStrip(', 'async function UY('):
        assert need in s, f'{need} missing: run the earlier layers first'

    src = (HERE / 'results_ux.src.js').read_text(encoding='utf-8').strip()
    s = sub_once(s, 'function Use(){', src + '\nfunction Use(){')

    # 1. Flight card: the new dense card (same props, same behaviour).
    s = sub_once(s, 'function E5({offer:e,onBook:t,isBestPrice:n=!1,requestedOrigin:r,requestedDestination:i,showMarkup:a=!1}){',
                 'function E5(P){return fmtH(FmtFlightCard,P)}function fxOldCard({offer:e,onBook:t,isBestPrice:n=!1,requestedOrigin:r,requestedDestination:i,showMarkup:a=!1}){',
                 'flight card')
    # 2. Flight results: the slim sticky search bar first.
    s = sub_once(s, 'C&&oe&&(0,U.jsxs)(U.Fragment,{children:[',
                 'C&&oe&&(0,U.jsxs)(U.Fragment,{children:[(0,U.jsx)(FmtResBar,{svc:`flight`,from:oe.origin,to:oe.destination,date:oe.departure_date,pax:se,offers:oe.offers,extra:C.legs.length>1?`Leg ${T+1} of ${C.legs.length}`:C.cabin_class&&pf[C.cabin_class]}),',
                 'flight results bar')
    # 3. Bus results: the same bar as the grid's first row.
    s = sub_once(s, 'c&&(0,U.jsxs)(`div`,{className:`grid grid-cols-1 gap-6 lg:grid-cols-[280px_1fr]`,children:[',
                 'c&&(0,U.jsxs)(`div`,{className:`grid grid-cols-1 gap-6 lg:grid-cols-[280px_1fr]`,children:[(0,U.jsx)(FmtResBar,{svc:`bus`,from:c.origin,to:c.destination,date:c.departure_date,offers:c.offers}),',
                 'bus results bar')

    # 4. No flights at all for the date reads differently from filters hiding them.
    s = sub_once(s, 'children:`No flights match your filters. Try widening them.`',
                 'children:oe.offers&&oe.offers.length?`No flights match your filters. Try widening them.`:`No flights found for this date. Try another day from the dates above.`',
                 'empty flight list')

    # --- logo colours in the bundle's own styles and in every layer's CSS ------------
    def recolor(t):
        for a, b in BRAND_REDS.items():
            t = re.sub(re.escape(a), b, t, flags=re.I)
        return t
    s = recolor(s)
    for f in sorted(assets.glob('*.css')):
        t = f.read_text(encoding='utf-8')
        n = recolor(t)
        if n != t:
            # new content gets a new name, so browsers that cached the old file fetch this one
            base = f.name.rsplit('-', 1)[0]
            nn = f'{base}-{hashlib.sha256(n.encode()).hexdigest()[:8]}.css'
            (assets / nn).write_text(n, encoding='utf-8')
            f.unlink()
            assert f.name in html or f.name in s, f'{f.name}: not linked anywhere'
            html = html.replace(f.name, nn)
            s = s.replace(f.name, nn)

    # --- write ---------------------------------------------------------------
    css = (HERE / 'results_ux.css').read_text(encoding='utf-8')
    css_name = f'fmt-results-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
    (assets / css_name).write_text(css, encoding='utf-8')
    new_main = f'index-{hashlib.sha256(s.encode()).hexdigest()[:8]}.js'
    for chunk in sorted(assets.glob('*.js')):
        if chunk.name == main_name:
            continue
        c = chunk.read_text(encoding='utf-8')
        if main_name in c:
            n = c.replace(main_name, new_main)
            base = chunk.name.rsplit('-', 1)[0]
            nn = f'{base}-{hashlib.sha256(n.encode()).hexdigest()[:8]}.js'
            (assets / nn).write_text(n, encoding='utf-8')
            chunk.unlink()
            s = s.replace(chunk.name, nn)
    (assets / main_name).unlink()
    (assets / new_main).write_text(s, encoding='utf-8')
    html = html.replace(main_name, new_main)
    html = recolor(html)
    html = html.replace('</head>', f'    <link rel="stylesheet" href="/assets/{css_name}">\n  </head>', 1)
    html_p.write_text(html, encoding='utf-8')
    print(f'results UX patch applied: {new_main} {css_name}')


if __name__ == '__main__':
    main()
