#!/usr/bin/env python3
"""Traveller rules layer for the compiled portal: date-of-birth limits per
adult/child/infant on flights, DOB for holiday children/infants, insurance
traveller DOB + passport for overseas cover, a passport expiry at least
6 months after the LAST travel date, and an inline message under any date
field typed out of range. Rules match backend/app/Support/TravellerRules.php.

Runs after service-pages in tools/build_portal.sh:
    python3 tools/pax-rules/patch_pax_rules.py <built frontend dir>
Every anchor is asserted, so a changed bundle fails loudly.
"""
import hashlib
import re
import shutil
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip traveller rules layer'


def sub_once(s, old, new, label=None):
    n = s.count(old)
    assert n == 1, f'{label or old[:80]!r}: expected 1, found {n}'
    return s.replace(old, new)


def sub_between(s, start, end, new, label):
    """Replace the text from `start` up to and including the first `end` after it."""
    assert s.count(start) == 1, f'{label}: start found {s.count(start)}x'
    i = s.index(start)
    j = s.index(end, i)
    assert j - i < 6000, f'{label}: span too long ({j - i})'
    return s[:i] + new + s[j + len(end):]



def sub_after(s, anchor, old, new, label):
    """Replace the first `old` that follows the unique `anchor`."""
    assert s.count(anchor) == 1, f'{label}: anchor found {s.count(anchor)}x'
    i = s.index(anchor)
    j = s.index(old, i)
    assert j - i < 20000, f'{label}: too far ({j - i})'
    return s[:j] + new + s[j + len(old):]


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    if MARK in s:
        print('pax rules patch already applied')
        return
    src = (HERE / 'pax_rules.src.js').read_text(encoding='utf-8').strip() + '\n' + (HERE / 'bus_return.src.js').read_text(encoding='utf-8').strip()
    s = sub_once(s, '\nfunction Use(){', '\n' + src + '\nfunction Use(){')

    # 1. Every portal input: DOB never today/future, passport issue not future,
    #    inline message when a typed date is out of range.
    s = sub_once(s, 'function Y({label:e,id:t,...n}){return(0,U.jsxs)(`div`,{className:`space-y-1`,children:[',
                 'function Y(p){return(0,U.jsx)(FmtPaxInput,p)}function Yold({label:e,id:t,...n}){return(0,U.jsxs)(`div`,{className:`space-y-1`,children:[')

    # 1b. Child and infant flight passengers start as "Master" (adults "Mr").
    s = sub_once(s, 'function E7(e=`adult`){let t=e===`infant`?`Master`:`Mr`;',
                 'function E7(e=`adult`){let t=e===`adult`?`Mr`:`Master`;')

    # 2. Flight passengers: DOB window per adult/child/infant, expiry min =
    #    last travel date + 6 months, checked before the fare is held.
    s = sub_once(s, '(0,U.jsx)(Y,{id:`dob-${t}`,label:`Date of birth`,type:`date`,value:e.dob,',
                 '(0,U.jsx)(Y,{id:`dob-${t}`,label:`Date of birth`,type:`date`,...fmtPaxDobProps(e.passenger_type,Te.travelDate,Ee.travelDate,N),value:e.dob,')
    s = sub_once(s, '(0,U.jsx)(Y,{id:`passport-expiry-${t}`,label:`Passport expiry date`,type:`date`,',
                 '(0,U.jsx)(Y,{id:`passport-expiry-${t}`,label:`Passport expiry date *`,type:`date`,min:fmtPaxMinExpiry(Ee.travelDate),')
    s = sub_once(s, 'N&&(0,U.jsx)(`p`,{className:`text-xs text-amber-600`,children:`International travel: passport must stay valid for at least 6 months after the travel date, not just today.`})',
                 'N&&(0,U.jsx)(FmtPaxPassportNote,{last:Ee.travelDate,what:Ce.length>1?`last flight date`:`travel date`})')
    s = sub_once(s, 'c(`Enter first and last name for every passenger.`);return}',
                 'c(`Enter first and last name for every passenger.`);return}{let fpe=fmtPaxCheck(j,Te.travelDate,Ee.travelDate,N);if(fpe){c(fpe);return}}')

    # 3. Insurance: DOB per traveller; overseas cover needs passport details.
    s = sub_after(s, 'let{offer:re,destination:ie,tripStartDate:B,tripEndDate:ae}=n', 'w.map((e,t)=>(0,U.jsx)(`div`,{className:`grid grid-cols-1 gap-3 border-t border-slate-100 pt-4 first:border-none first:pt-0`,children:(0,U.jsx)(Y,{id:`passenger-name-${t}`,label:`Traveller ${t+1} · Name`,value:e.name,onChange:e=>N(t,{name:e.target.value})})},t))',
                 'w.map((e,t)=>(0,U.jsx)(FmtInsTraveller,{p:e,i:t,set:N,overseas:fmtPaxOverseas(ie),end:ae},t))', 'insurance rows')
    s = sub_after(s, 'let{offer:re,destination:ie,tripStartDate:B,tripEndDate:ae}=n', 'o(`Enter a name for every traveller.`);return}let e=w.map(e=>({name:e.name.trim()}));',
                 'o(`Enter a name for every traveller.`);return}{let fpe=fmtInsCheck(w,fmtPaxOverseas(ie),ae);if(fpe){o(fpe);return}}let e=w.map(e=>fmtInsPayload(e,fmtPaxOverseas(ie)));', 'insurance check')

    # 4. Holidays: DOB for each child/infant, age checked on the travel date.
    s = sub_once(s, "children:i.map((e,t)=>(0,U.jsxs)(`div`,{className:`flex gap-1`,children:[(0,U.jsx)(`input`,{placeholder:`Full name`,value:e.name,onChange:e=>ne(t,{name:e.target.value})",
                 "children:i.map((e,t)=>(0,U.jsxs)(`div`,{className:`flex flex-wrap gap-1`,children:[(0,U.jsx)(`input`,{placeholder:`Full name`,value:e.name,onChange:e=>ne(t,{name:e.target.value})")
    s = sub_once(s, 'i.length>1&&(0,U.jsx)(`button`,{type:`button`,onClick:()=>re(t),className:`text-xs text-red-600`,children:`✕`})]},t))',
                 'i.length>1&&(0,U.jsx)(`button`,{type:`button`,onClick:()=>re(t),className:`text-xs text-red-600`,children:`✕`}),(0,U.jsx)(FmtHolDob,{t:e,i:t,set:ne,date:o})]},t))')
    s = sub_once(s, 'if(i.filter(e=>e.name.trim()).length===0){h(`Add at least one traveler.`);return}',
                 'if(i.filter(e=>e.name.trim()).length===0){h(`Add at least one traveler.`);return}{let fpe=fmtHolPaxProblem(i,o);if(fpe){h(fpe);return}}')
    n = s.count('travelers:i.filter(e=>e.name.trim())}')
    assert n == 2, f'holiday payloads: {n}'
    s = s.replace('travelers:i.filter(e=>e.name.trim())}', 'travelers:i.filter(e=>e.name.trim()).map(e=>/^child|infant/.test(e.occupancy_type)?e:{...e,dob:void 0})}')

    # 5. Bus round trip: return date, onward/return tabs, return step after paying.
    s = sub_once(s, 'function _7(p){return(0,U.jsx)(FmtStepper,p)}', 'function _7(p){return(0,U.jsxs)(U.Fragment,{children:[(0,U.jsx)(FmtStepper,p),(0,U.jsx)(FmtBusReturnCta,p)]})}')
    s = sub_once(s, '[o,s]=(0,x.useState)(()=>B7(3)),[c,l]=(0,x.useState)(null),',
                 '[o,s]=(0,x.useState)(()=>B7(3)),[fmtRet,fmtRetS]=(0,x.useState)(()=>fmtBusLeg0()===`return`?fmtBusRet()?.departure_date||``:``),[fmtLeg,fmtLegS]=(0,x.useState)(fmtBusLeg0),[c,l]=(0,x.useState)(null),')
    s = sub_once(s, 'function O(e){e.preventDefault(),D({origin:n,destination:i,departure_date:o})}',
                 'function O(e){e.preventDefault();if(fmtRet&&fmtRet<o){h(`Return date must be on or after the travel date.`);return}fmtBusPlan(n,i,o,fmtRet),fmtLegS(`onward`),D({origin:n,destination:i,departure_date:o})}'
                 'function fmtOnLeg(k,a){fmtLegS(k);try{sessionStorage.setItem(`fmt.bus.leg`,k)}catch{}y(null),D({origin:a.origin,destination:a.destination,departure_date:a.departure_date})}')
    s = sub_once(s, '(0,U.jsx)(Y,{id:`bus-departure-date`,label:`Travel date`,type:`date`,value:o,onChange:e=>s(e.target.value)})]})',
                 '(0,U.jsx)(Y,{id:`bus-departure-date`,label:`Travel date`,type:`date`,value:o,onChange:e=>s(e.target.value)}),(0,U.jsx)(`div`,{className:`mt-2`,children:(0,U.jsx)(Y,{id:`bus-return-date`,label:`Return date (optional)`,type:`date`,min:o,value:fmtRet,onChange:e=>fmtRetS(e.target.value)})})]})')
    s = sub_once(s, '(0,U.jsxs)(`div`,{className:`space-y-3`,children:[(0,U.jsxs)(`div`,{className:`flex items-center justify-between`,children:[(0,U.jsxs)(`p`,{className:`text-sm text-slate-500`,children:[A.length,` of `,c.offers.length,` bus`',
                 '(0,U.jsxs)(`div`,{className:`space-y-3`,children:[(0,U.jsx)(FmtBusLegs,{leg:fmtLeg,onLeg:fmtOnLeg,busy:T.isPending}),(0,U.jsxs)(`div`,{className:`flex items-center justify-between`,children:[(0,U.jsxs)(`p`,{className:`text-sm text-slate-500`,children:[A.length,` of `,c.offers.length,` bus`')
    s = sub_once(s, "sessionStorage.setItem(`fmt.bus.checkout.offer`,JSON.stringify(n)),e(`/buses/checkout`,{state:n})",
                 "sessionStorage.setItem(`fmt.bus.checkout.offer`,JSON.stringify(n)),sessionStorage.setItem(`fmt.bus.leg`,fmtBusRet()?fmtLeg:`onward`),e(`/buses/checkout`,{state:n})")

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
    html_p.write_text(html.replace(main_name, new_main), encoding='utf-8')
    print(f'pax rules patch applied: {new_main}')


if __name__ == '__main__':
    main()
