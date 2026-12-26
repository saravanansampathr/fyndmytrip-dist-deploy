#!/usr/bin/env python3
"""Results sorting layer for the compiled portal (Dec 19, 2026, Saravanan's rule):

- Every results page (flights, buses, hotels, holidays, cabs, cruises, activities, insurance)
  opens sorted by lowest price first instead of "Relevance".
- Flights: extra sort "Airline: A to Z" (price, departure, arrival and duration were there).
- Buses: extra sorts for departure latest, arrival earliest / latest and operator A to Z.
- Sorting is a header row above the results (Airline, Departure, Duration, Arrival, Price ...):
  click a title to sort by it, click again to flip low-high / high-low; the arrow beside the
  title shows the direction (FmtSortHead). It replaces each page's "Sort by" dropdown.
- Flights: no pages. The first 20 results show, and 20 more appear each time the traveller
  scrolls near the end, until every result is shown (FmtMoreOnScroll).

Runs after tools/holiday-desk in tools/build_portal.sh:
    python3 tools/results-sort/patch_results_sort.py <built frontend dir>
"""
import hashlib
import re
import sys
from pathlib import Path

ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip results sort layer */'

FLIGHT_SORT = 'function F5(e,t){let n=[...e];switch(t){'
BUS_SORT = 'function xre(e,t){let n=[...e];switch(t){'
LAST_ARR = '(o=>new Date((o.segments[o.segments.length-1]||{}).arrival_at).getTime())'
EXTRA_FLIGHT_CASES = (
    'case`airline_desc`:return n.sort((e,t)=>String(t.carrier_or_provider).localeCompare(String(e.carrier_or_provider))'
    '||Number(e.gross_amount)-Number(t.gross_amount));'
    'case`airline_asc`:return n.sort((e,t)=>String(e.carrier_or_provider).localeCompare(String(t.carrier_or_provider))'
    '||Number(e.gross_amount)-Number(t.gross_amount));')
EXTRA_BUS_CASES = (
    'case`departure_desc`:return n.sort((e,t)=>new Date(t.segments[0].departure_at).getTime()-new Date(e.segments[0].departure_at).getTime());'
    f'case`arrival_asc`:return n.sort((e,t)=>{LAST_ARR}(e)-{LAST_ARR}(t));'
    f'case`arrival_desc`:return n.sort((e,t)=>{LAST_ARR}(t)-{LAST_ARR}(e));'
    'case`operator_desc`:return n.sort((e,t)=>String(t.carrier_or_provider).localeCompare(String(e.carrier_or_provider))'
    '||Number(e.gross_amount)-Number(t.gross_amount));'
    'case`operator_asc`:return n.sort((e,t)=>String(e.carrier_or_provider).localeCompare(String(t.carrier_or_provider))'
    '||Number(e.gross_amount)-Number(t.gross_amount));')
FLIGHT_LIST = ('ce.map(e=>(0,U.jsx)(E5,{offer:e,onBook:V,isBestPrice:e.external_id===le,requestedOrigin:oe.origin,'
               'requestedDestination:oe.destination,showMarkup:C.can_view_margin&&F},e.external_id))')
MORE_ON_SCROLL = r'''
function FmtMoreOnScroll({items:items,step:step=20,render:render}){let[n,setN]=(0,x.useState)(step),end=(0,x.useRef)(null);
 (0,x.useEffect)(()=>{setN(step)},[items]);
 (0,x.useEffect)(()=>{let el=end.current;if(!el||n>=items.length||typeof IntersectionObserver===`undefined`)return;
  let io=new IntersectionObserver(es=>{es.some(e=>e.isIntersecting)&&setN(v=>v+step)},{rootMargin:`800px 0px`});io.observe(el);return()=>io.disconnect()},[n,items]);
 return fmtH(x.Fragment,null,items.slice(0,n).map(render),
  n<items.length?fmtH(`div`,{ref:end,className:`fmt-more-scroll`,"data-testid":`fmt-more-scroll`},`Loading more…`)
  :items.length>step&&fmtH(`p`,{className:`fmt-more-end`,"data-testid":`fmt-more-end`},`All ${items.length} results shown`))}
'''
SORT_HEAD = r'''
var FMT_SORT_LABEL={relevance:`Best`,airline:`Airline`,operator:`Operator`,departure:`Departure`,start_time:`Start time`,duration:`Duration`,arrival:`Arrival`,price:`Price`,rating:`Rating`,coverage:`Cover`,nights:`Nights`},
 FMT_SORT_ORDER=[`airline`,`operator`,`departure`,`start_time`,`duration`,`arrival`,`rating`,`coverage`,`nights`,`relevance`,`price`];
function FmtSortHead({value:v,onChange:set,options:opts}){let cols={};
 opts.forEach(k=>{let m=k.match(/^(.*?)(?:_(asc|desc))?$/),f=m[1];(cols[f]=cols[f]||{})[m[2]||`one`]=k});
 let keys=Object.keys(cols).sort((a,b)=>FMT_SORT_ORDER.indexOf(a)-FMT_SORT_ORDER.indexOf(b));
 return fmtH(`div`,{className:`fmt-sorthead`,role:`group`,"aria-label":`Sort results`,"data-testid":`fmt-sort-head`},fmtH(`span`,{className:`fmt-sorthead-t`},`Sort by`),
  keys.map(f=>{let c=cols[f],on=Object.values(c).includes(v),dir=v===c.desc?`desc`:v===c.asc?`asc`:null,
   next=c.one||(on?(dir===`asc`&&c.desc?c.desc:c.asc||c.desc):(c.asc||c.desc));
   return fmtH(`button`,{key:f,type:`button`,className:`fmt-sorthead-b${on?` is-on`:``}`,"aria-pressed":on,"data-sort":f,onClick:()=>set(next),
    title:dir?`${FMT_SORT_LABEL[f]||f}: ${dir===`asc`?`low to high`:`high to low`}`:`Sort by ${FMT_SORT_LABEL[f]||f}`},
    FMT_SORT_LABEL[f]||f,fmtH(`span`,{className:`fmt-sorthead-a${dir?``:` is-idle`}`,"aria-hidden":`true`},dir===`asc`?`↑`:dir===`desc`?`↓`:c.one?(c.one.endsWith(`_desc`)?`↓`:`↑`):`↕`))}))}
'''
SELECT_RE = re.compile(r'\(0,U\.jsxs\)\(`select`,\{value:([\w$]+),onChange:e=>([\w$]+)\(e\.target\.value\),className:`[^`]*`,'
                       r'children:\[((?:\(0,U\.jsx\)\(`option`,\{value:`[a-z_]+`,children:`[^`]*`\}\),?)+)\]\}\)')
