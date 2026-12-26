#!/usr/bin/env python3
"""Search forms like the big OTAs (Saravanan, Dec 25 2026), for the compiled portal:

- /hotels: one Rooms & guests tile that opens rooms with adults, children and each child's
  age, add room 2+ (FmtRoomsPicker). Search and checkout send room_occupancy; rooms and guests
  follow it. Older saved searches and links (rooms + guests) still fill the card.
- /cabs: One way / Round trip / Multi-stop / Airport above the card, with pickup time, return
  date and time, stops on the way, airport direction (FmtCabTrip). Search and checkout send the
  trip; the results line says which trip it is.
- /cruises: Travellers becomes adults, children and infants (FmtPaxMix); the cruise line
  picker was already there (tools/cruise-search).
- /holidays: trip length, hotel stars and adults / children / infants beside the search box; the
  package page starts with one traveller row per adult, child and infant picked there.

Insurance dates of birth (tools/holiday-desk), bus round trip and flight route-first round
trip (tools/search-ux) and the 201 visa countries (tools/visa-list) were already on the site.

Runs after tools/cruise-search and tools/visa-fees in tools/build_portal.sh:
    python3 tools/search-forms/patch_search_forms.py <built frontend dir>
"""
import hashlib
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip search forms layer'


def region(s, start, end):
    a = s.index(start)
    b = s.index(end, a)
    return a, b


