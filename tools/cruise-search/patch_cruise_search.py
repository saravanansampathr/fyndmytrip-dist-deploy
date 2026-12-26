#!/usr/bin/env python3
"""Cruise search card for the compiled portal (Dec 22, 2026). From Saravanan, with reference
screenshots: the cruise card picks a destination by city, a sail month, the nights and a cruise
line, like the big cruise portals (their fields, not their look).

- /cruises: FmtCruiseForm replaces the port pair + one date form (tools/cruise-search/
  cruise_search.src.js). Destinations, months, nights and cruise lines come from
  GET /cruises/options; POST /cruises/search gets destination + sail_month (+ nights,
  cruise_line), so the results are already narrowed to the four choices.
- Results: each sailing shows its own sail date and route (a month holds sailings on different
  days), the line above the cards says what was searched, and Select books the sailing on its
  own date.
- Recent searches restore the card; older recent searches (port pair + date) still work.

Runs after tools/results-sort in tools/build_portal.sh:
    python3 tools/cruise-search/patch_cruise_search.py <built frontend dir>
"""
import hashlib
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip cruise search card'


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
        print('cruise search patch already applied')
        return
    for need in ('function fmtH(', 'function fmtPaxFmt(', 'async function Eie(e){let{data:t}=await K.post(`/cruises/search`,e);return t.data}'):
        assert need in s, f'{need} missing: run the earlier layers first'

    src = (HERE / 'cruise_search.src.js').read_text(encoding='utf-8').strip()
    s = sub_once(s, 'function Use(){', src + '\nfunction Use(){', 'insert point')

    # Page title / description for search engines.
    s = sub_once(s, "kY(`Cruise Booking — Ocean & River Cruise Itineraries | ${fmtBN()}`,`Search ocean and river cruise itineraries by port and sail date, and book on ${fmtBN()} with secure checkout.`)",
                 "kY(`Cruise Booking — Ocean & River Cruise Itineraries | ${fmtBN()}`,`Search ocean and river cruises by destination, sail month, nights and cruise line, and book on ${fmtBN()} with secure checkout.`)", 'cruise page meta')

    # The search last run (or picked from recent searches) fills the card.
    s = sub_once(s, '{recent:y,recordSearch:b}=M5(`cruise`),',
                 '{recent:y,recordSearch:b}=M5(`cruise`),[fmtCq,fmtSetCq]=(0,x.useState)(null),', 'cruise last search state')
    s = sub_once(s, 'b(`${t.departure_port} → ${t.arrival_port} · ${t.sail_date}`,t)', 'b(fmtCruiseRecentLabel(t),t)', 'cruise recent label')
    s = sub_once(s, 'function E(e){let t=e;n(t.departure_port),i(t.arrival_port),o(t.sail_date),c(t.travellers??1),w(t)}',
                 'function E(e){let t=e;fmtSetCq(t),t.destination||(n(t.departure_port),i(t.arrival_port),o(t.sail_date)),c(t.travellers??1),w(t)}', 'cruise recent restore')

    # The card itself.
    a = s.index('(0,U.jsxs)(`form`,{onSubmit:T,className:`space-y-4`,children:[(0,U.jsxs)(`div`,{className:`flex flex-col gap-3 lg:flex-row lg:items-stretch`,children:[(0,U.jsxs)(`div`,{className:`flex-[2] rounded-lg border border-slate-200 bg-slate-50 p-3`,children:[(0,U.jsx)(`div`,{className:`mb-2 text-xs font-semibold uppercase tracking-wide text-slate-400`,children:`Departure & arrival port`})')
    end_tok = 'children:S.isPending?`Searching…`:`Search sailings`})]})'
    b = s.index(end_tok, a) + len(end_tok)
    assert s.count(end_tok) == 1, 'cruise form end'
    s = s[:a] + 'fmtH(FmtCruiseForm,{busy:S.isPending,last:fmtCq,travellers:s,setTravellers:c,onSearch:e=>{fmtSetCq(e),w(e)}})' + s[b:]
    s = sub_once(s, 'title:`Cruises`,subtitle:`Ocean and river cruise itineraries, by port and sail date.`',
                 'title:`Cruises`,subtitle:`Ocean and river cruises by destination, sail month, nights and cruise line.`', 'cruise subtitle')

    # Results: what was searched, each sailing's own date and route, booked on its own date.
    s = sub_once(s, "` ·`,` `,l.departure_port,` → `,l.arrival_port,` · `,fmtPaxFmt(l.sail_date)]", "` · `,fmtCruiseSummary(l)]", 'cruise results line')
    s = sub_once(s, "children:[e.ship_name,` · `,t?.origin??l.departure_port,` →`,` `,t?.destination??l.arrival_port,` · `,e.nights,` night`,e.nights===1?``:`s`]",
                 "children:[e.ship_name,` · `,e.nights,` night`,e.nights===1?``:`s`,(0,U.jsx)(`span`,{className:`block text-slate-500`,\"data-testid\":`cruise-sailing`,children:fmtCruiseRoute(e,l)})]", 'cruise card route')
    s = sub_once(s, 'let n={offer:t,departurePort:l.departure_port,arrivalPort:l.arrival_port,sailDate:l.sail_date,travellers:s}',
                 'let n={offer:t,departurePort:t.segments?.[0]?.origin??l.departure_port,arrivalPort:t.segments?.[0]?.destination??l.arrival_port,sailDate:t.sail_date||l.sail_date,travellers:s}', 'cruise checkout date')
    s = sub_once(s, '`No sailings found for this route and date. Try another date.`',
                 '`No sailings for these choices. Try another month, any length or all cruise lines.`', 'cruise empty text')

    css = (HERE / 'cruise_search.css').read_text(encoding='utf-8')
    css_name = f'fmt-cruise-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
    (assets / css_name).write_text(css, encoding='utf-8')
    (assets / main_name).write_text(s, encoding='utf-8')
    html = html.replace('</head>', f'    <link rel="stylesheet" href="/assets/{css_name}">\n  </head>', 1)
    html_p.write_text(html, encoding='utf-8')
    print(f'cruise search patch applied: {css_name} (bundle renamed at the end of the build)')


if __name__ == '__main__':
    main()
