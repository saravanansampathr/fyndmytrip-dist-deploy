#!/usr/bin/env python3
"""Search UX layer for the compiled portal (Dec 2026, after Saravanan's
"bus search, date choosing and round trip not good" + "same for all services"
+ "menu/service icons stable while scrolling"):

- Bus search: One way / Round trip toggle, travel + return date in one tile,
  "+ Add return" when one way, return date only in round trip (required then).
- Flights (search page and home search box): "+ Add return" in one way.
- Insurance: the end date cannot be before the start date.
- Every travel date in a search box opens our calendar (two months on desktop,
  bottom sheet on phones, Today/Tomorrow chips, range shading).
- The service icons stay in a bar under the sticky header while scrolling.
- The Search button text sits in the middle of the button.

Runs after tools/premium-ui in tools/build_portal.sh:
    python3 tools/search-ux/patch_search_ux.py <built frontend dir>
Every anchor is asserted, so a changed bundle fails loudly.
"""
import hashlib
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip search UX layer'


def sub_once(s, old, new, label=None):
    n = s.count(old)
    assert n == 1, f'{label or old[:80]!r}: expected 1, found {n}'
    return s.replace(old, new)


def call_end(s, i):
    """Index just past the bracketed call that starts at s[i] == '('."""
    depth, j, q = 0, i, None
    while j < len(s):
        c = s[j]
        if q:
            if c == '\\':
                j += 2
                continue
            if c == q:
                q = None
        elif c in '`"\'':
            q = c
        elif c in '([{':
            depth += 1
        elif c in ')]}':
            depth -= 1
            if depth == 0:
                return j + 1
        j += 1
    raise AssertionError('unbalanced call')


BUS_FORM_OLD = (
    "(0,U.jsxs)(`form`,{onSubmit:O,className:`space-y-4`,children:[(0,U.jsxs)(`div`,{className:`flex flex-col gap-3 lg:flex-row lg:items-stretch`,children:["
    "(0,U.jsxs)(`div`,{className:`flex-[2] rounded-lg border border-slate-200 bg-slate-50 p-3`,children:[(0,U.jsx)(`div`,{className:`mb-2 text-xs font-semibold uppercase tracking-wide text-slate-400`,children:`From & to`}),"
)
BUS_DATES_OLD = (
    "(0,U.jsxs)(`div`,{className:`rounded-lg border border-slate-200 bg-slate-50 p-3 lg:w-64`,children:[(0,U.jsx)(`div`,{className:`mb-2 text-xs font-semibold uppercase tracking-wide text-slate-400`,children:`Departure date`}),"
    "(0,U.jsx)(Y,{id:`bus-departure-date`,label:`Travel date`,type:`date`,value:o,onChange:e=>s(e.target.value)}),"
    "(0,U.jsx)(`div`,{className:`mt-2`,children:(0,U.jsx)(Y,{id:`bus-return-date`,label:`Return date (optional)`,type:`date`,min:o,value:fmtRet,onChange:e=>fmtRetS(e.target.value)})})]})"
)
BUS_DATES_NEW = (
    "(0,U.jsxs)(`div`,{className:`rounded-lg border border-slate-200 bg-slate-50 p-3`,children:[(0,U.jsx)(`div`,{className:`mb-2 text-xs font-semibold uppercase tracking-wide text-slate-400`,children:`Travel dates`}),"
    "(0,U.jsxs)(`div`,{className:`grid grid-cols-2 gap-3`,children:[(0,U.jsx)(Y,{id:`bus-departure-date`,label:`Travel date`,type:`date`,value:o,onChange:e=>s(e.target.value)}),"
    "fmtRt?(0,U.jsx)(Y,{id:`bus-return-date`,label:`Return date`,type:`date`,min:o,value:fmtRet,onChange:e=>fmtRetS(e.target.value)}):(0,U.jsx)(FmtAddReturn,{onClick:()=>fmtRtS(!0)})]})]})"
)
BUS_TRIP = (
    "(0,U.jsx)(FmtTripType,{value:fmtRt?`round`:`one`,options:[[`one`,`One way`],[`round`,`Round trip`]],"
    "onChange:k=>{if(k===`one`){fmtRtS(!1),fmtRetS(``),h(null)}else{fmtRtS(!0),fsxAfterRoute(document.getElementById(`bus-departure-date`)?.closest(`form`))}}}),"
)


