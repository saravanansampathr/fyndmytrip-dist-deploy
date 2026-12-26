#!/usr/bin/env python3
"""Journey UX layer for the compiled portal (Dec 2026, after Saravanan asked for the best
public journey "by comparing the competitor", and to "check the existing and add the
missing in filters, sort ... like connecting airports and multiple options"):

- Flight results: a new filter panel like the leading OTAs (popular filters, stops with the
  lowest price, departure/arrival time tiles, price, airlines with lowest price and "Only",
  nearby airports, duration and layover length, layover airports, fare type, flight number
  search), quick filter chips and removable applied-filter tags above the list, and an
  offers strip with the storefront's active coupon codes.
- Flight checkout: a full itinerary (timeline, layovers, baggage, meal, cancellation),
  "Good to know" notes, a clearer fare line, and a coupon picker at review.

Runs after tools/search-ux in tools/build_portal.sh:
    python3 tools/journey-ux/patch_journey_ux.py <built frontend dir>
Every anchor is asserted, so a changed bundle fails loudly.
"""
import hashlib
import json
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip journey UX layer'
NEW_AIRPORTS = [
    {'code': 'HDO', 'name': 'Hindon Airport', 'city': 'Ghaziabad (Delhi NCR)', 'country': 'India'},
    {'code': 'DXN', 'name': 'Noida International Airport', 'city': 'Jewar (Delhi NCR)', 'country': 'India'},
    {'code': 'NMI', 'name': 'Navi Mumbai International Airport', 'city': 'Navi Mumbai', 'country': 'India'},
    {'code': 'GOX', 'name': 'Manohar International Airport', 'city': 'Mopa (Goa)', 'country': 'India'},
]

CITY_NAMES = {'MAA': 'Chennai', 'BLR': 'Bengaluru', 'TRV': 'Thiruvananthapuram', 'IXE': 'Mangaluru', 'IXM': 'Madurai',
              'CJB': 'Coimbatore', 'PNQ': 'Pune', 'GOI': 'Goa (Dabolim)', 'VTZ': 'Visakhapatnam', 'BDQ': 'Vadodara'}


def sub_once(s, old, new, label=None):
    n = s.count(old)
    assert n == 1, f'{label or old[:80]!r}: expected 1, found {n}'
    return s.replace(old, new)