def sub_in(s, start, end, old, new, label):
    """Replace old (once) between the markers start..end only."""
    a, b = region(s, start, end)
    part = s[a:b]
    n = part.count(old)
    assert n == 1, f'{label}: expected 1, found {n}'
    return s[:a] + part.replace(old, new) + s[b:]


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    if MARK in s:
        print('search forms patch already applied')
        return
    for need in ('function fmtH(', 'function FmtTripType(', 'function FmtCruiseForm(', 'function fmtPaxFmt('):
        assert need in s, f'{need} missing: run the earlier layers first'

    src = (HERE / 'search_forms.src.js').read_text(encoding='utf-8').strip()
    s = s.replace('function Use(){', src + '\nfunction Use(){', 1)

    # ---- hotels (search page zre, checkout qre) ----
    H0, H1 = 'function zre(){', 'async function Bre('
    s = sub_in(s, H0, H1, '[y,b]=(0,x.useState)(G7),', '[y,b]=(0,x.useState)(G7),[fmtRm,fmtSetRm]=(0,x.useState)(()=>[{adults:2,children:0,ages:[]}]),', 'hotel rooms state')
    s = sub_in(s, H0, H1, 'function A(e){e.preventDefault(),k({city:a,check_in_date:s,check_out_date:l,rooms:d,guests:p})}',
               'function A(e){e.preventDefault();let fm=fmtRoomsMissingAge(fmtRm);if(fm){C(fm);return}k({city:a,check_in_date:s,check_out_date:l,...fmtRoomsBody(fmtRm)})}', 'hotel submit')
    s = sub_in(s, H0, H1, 'function j(e){let t=e;o(t.city),c(t.check_in_date),u(t.check_out_date),f(t.rooms??1),m(t.guests??1),k(t)}',
               'function j(e){let t=e,fr=fmtRoomsFrom(t);o(t.city),c(t.check_in_date),u(t.check_out_date),fmtSetRm(fr),f(fr.length),m(fmtRoomGuests(fr)),k(t.room_occupancy?t:{...t,...fmtRoomsBody(fr)})}', 'hotel restore')
    old_tile = ('(0,U.jsxs)(`div`,{className:`grid grid-cols-2 gap-3`,children:[(0,U.jsx)(Y,{id:`hotel-rooms`,label:`Rooms`,type:`number`,min:1,max:r,value:d,onChange:e=>f(Math.max(1,Math.min(r,Number(e.target.value)||1)))}),'
                '(0,U.jsx)(Y,{id:`hotel-guests`,label:`Guests`,type:`number`,min:1,max:i,value:p,onChange:e=>m(Math.max(1,Math.min(i,Number(e.target.value)||1)))})]})')
    s = sub_in(s, H0, H1, old_tile, 'fmtH(FmtRoomsPicker,{rooms:fmtRm,maxRooms:r,maxGuests:i,onChange:v=>{fmtSetRm(v),f(v.length),m(fmtRoomGuests(v)),C(null)}})', 'hotel rooms tile')
    s = sub_in(s, H0, H1, 'p-3 lg:w-56`,children:[(0,U.jsx)(`div`,{className:`mb-2 text-xs font-semibold uppercase tracking-wide text-slate-400`,children:`Rooms & guests`})',
               'p-3 lg:w-64`,children:[(0,U.jsx)(`div`,{className:`mb-2 text-xs font-semibold uppercase tracking-wide text-slate-400`,children:`Rooms & guests`})', 'hotel tile width')
    s = sub_in(s, H0, H1, 'rooms:h.rooms,guests:h.guests};sessionStorage.setItem(`fmt.hotel.checkout.offer`',
               'rooms:h.rooms,guests:h.guests,room_occupancy:h.room_occupancy||void 0};sessionStorage.setItem(`fmt.hotel.checkout.offer`', 'hotel checkout state')
    s = s.replace('check_in_date:de,check_out_date:fe,rooms:me,contact_email:S',
                  'check_in_date:de,check_out_date:fe,rooms:me,...(i.room_occupancy?{room_occupancy:i.room_occupancy}:{}),contact_email:S', 1)
    assert 'rooms:me,...(i.room_occupancy' in s, 'hotel hold'

    # ---- cabs (search page iie, checkout lie) ----
    C0, C1 = 'function iie(){', 'function cie('
    s = sub_in(s, C0, C1, '{recent:y,recordSearch:b}=M5(`cab`),', '{recent:y,recordSearch:b}=M5(`cab`),[fmtCt,fmtSetCt]=(0,x.useState)(fmtCabDefault),', 'cab trip state')
    s = sub_in(s, C0, C1, 'function T(e){e.preventDefault(),w({origin:t,destination:r,travel_date:a,passengers:s})}',
               'function T(e){e.preventDefault();let ce=fmtCabCheck(fmtCt,a);if(ce){g(ce);return}w({origin:t,destination:r,travel_date:a,passengers:s,...fmtCabBody(fmtCt)})}', 'cab submit')
    s = sub_in(s, C0, C1, 'function E(e){let t=e;n(t.origin),i(t.destination),o(t.travel_date),c(t.passengers??1),w(t)}',
               'function E(e){let t=e;n(t.origin),i(t.destination),o(t.travel_date),c(t.passengers??1),fmtSetCt(fmtCabFrom(t)),w(t)}', 'cab restore')
    s = sub_in(s, C0, C1, 'b(`${t.origin} → ${t.destination} · ${t.travel_date}`,t)',
               'b(`${t.origin} → ${t.destination} · ${t.travel_date}${t.trip_type&&t.trip_type!==`one_way`?` · `+fmtCabLabel(t):``}`,t)', 'cab recent label')
    s = sub_in(s, C0, C1, 'travelDate:l.travel_date,passengers:s};sessionStorage.setItem(`fmt.cab.checkout.offer`',
               'travelDate:l.travel_date,passengers:s,trip:l.trip?fmtCabBody(fmtCabFrom(l.trip)):void 0};sessionStorage.setItem(`fmt.cab.checkout.offer`', 'cab checkout state')
    s = sub_in(s, C0, C1, '(0,U.jsxs)(`form`,{onSubmit:T,className:`space-y-4`,children:[',
               '(0,U.jsxs)(`form`,{onSubmit:T,className:`space-y-4`,children:[fmtH(FmtCabTrip,{trip:fmtCt,set:v=>{fmtSetCt(v),g(null)},date:a}),', 'cab trip block')
    s = sub_in(s, C0, C1, 'l.origin,` → `,l.destination,` · `,fmtPaxFmt(l.travel_date)]',
               'l.origin,` → `,l.destination,` · `,fmtPaxFmt(l.travel_date),l.trip&&l.trip.trip_type!==`one_way`?` · `+fmtCabLabel(l.trip):``]', 'cab results line')
    s = sub_in(s, 'function lie(){', 'return(0,U.jsxs)(`div`,{className:`space-y-6`', 'travel_date:ie,contact_email:y,contact_phone:S,passengers:e})',
               'travel_date:ie,...(n.trip||{}),contact_email:y,contact_phone:S,passengers:e})', 'cab hold')

    # ---- cruises: adults, children, infants (our own card, tools/cruise-search) ----
    R0, R1 = 'function FmtCruiseForm(', 'function Use(){'
    s = sub_in(s, R0, R1, 'let[dest,setDest]=x.useState(`Chennai`),', 'let[fmtMix,setFmtMix]=x.useState(()=>({adults:+travellers>1?+travellers:2,children:0,infants:0})),[dest,setDest]=x.useState(`Chennai`),', 'cruise mix state')
    s = sub_in(s, R0, R1, 'onSearch({destination:known?known.city:d,sail_month:month,...(nights?{nights}:{}),...(line?{cruise_line:line}:{}),travellers})',
               'onSearch({destination:known?known.city:d,sail_month:month,...(nights?{nights}:{}),...(line?{cruise_line:line}:{}),travellers:fmtMixTotal(fmtMix),adults:fmtMix.adults,children:fmtMix.children,infants:fmtMix.infants})', 'cruise submit')
    old_trav = ("tile(`lg:w-32`,`Travellers`,`cruise-travellers`,`Travellers`,fmtH(`input`,{id:`cruise-travellers`,type:`number`,min:1,max:12,value:travellers,"
                "onChange:e=>setTravellers(Math.max(1,Math.min(12,Number(e.target.value)||1))),className:`w-full rounded-md border border-slate-300 px-3 py-2 text-sm shadow-sm focus:border-brand-teal focus:outline-none focus:ring-1 focus:ring-brand-teal`}))")
    s = sub_in(s, R0, R1, old_trav,
               "fmtH(`div`,{className:`rounded-lg border border-slate-200 bg-slate-50 p-3 lg:w-60`},fmtH(`div`,{className:`mb-2 text-xs font-semibold uppercase tracking-wide text-slate-400`},`Travellers`),"
               "fmtH(FmtPaxMix,{value:fmtMix,max:12,tid:`cruise-pax`,onChange:v=>{setFmtMix(v),setTravellers(fmtMixTotal(v))}}))", 'cruise travellers tile')
    s = sub_in(s, R0, R1, 'x.useEffect(()=>{if(!last||!last.destination)return;setDest(last.destination);',
               'x.useEffect(()=>{if(!last||!last.destination)return;last.adults&&setFmtMix({adults:+last.adults,children:+last.children||0,infants:+last.infants||0});setDest(last.destination);', 'cruise restore')

    # ---- holidays list: trip length, hotel stars, travellers ----
    L0, L1 = 'function Bse(){', 'function y(e){n(e),i(``)}'
    s = sub_in(s, L0, L1, '[hdW,setHdW]=(0,x.useState)(',
               '[fmtHn,fmtSetHn]=(0,x.useState)(()=>e.get(`nights`)||``),[fmtHs,fmtSetHs]=(0,x.useState)(()=>e.get(`hotel_category`)||``),[fmtHp,fmtSetHp]=(0,x.useState)(fmtHolPaxLoad),[hdW,setHdW]=(0,x.useState)(', 'holiday state')
    s = sub_in(s, L0, L1, 'month:hdW.month||void 0},fmtPk=', 'month:hdW.month||void 0,nights:fmtHn||void 0,hotel_category:fmtHs||void 0},fmtPk=', 'holiday query')
    s = sub_in(s, L0, 'children:`All package types`', '(0,U.jsx)(FmtApHolSearch,{value:d,onChange:f}),',
               '(0,U.jsx)(FmtApHolSearch,{value:d,onChange:f}),...FmtHolExtra({nights:fmtHn,setNights:fmtSetHn,stars:fmtHs,setStars:fmtSetHs,pax:fmtHp,setPax:v=>{fmtSetHp(v),fmtHolPaxSave(v)}}),', 'holiday controls')

    # ---- holiday package page: traveller rows from the travellers picked on the list ----
    n = s.count('[fmtHolNew()]),[o,s]=(0,x.useState)(``)')
    assert n == 1, f'holiday package travellers: expected 1, found {n}'
    s = s.replace('[fmtHolNew()]),[o,s]=(0,x.useState)(``)', '[...fmtHolFromPax()]),[o,s]=(0,x.useState)(``)')

    css = (HERE / 'search_forms.css').read_text(encoding='utf-8')
    css_name = f'fmt-search-forms-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
    (assets / css_name).write_text(css, encoding='utf-8')
    (assets / main_name).write_text(s, encoding='utf-8')
    html = html.replace('</head>', f'    <link rel="stylesheet" href="/assets/{css_name}">\n  </head>', 1)
    html_p.write_text(html, encoding='utf-8')
    print(f'search forms patch applied: {css_name} (bundle renamed at the end of the build)')


if __name__ == '__main__':
    main()