def patch_bundle(s):
    src = (HERE / 'search_ux.src.js').read_text(encoding='utf-8').strip()
    s = sub_once(s, 'function Use(){', src + '\nfunction Use(){', 'splice point')

    # ---- bus: trip type state, toggle, one date tile, return only in round trip
    s = sub_once(s, '[fmtLeg,fmtLegS]=(0,x.useState)(fmtBusLeg0),',
                 '[fmtLeg,fmtLegS]=(0,x.useState)(fmtBusLeg0),[fmtRt,fmtRtS]=(0,x.useState)(()=>fmtBusLeg0()===`return`&&!!fmtBusRet()),',
                 'bus trip state')
    s = sub_once(s, BUS_FORM_OLD, BUS_FORM_OLD.replace(
        "{onSubmit:O,className:`space-y-4`,children:[", "{onSubmit:O,className:`space-y-4`,children:[" + BUS_TRIP, 1), 'bus form')
    s = sub_once(s, BUS_DATES_OLD, BUS_DATES_NEW, 'bus dates')
    s = sub_once(s, 'function O(e){e.preventDefault();if(fmtRet&&fmtRet<o){',
                 'function O(e){e.preventDefault();if(fmtRt&&!fmtRet){h(`Choose your return date, or switch to One way.`),fsxOpenSoon(e.currentTarget,1);return}if(fmtRet&&fmtRet<o){',
                 'bus submit')
    # the return date only counts in round trip (state can outlive a switch to one way)
    s = sub_once(s, 'fmtBusPlan(n,i,o,fmtRet),', 'fmtBusPlan(n,i,o,fmtRt?fmtRet:``),', 'bus plan')

    # bus results line: "9 Dec 2026" instead of 2026-12-09
    s = sub_once(s, "` bus`,c.offers.length===1?``:`es`,` ·`,` `,c.origin,` → `,c.destination,` · `,c.departure_date]",
                 "` bus`,c.offers.length===1?``:`es`,` ·`,` `,c.origin,` → `,c.destination,` · `,fmtPaxFmt(c.departure_date)]", 'bus results date')

    # every results line: "11 Dec 2026" instead of 2026-12-11
    for old, new, label in [
        ("` cab`,l.offers.length===1?``:`s`,` ·`,` `,l.origin,` → `,l.destination,` · `,l.travel_date]",
         "` cab`,l.offers.length===1?``:`s`,` ·`,` `,l.origin,` → `,l.destination,` · `,fmtPaxFmt(l.travel_date)]", 'cab results date'),
        ("` ·`,` `,h.city,` · `,h.check_in_date,` → `,h.check_out_date,",
         "` ·`,` `,h.city,` · `,fmtPaxFmt(h.check_in_date),` → `,fmtPaxFmt(h.check_out_date),", 'hotel results dates'),
        ("` ·`,` `,l.destination,` · `,l.trip_start_date,` to `,l.trip_end_date,",
         "` ·`,` `,l.destination,` · `,fmtPaxFmt(l.trip_start_date),` to `,fmtPaxFmt(l.trip_end_date),", 'insurance results dates'),
        ("` ·`,` `,l.departure_port,` → `,l.arrival_port,` · `,l.sail_date]",
         "` ·`,` `,l.departure_port,` → `,l.arrival_port,` · `,fmtPaxFmt(l.sail_date)]", 'cruise results date'),
        ("` ·`,` `,s.city,` · `,s.activity_date]", "` ·`,` `,s.city,` · `,fmtPaxFmt(s.activity_date)]", 'activity results date'),
        ("` →`,` `,oe.destination,` (`,oe.departure_date,`)`]", "` →`,` `,oe.destination,` (`,fmtPaxFmt(oe.departure_date),`)`]", 'flight leg date'),
    ]:
        # The hotel layer (tools/hotel-ux) replaces the hotel results header with
        # its own, which already shows readable dates.
        if label == 'hotel results dates' and 'FmtHxResults' in s and old not in s:
            continue
        s = sub_once(s, old, new, label)

    # ---- flights search page: "+ Add return" in one way
    old = ("i===`round_trip`&&(0,U.jsx)(Y,{id:`return_date`,label:`Return date`,type:`date`,value:f,min:u,onChange:e=>p(e.target.value)})")
    s = sub_once(s, old, '(' + old.replace('&&', '?', 1) + ':i===`one_way`?(0,U.jsx)(FmtAddReturn,{onClick:()=>a(`round_trip`)}):null)', 'flights add return')
    s = sub_once(s, "(0,U.jsxs)(`div`,{className:`grid grid-cols-1 gap-3 sm:grid-cols-2`,children:[(0,U.jsx)(Y,{id:`departure_date`,",
                 "(0,U.jsxs)(`div`,{className:`grid grid-cols-2 gap-3`,children:[(0,U.jsx)(Y,{id:`departure_date`,", 'flights date grid')

    # ---- home search boxes (each home layout): "+ Add return" in one way
    n = 0
    # (the home box component nX has p = t===`round_trip`, t = trip type)
    for m in reversed(list(re.finditer(r'(t===`round_trip`|\bp)&&\(0,U\.jsx\)\(', s))):
        start, op = m.start(), m.end() - 1
        end = call_end(s, op)
        expr = s[op - len('(0,U.jsx)'):end]
        if 'home-return-date' not in expr:
            continue
        s = s[:start] + '(' + m.group(1) + '?' + expr + ':t===`one_way`?(0,U.jsx)(FmtAddReturn,{}):null)' + s[end:]
        n += 1
    assert n == 11, f'home layouts with a return date: expected 11, found {n}'

    # ---- logo: one wordmark everywhere (brand/), "FyndMyTrip" not "FyndMyTrip (Master)"
    # when it is copied or read out, bigger on desktop
    s = sub_once(s, "return(0,U.jsx)(`img`,{src:n?.logo_url||r,alt:n?.name||`FyndMyTrip`,className:t})}function Vf(){",
                 "return(0,U.jsx)(`img`,{src:n?.logo_url||r,alt:fmtCleanBN(n?.name)||`FyndMyTrip`,className:`fmt-logo `+(t||``),draggable:!1})}function Vf(){",
                 'logo alt')
    # brand name: main returns the raw name; PR #49 already strips "(Master)" itself
    if "function Vf(){let{data:e}=Pf();return e?.name||`FyndMyTrip`}" in s:
        s = sub_once(s, "function Vf(){let{data:e}=Pf();return e?.name||`FyndMyTrip`}",
                     "function Vf(){let{data:e}=Pf();return fmtCleanBN(e?.name)||`FyndMyTrip`}", 'brand name')
    else:
        assert 'function Vf(){let{data:e}=Pf();return String(e?.name||`FyndMyTrip`).replace(/\\s*\\((master|default)\\)' in s, 'brand name: unknown Vf'
    s = sub_once(s, "children:(0,U.jsx)(Bf,{className:`h-8 w-auto`}", "children:(0,U.jsx)(Bf,{className:`fmt-logo-head h-8 w-auto`}", 'header logo')

    # ---- insurance: end date not before the start date
    s = sub_once(s, '(0,U.jsx)(Y,{id:`insurance-trip-end`,label:`End date`,type:`date`,value:a,',
                 '(0,U.jsx)(Y,{id:`insurance-trip-end`,label:`End date`,type:`date`,min:r,value:a,', 'insurance end min')
    return s


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    if MARK in s:
        print('search UX patch already applied')
        return
    for need in ('function fmtH(', '/* fyndmytrip premium UI layer', 'function fmtBusRet('):
        assert need in s, f'{need} missing: run the earlier layers first'
    s = patch_bundle(s)

    css = (HERE / 'search_ux.css').read_text(encoding='utf-8')
    css_name = f'fmt-search-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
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
    print(f'search UX patch applied: {new_main} {css_name}')


if __name__ == '__main__':
    main()