def sub_between(s, start, end, new, label):
    assert s.count(start) == 1, f'{label}: start found {s.count(start)}x'
    i = s.index(start)
    j = s.index(end, i)
    assert j - i < 4000, f'{label}: span too long ({j - i})'
    return s[:i] + new + s[j + len(end):]


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    if MARK in s:
        print('journey UX patch already applied')
        return
    for need in ('function fmtH(', 'function FmtSortTabs(', 'function FmtDateStrip('):
        assert need in s, f'{need} missing: run the earlier layers first'

    src = (HERE / 'journey_ux.src.js').read_text(encoding='utf-8').strip()
    s = sub_once(s, 'function Use(){', src + '\nfunction Use(){')

    # 1. Flight filters: extra keys in the defaults, extra checks, the new panel.
    s = sub_once(s, 'var v5={airlines:[],stopBuckets:[],refundableOnly:!1,maxPrice:null,maxDurationMinutes:null,connectingAirports:[],departureWindows:[],arrivalWindows:[]}',
                 'var v5={airlines:[],stopBuckets:[],refundableOnly:!1,maxPrice:null,maxDurationMinutes:null,connectingAirports:[],departureWindows:[],arrivalWindows:[],depSlots:[],arrSlots:[],bagOnly:!1,mealOnly:!1,fares:[],fromAirports:[],toAirports:[],maxLayover:null,sameDay:!1,q:``}',
                 'flight filter defaults')
    s = sub_once(s, 'function b5(e,t){if(t.airlines.length>0', 'function b5(e,t){if(!fxExtra(e,t))return!1;if(t.airlines.length>0', 'flight filter match')
    # Arrival time filter: the flight's final arrival, not the first leg's (connections).
    s = sub_once(s, 'if(t.arrivalWindows.length>0){let n=new Date(e.segments[0].arrival_at).getHours();',
                 'if(t.arrivalWindows.length>0){let n=new Date(e.segments[e.segments.length-1].arrival_at).getHours();', 'arrival filter last leg')
    s = sub_once(s, 'function x5({offers:e,filters:t,onChange:n}){', 'function x5(P){return fmtH(FmtFxFilters,P)}function fxOldFilters({offers:e,filters:t,onChange:n}){', 'flight filter panel')
    # 2. Results: offers strip, then date strip and sort tabs, then quick filters.
    s = sub_once(s, '(0,U.jsx)(FmtDateStrip,{date:oe.departure_date,offers:ce}),(0,U.jsx)(FmtSortTabs,{value:j,onChange:M,offers:ce}),',
                 '(0,U.jsx)(FmtOfferStrip,{module:`flight`}),(0,U.jsx)(FmtDateStrip,{date:oe.departure_date,offers:ce}),(0,U.jsx)(FmtSortTabs,{value:j,onChange:M,offers:ce}),(0,U.jsx)(FmtFxQuick,{offers:oe.offers,filters:k,onChange:A,shown:ce.length}),',
                 'flight results quick filters')
    # 3. Checkout: the full itinerary instead of the one-line trip card.
    s = sub_between(s, 'Ce.map((e,t)=>{let n=e.offer.segments[0];return(0,U.jsxs)(`div`,{className:`flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between',
                    'children:e.offer.fare_basis})]},t)}),', '(0,U.jsx)(FmtFxItin,{legs:Ce,step:a}),', 'flight checkout itinerary')
    s = sub_once(s, '(0,U.jsxs)(`div`,{className:`flex gap-3 pt-2`,children:[(0,U.jsx)(J,{onClick:Me,disabled:le,children:le?`Holding your fare…`:`Continue to seats & extras`})',
                 '(0,U.jsx)(FmtFxInfo,{}),(0,U.jsxs)(`div`,{className:`flex gap-3 pt-2`,children:[(0,U.jsx)(J,{onClick:Me,disabled:le,children:le?`Holding your fare…`:`Continue to seats & extras`})',
                 'flight good to know')
    s = sub_once(s, 'label:n?`Base fare + taxes`:`Fare (estimated)`', 'label:fxFareLabel(n,e,t)', 'flight fare line')
    # 4. Review: coupon picker around the coupon box.
    i = s.index('(0,U.jsxs)(`div`,{className:`flex gap-2`,children:[(0,U.jsx)(`input`,{value:L,onChange:e=>R(e.target.value.toUpperCase()),placeholder:`e.g. FLYFIRST10`')
    end = '`Applying…`:`Apply`})]})'
    j = s.index(end, i) + len(end)
    assert j - i < 1200 and s.count(end) == 1, 'coupon box'
    s = s[:i] + 'fmtH(FmtCouponPicker,{booking:l,module:`flight`,busy:ye.isPending,onPick:c=>{R(c);ye.mutate(c)}},' + s[i:j] + ')' + s[j:]

    # 6. Bus results: offers strip, sort tabs and quick filters above the list.
    s = sub_once(s, '(0,U.jsx)(FmtBusLegs,{leg:fmtLeg,onLeg:fmtOnLeg,busy:T.isPending}),',
                 '(0,U.jsx)(FmtBusLegs,{leg:fmtLeg,onLeg:fmtOnLeg,busy:T.isPending}),(0,U.jsx)(FmtOfferStrip,{module:`bus`}),(0,U.jsx)(FmtSortTabs,{value:u,onChange:d,offers:A}),(0,U.jsx)(FmtBxQuick,{offers:c.offers,filters:f,onChange:p}),',
                 'bus results quick filters')
    # 7. Home: no empty "Featured holiday packages" block when there are none.
    s = sub_once(s, '(0,U.jsxs)(`section`,{children:[(0,U.jsxs)(`div`,{className:`mb-4 flex items-center justify-between`,children:[(0,U.jsx)(`h2`,{className:`text-xl font-bold text-brand-navy`,children:`Featured holiday packages`})',
                 '!k.isLoading&&te.length===0?null:(0,U.jsxs)(`section`,{children:[(0,U.jsxs)(`div`,{className:`mb-4 flex items-center justify-between`,children:[(0,U.jsx)(`h2`,{className:`text-xl font-bold text-brand-navy`,children:`Featured holiday packages`})',
                 'home featured packages')
    # 8. Deals: best code under each flight price, a teaser in the trip summary,
    #    "Complete your trip" on the flight confirmation.
    s = sub_once(s, '(0,U.jsx)(`div`,{className:`text-xs text-slate-400`,children:`per adult`})]})})',
                 '(0,U.jsx)(`div`,{className:`text-xs text-slate-400`,children:`per adult`}),(0,U.jsx)(FxDealHint,{amount:e.gross_amount,module:`flight`})]})})', 'flight card deal')
    s = sub_once(s, 'i,(0,U.jsx)(FmtSummaryTrust,{})]})}function S7(', 'i,!n?.coupon_code&&(0,U.jsx)(FxBestOffer,{amount:s,module:`flight`}),(0,U.jsx)(FmtSummaryTrust,{})]})}function S7(', 'trip summary best offer')
    s = sub_once(s, '(0,U.jsx)(FmtNextSteps,{booking:l,service:`flight`}),', '(0,U.jsx)(FmtNextSteps,{booking:l,service:`flight`}),(0,U.jsx)(FmtFxCross,{legs:Ce,service:`flight`}),', 'flight cross-sell')
    # 9. Hotel results: the offers strip above the list.
    s = sub_once(s, 'fmtH(`div`,{className:`fhx-main`},', 'fmtH(`div`,{className:`fhx-main`},fmtH(FmtOfferStrip,{module:`hotel`}),', 'hotel offers strip')
    # 5. Nearby airports: the newer Delhi, Navi Mumbai and Goa airports.
    s = sub_once(s, '`Include nearby airports (e.g. BOM ⇄ PNQ, GOI ⇄ GOX)`', '`Include nearby airports (e.g. DEL ⇄ HDO / DXN, BOM ⇄ NMI / PNQ, GOI ⇄ GOX)`', 'nearby label')
    s = sub_once(s, '`Include airports close by (BOM ⇄ PNQ, GOI ⇄ GOX) to find cheaper options.`', '`Include airports close by (DEL ⇄ HDO, BOM ⇄ NMI, GOI ⇄ GOX) to find cheaper options.`', 'nearby card')
    ap = ROOT / 'data' / 'airports.json'
    airports = json.loads(ap.read_text(encoding='utf-8'))
    have = {a['code'] for a in airports}
    for a in NEW_AIRPORTS:
        if a['code'] not in have:
            airports.append(a)
    # City names as travellers know them today (shown on flight details and filters).
    for a in airports:
        a['city'] = CITY_NAMES.get(a['code'], a['city'])
    ap.write_text(json.dumps(airports, ensure_ascii=False, separators=(',', ':')), encoding='utf-8')

    # --- write ---------------------------------------------------------------
    css = (HERE / 'journey_ux.css').read_text(encoding='utf-8')
    css_name = f'fmt-journey-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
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
    print(f'journey UX patch applied: {new_main} {css_name}')


if __name__ == '__main__':
    main()
