#!/usr/bin/env python3
"""Holiday desk layer for the compiled portal (Dec 19, 2026). From Saravanan's review:

- Holiday package page: day-wise itinerary as a timeline with every line of each day shown
  (FmtPkgDays), inclusions and exclusions side by side with icons (FmtPkgIncExc), and
  "Customise this package": add or remove places, more or fewer nights, which lands in the CRM
  as a holiday enquiry for a revised quote (FmtPkgCustomise, POST /packages/{slug}/customise).
- Admin package editor: each day's description is a 3-line box that asks for 2 to 3 lines.
- CRM: Holiday enquiries page (/admin/holiday-enquiries): status, changes asked for, quote, notes.
- Visa products (CRM): visa fee and our service fee, shown to travellers as a split.
- Travel insurance search: each traveller's date of birth (premium by country, days and age).

Runs after tools/approved-ui in tools/build_portal.sh:
    python3 tools/holiday-desk/patch_holiday_desk.py <built frontend dir>
"""
import hashlib
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip holiday desk layer'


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
        print('holiday desk patch already applied')
        return
    for need in ('function fmtH(', 'function FmtPkgHero(', 'function q(', 'function ece('):
        assert need in s, f'{need} missing: run the earlier layers first'

    src = (HERE / 'holiday_desk.src.js').read_text(encoding='utf-8').strip()
    s = sub_once(s, 'function Use(){', src + '\nfunction Use(){')

    # Package page: itinerary, inclusions / exclusions, customise.
    s = sub_once(s, "B.itinerary_days&&B.itinerary_days.length>0&&(0,U.jsxs)(X,{children:[(0,U.jsx)(`h2`,{className:`mb-3 text-lg font-semibold text-brand-navy`,children:`Day-wise itinerary`}),(0,U.jsx)(`div`,{className:`space-y-3`,children:B.itinerary_days.map(e=>(0,U.jsxs)(`div`,{className:`border-l-2 border-brand-teal pl-3`,children:[(0,U.jsxs)(`div`,{className:`text-sm font-semibold text-brand-navy`,children:[`Day `,e.day_number,`: `,e.title]}),e.description&&(0,U.jsx)(`p`,{className:`text-sm text-slate-500`,children:e.description})]},e.id))})]}),",
                 '(0,U.jsx)(FmtPkgDays,{p:B}),', 'itinerary')
    a = "(0,U.jsxs)(`div`,{className:`grid grid-cols-1 gap-4 sm:grid-cols-2`,children:[B.inclusions&&"
    b = "B.exclusions.map((e,t)=>(0,U.jsxs)(`li`,{children:[`✕ `,e]},t))})]})]}),"
    i = s.index(a)
    j = s.index(b, i) + len(b)
    assert s.count(a) == 1 and j - i < 1500, 'inclusions block'
    s = s[:i] + '(0,U.jsx)(FmtPkgIncExc,{p:B}),(0,U.jsx)(FmtPkgCustomise,{p:B}),' + s[j:]
    s = sub_once(s, '(0,U.jsxs)(X,{className:`sticky top-4 space-y-4`,children:[',
                 '(0,U.jsxs)(X,{className:`sticky top-4 space-y-4`,children:[(0,U.jsx)(FmtPkgCustomiseLink,{}),', 'customise link')

    # Admin package editor: a 3-line description per day.
    s = sub_once(s, "(0,U.jsx)(`input`,{className:`col-span-6 rounded-md border border-slate-300 px-2 py-1 text-sm`,placeholder:`Description`,value:e.description,onChange:e=>N(t,{description:e.target.value})})",
                 '(0,U.jsx)(FmtDayDescBox,{value:e.description,onChange:v=>N(t,{description:v})})', 'day description')

    # CRM: holiday enquiries page + menu entry.
    s = sub_once(s, '(0,U.jsx)(H,{path:`/admin/visa-products`,element:(0,U.jsx)(ece,{})})',
                 '(0,U.jsx)(H,{path:`/admin/visa-products`,element:(0,U.jsx)(ece,{})}),(0,U.jsx)(H,{path:`/admin/holiday-enquiries`,element:(0,U.jsx)(FmtHolidayEnquiriesPage,{})})', 'enquiries route')
    s = sub_once(s, '{to:`/admin/holiday-packages`,label:`Manage packages (DMC)`,icon:`🗺`,roles:[`super_admin`,`staff`,`partner_admin`]}',
                 '{to:`/admin/holiday-packages`,label:`Manage packages (DMC)`,icon:`🗺`,roles:[`super_admin`,`staff`,`partner_admin`]},{to:`/admin/holiday-enquiries`,label:`Holiday enquiries`,icon:`📨`,roles:[`super_admin`,`staff`,`partner_admin`]}', 'enquiries menu')

    # Visa products (CRM): visa fee + our service fee.
    s = sub_once(s, 'net_price:e.net_price,markup_percent:e.markup_percent,status:e.status,',
                 'net_price:e.net_price,government_fee:e.government_fee??``,service_fee:e.service_fee??``,markup_percent:e.markup_percent,status:e.status,', 'visa edit load')
    s = sub_once(s, 'if(!e.net_price||Number(e.net_price)<=0){a(`Enter a supplier net price greater than zero.`);return}',
                 'let fhdGov=e.government_fee!==``&&e.government_fee!=null;if(!fhdGov&&(!e.net_price||Number(e.net_price)<=0)){a(`Enter the visa fee, or a supplier net price greater than zero.`);return}', 'visa validation')
    s = sub_once(s, 'O=E>0?(E*(1+D/100)).toFixed(2):null;',
                 'O=e.government_fee!==``&&e.government_fee!=null?null:E>0?(E*(1+D/100)).toFixed(2):null;', 'visa preview')
    grid = "(0,U.jsxs)(`div`,{className:`grid grid-cols-1 gap-3 sm:grid-cols-3`,children:[(0,U.jsx)(Y,{id:`net_price`,label:`Supplier net price (₹)`"
    e0 = s.index('function ece(')
    g = s.index(grid, e0)
    assert g - e0 < 20000, 'visa fee fields'
    s = s[:g] + '(0,U.jsx)(FmtVisaFeeFields,{v:e,set:t}),' + s[g:]

    # Travel insurance: date of birth for each traveller.
    s = sub_once(s, '[a,o]=(0,x.useState)(()=>$7(21)),[s,c]=(0,x.useState)(1),',
                 '[a,o]=(0,x.useState)(()=>$7(21)),[s,c]=(0,x.useState)(1),[fmtDob,setFmtDob]=(0,x.useState)([``]),', 'insurance dob state')
    s = sub_once(s, 'function w(e){e.preventDefault(),C({destination:t,trip_start_date:r,trip_end_date:a,travellers:s})}',
                 'function w(e){if(e.preventDefault(),fmtDob.some(d=>!d)){g(`Enter the date of birth of each traveller: the premium depends on age.`);return}C({destination:t,trip_start_date:r,trip_end_date:a,travellers:fmtDob.length,traveller_dobs:fmtDob})}', 'insurance submit')
    s = sub_once(s, 'c(t.travellers??1),C(t)}',
                 'c(t.travellers??1),setFmtDob(t.traveller_dobs?.length?t.traveller_dobs:Array.from({length:t.travellers??1},()=>``)),C(t)}', 'insurance recent')
    s = sub_once(s, "rounded-lg border border-slate-200 bg-slate-50 p-3 lg:w-40`,children:[(0,U.jsx)(`div`,{className:`mb-2 text-xs font-semibold uppercase tracking-wide text-slate-400`,children:`Travellers`}),(0,U.jsx)(Y,{id:`insurance-travellers`,label:`Travellers`,type:`number`,min:1,max:20,value:s,onChange:e=>c(Math.max(1,Math.min(20,Number(e.target.value)||1)))})",
                 "rounded-lg border border-slate-200 bg-slate-50 p-3 lg:w-80`,children:[(0,U.jsx)(`div`,{className:`mb-2 text-xs font-semibold uppercase tracking-wide text-slate-400`,children:`Travellers`}),(0,U.jsx)(FmtInsTravellers,{dobs:fmtDob,set:e=>{setFmtDob(e),c(e.length)}})", 'insurance travellers box')
    s = sub_once(s, "` (`,l.trip_days,` days)`]",
                 "` (`,l.trip_days,` days)`,l.region?` · ${l.region}`:``,l.traveller_ages?.length?` · age${l.traveller_ages.length>1?`s`:``} ${l.traveller_ages.join(`, `)}`:``]", 'insurance summary')
    s = sub_once(s, 'tripEndDate:l.trip_end_date,travellers:s};', 'tripEndDate:l.trip_end_date,travellers:s,dobs:fmtDob};', 'insurance checkout dobs')

    # Travel insurance: kind of cover (individual, annual multi-trip, family, friends,
    # student) and the country the trip starts from (India by default).
    s = sub_once(s, '[fmtDob,setFmtDob]=(0,x.useState)([``]),',
                 '[fmtDob,setFmtDob]=(0,x.useState)([``]),[fmtPlan,setFmtPlan]=(0,x.useState)(`individual`),[fmtFrom,setFmtFrom]=(0,x.useState)(`India`),', 'insurance plan state')
    s = sub_once(s, 'C({destination:t,trip_start_date:r,trip_end_date:a,travellers:fmtDob.length,traveller_dobs:fmtDob})}',
                 'if((fmtPlan===`family`||fmtPlan===`friends`)&&fmtDob.length<2){g(`A ${fmtInsPlanLabel(fmtPlan).toLowerCase()} policy covers 2 or more travellers: add each traveller in Travellers.`);return}'
                 'C({destination:t,origin_country:fmtFrom.trim()||`India`,plan_type:fmtPlan,trip_start_date:r,trip_end_date:fmtPlan===`annual_multi_trip`?fmtInsYearEnd(r):a,travellers:fmtDob.length,traveller_dobs:fmtDob})}', 'insurance plan submit')
    s = sub_once(s, 'setFmtDob(t.traveller_dobs?.length?t.traveller_dobs:Array.from({length:t.travellers??1},()=>``)),C(t)}',
                 'setFmtDob(t.traveller_dobs?.length?t.traveller_dobs:Array.from({length:t.travellers??1},()=>``)),setFmtPlan(t.plan_type||`individual`),setFmtFrom(t.origin_country||`India`),C(t)}', 'insurance plan recent')
    s = sub_once(s, "(0,U.jsxs)(`form`,{onSubmit:w,className:`space-y-4`,children:[(0,U.jsxs)(`div`,{className:`flex flex-col gap-3 lg:flex-row lg:items-stretch`,children:[(0,U.jsxs)(`div`,{className:`flex-[2] rounded-lg border border-slate-200 bg-slate-50 p-3`,children:[(0,U.jsx)(`div`,{className:`mb-2 text-xs font-semibold uppercase tracking-wide text-slate-400`,children:`Trip destination`}),(0,U.jsx)(Y,{id:`insurance-destination`,label:`Destination country`,value:t,onChange:e=>n(e.target.value)})",
                 "(0,U.jsxs)(`form`,{onSubmit:w,className:`space-y-4`,children:[(0,U.jsx)(FmtInsPlan,{v:fmtPlan,on:k=>{setFmtPlan(k),k===`annual_multi_trip`&&o(fmtInsYearEnd(r))}}),(0,U.jsxs)(`div`,{className:`flex flex-col gap-3 lg:flex-row lg:items-stretch`,children:[(0,U.jsxs)(`div`,{className:`flex-[2] rounded-lg border border-slate-200 bg-slate-50 p-3`,children:[(0,U.jsx)(`div`,{className:`mb-2 text-xs font-semibold uppercase tracking-wide text-slate-400`,children:`Trip`}),(0,U.jsxs)(`div`,{className:`grid grid-cols-2 gap-2`,children:[(0,U.jsx)(Y,{id:`insurance-origin`,label:`From`,value:fmtFrom,onChange:e=>setFmtFrom(e.target.value)}),(0,U.jsx)(Y,{id:`insurance-destination`,label:`Travelling to`,value:t,onChange:e=>n(e.target.value)})]})", 'insurance plan form')
    s = sub_once(s, "l.region?` · ${l.region}`:``,", "l.plan_type&&l.plan_type!==`individual`?` · ${fmtInsPlanLabel(l.plan_type)}`:``,l.region?` · ${l.region}`:``,", 'insurance plan summary')
    s = sub_once(s, 'travellers:s,dobs:fmtDob};', 'travellers:s,dobs:fmtDob,planType:l.plan_type||fmtPlan,originCountry:l.origin_country||fmtFrom};', 'insurance plan to checkout')
    s = sub_once(s, 'let{offer:re,destination:ie,tripStartDate:B,tripEndDate:ae}=n',
                 'let{offer:re,destination:ie,tripStartDate:B,tripEndDate:ae,planType:fmtPT,originCountry:fmtOC}=n', 'insurance checkout plan')
    s = sub_once(s, 'destination:ie,trip_start_date:B,trip_end_date:ae,contact_email:y',
                 'destination:ie,plan_type:fmtPT||void 0,origin_country:fmtOC||void 0,trip_start_date:B,trip_end_date:ae,contact_email:y', 'insurance hold plan')

    css = (HERE / 'holiday_desk.css').read_text(encoding='utf-8')
    css_name = f'fmt-hdesk-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
    (assets / css_name).write_text(css, encoding='utf-8')
    new_main = f'index-{hashlib.sha256(s.encode()).hexdigest()[:8]}.js'
    for chunk in sorted(assets.glob('*.js')):
        if chunk.name == main_name:
            continue
        c = chunk.read_text(encoding='utf-8')
        if main_name in c:
            n2 = c.replace(main_name, new_main)
            base = chunk.name.rsplit('-', 1)[0]
            nn = f'{base}-{hashlib.sha256(n2.encode()).hexdigest()[:8]}.js'
            (assets / nn).write_text(n2, encoding='utf-8')
            chunk.unlink()
            s = s.replace(chunk.name, nn)
    (assets / main_name).unlink()
    (assets / new_main).write_text(s, encoding='utf-8')
    html = html.replace(main_name, new_main)
    html = html.replace('</head>', f'    <link rel="stylesheet" href="/assets/{css_name}">\n  </head>', 1)
    html_p.write_text(html, encoding='utf-8')
    print(f'holiday desk patch applied: {new_main} {css_name}')


if __name__ == '__main__':
    main()
