#!/usr/bin/env python3
"""Hotel OTA layer for the compiled portal: hotel results become one card per
hotel (list, 3 or 4 columns) with OTA filters, each hotel opens a full
property page (gallery, rooms and rates, amenities, policies, do's and
don'ts, location, reviews), and the checkout shows what is being booked.

Runs right after tools/service-pages (replaces the results block that layer
rendered) in tools/build_portal.sh:
    python3 tools/hotel-ux/patch_hotel_ux.py <built frontend dir>
Every anchor is asserted, so a changed bundle fails loudly.
"""
import hashlib
import re
import shutil
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip hotel OTA layer'


def sub_once(s, old, new, label=None):
    n = s.count(old)
    assert n == 1, f'{label or old[:80]!r}: expected 1, found {n}'
    return s.replace(old, new)


def sub_between(s, start, end, new, label):
    assert s.count(start) == 1, f'{label}: start found {s.count(start)}x'
    i = s.index(start)
    j = s.index(end, i)
    assert j - i < 8000, f'{label}: span too long ({j - i})'
    return s[:i] + new + s[j + len(end):]


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    if MARK in s:
        print('hotel OTA patch already applied')
        return
    for need in ('function fmtH(', 'function FmtHotelCard(', 'function FmtResultList('):
        assert need in s, f'{need} missing: run service-pages first'

    src = (HERE / 'hotel_ux.src.js').read_text(encoding='utf-8').strip()
    s = sub_once(s, 'function Use(){', src + '\nfunction Use(){')

    # 1. Results: filters + cards -> one card per hotel and the property page.
    s = sub_between(s, 'h&&(0,U.jsxs)(`div`,{className:`grid grid-cols-1 gap-6 lg:grid-cols-[280px_1fr]`,children:[(0,U.jsx)(`div`,{className:`lg:sticky lg:top-4 lg:self-start`,children:(0,U.jsx)(Ire,',
                    'onSelect:()=>P(e)},e.external_id))})]})]})',
                    'h&&(0,U.jsx)(FmtHxResults,{data:h,fmt:$,onSelect:P})', 'hotel results')
    # 2. A shared/refreshed link keeps rooms and guests (property page links carry them).
    s = sub_once(s, 'check_out_date:t.get(`check_out`)||K7(13),rooms:1,guests:2})',
                 'check_out_date:t.get(`check_out`)||K7(13),rooms:Math.max(1,Math.min(r,+t.get(`rooms`)||1)),guests:Math.max(1,Math.min(i,+t.get(`guests`)||2))})',
                 'hotel url rooms/guests')
    # 3. Checkout: photo, dates with times, room, inclusions, cancellation, total.
    s = sub_between(s, '(0,U.jsxs)(X,{className:`space-y-3`,children:[(0,U.jsxs)(`div`,{className:`flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between`,children:[(0,U.jsxs)(`div`,{children:[(0,U.jsxs)(`div`,{className:`font-semibold text-brand-navy`,children:[ue.carrier_or_provider,` · `,ue.fare_basis]})',
                    'i.guests,` Guest`,i.guests===1?``:`s`]})})]})',
                    '(0,U.jsx)(FmtHxSummary,{i,step:a})', 'hotel checkout summary')
    # "Back to search" returns to the hotel's page with the same search.
    s = sub_once(s, '(0,U.jsx)(J,{variant:`secondary`,onClick:()=>e(`/hotels`),children:`Back to search`})]})]}),a===`review`&&l',
                 '(0,U.jsx)(J,{variant:`secondary`,onClick:()=>e(`/hotels?`+new URLSearchParams({city:i.city,check_in:de,check_out:fe,rooms:String(me),guests:String(i.guests),...(ue.property_key?{hotel:ue.property_key}:{})})),children:`Back to hotel`})]})]}),a===`review`&&l',
                 'hotel back to search')

    # --- write ---------------------------------------------------------------
    css = (HERE / 'hotel_ux.css').read_text(encoding='utf-8')
    css_name = f'fmt-hotel-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
    (assets / css_name).write_text(css, encoding='utf-8')
    art = ROOT / 'img' / 'art'
    art.mkdir(parents=True, exist_ok=True)
    for f in (HERE / 'art').glob('*.svg'):
        shutil.copy(f, art / f.name)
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
    print(f'hotel OTA patch applied: {new_main} {css_name}')


if __name__ == '__main__':
    main()