OPT = '(0,U.jsx)(`option`,{{value:`{v}`,children:`{t}`}})'
FLIGHT_OPTS_AFTER = 'value:`arrival_desc`,children:`Arrival: latest first`})'
BUS_OPTS_AFTER = 'children:`Departure: earliest first`}),(0,U.jsx)(`option`,{value:`duration_asc`,children:`Duration: shortest first`})'


def sub_once(s, old, new, label):
    n = s.count(old)
    assert n == 1, f'{label}: expected 1, found {n}'
    return s.replace(old, new)


def main():
    assets = ROOT / 'assets'
    html = (ROOT / 'index.html').read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    path = assets / main_name
    s = path.read_text(encoding='utf-8')
    if MARK in s:
        print('results sort patch already applied')
        return

    n = s.count('(0,x.useState)(`relevance`)')
    assert n == 7, f'results pages with a relevance default: {n}'
    s = s.replace('(0,x.useState)(`relevance`)', '(0,x.useState)(`price_asc`)')
    # ... and each new search (and each next leg of a multi-city trip) resets to lowest price too.
    s, n = re.subn(r'(?<=[,(])([A-Za-z_$][\w$]?)\(`relevance`\)', r'\1(`price_asc`)', s)
    assert n == 9, f"sort resets after a search: {n}"

    s = sub_once(s, FLIGHT_SORT, FLIGHT_SORT + EXTRA_FLIGHT_CASES, 'flight sort')
    s = sub_once(s, FLIGHT_OPTS_AFTER, FLIGHT_OPTS_AFTER + ',' + OPT.format(v='airline_asc', t='Airline: A to Z') + ',' + OPT.format(v='airline_desc', t='Airline: Z to A'), 'flight sort options')
    s = sub_once(s, BUS_SORT, BUS_SORT + EXTRA_BUS_CASES, 'bus sort')
    bus_opts = ','.join(OPT.format(v=v, t=t) for v, t in [
        ('departure_desc', 'Departure: latest first'), ('arrival_asc', 'Arrival: earliest first'),
        ('arrival_desc', 'Arrival: latest first'), ('operator_asc', 'Operator: A to Z'), ('operator_desc', 'Operator: Z to A')])
    s = sub_once(s, BUS_OPTS_AFTER, BUS_OPTS_AFTER + ',' + bus_opts, 'bus sort options')

    def head(m):
        values = re.findall(r'value:`([a-z_]+)`', m.group(3))
        if 'price_asc' not in values:
            return m.group(0)
        return 'fmtH(FmtSortHead,{value:%s,onChange:%s,options:%s})' % (m.group(1), m.group(2), '[' + ','.join('`%s`' % v for v in values) + ']')
    s, n = SELECT_RE.subn(head, s)
    assert s.count('fmtH(FmtSortHead,') == 6, f"sort headers: {s.count('fmtH(FmtSortHead,')}"
    s = sub_once(s, 'function Use(){', SORT_HEAD + 'function Use(){', 'sort header')

    flight_items = FLIGHT_LIST[len('ce.map('):-1]
    s = sub_once(s, FLIGHT_LIST, 'fmtH(FmtMoreOnScroll,{items:ce,render:' + flight_items + '})', 'flight list')
    s = sub_once(s, 'function Use(){', MORE_ON_SCROLL + 'function Use(){', 'helpers')

    # New content hash for the main file, and for every chunk that imports it.
    s = MARK + s
    new_main = f'index-{hashlib.sha256(s.encode()).hexdigest()[:8]}.js'
    for chunk in sorted(assets.glob('*.js')):
        if chunk.name == main_name:
            continue
        c = chunk.read_text(encoding='utf-8')
        if main_name in c:
            c = c.replace(main_name, new_main)
            nn = f"{chunk.name.rsplit('-', 1)[0]}-{hashlib.sha256(c.encode()).hexdigest()[:8]}.js"
            (assets / nn).write_text(c, encoding='utf-8')
            chunk.unlink()
            s = s.replace(chunk.name, nn)
    path.unlink()
    (assets / new_main).write_text(s, encoding='utf-8')
    (ROOT / 'index.html').write_text(html.replace(main_name, new_main), encoding='utf-8')
    print(f'results sort patch applied: {new_main}')


if __name__ == '__main__':
    main()
