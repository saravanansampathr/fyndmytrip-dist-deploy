#!/usr/bin/env python3
"""Holiday & group pricing for the compiled portal (frontend/).

Run by tools/build_portal.sh after the admin studio patch (uses helpers
from the admin settings, phase 2 and accounts patches). Adds:
  - /holiday-pricing: holiday package prices (fixed, month-wise, seasonal,
    fixed departures), price changes and history; group pricing slabs for
    every service, with a calculator;
  - the package page: prices for the chosen date, price by month,
    departures with seats, group offers and the group saving;
  - group booking requests for every service (not only flights), with a
    suggested price and price-line quotes.
Usage: python3 tools/holiday-pricing/patch_holiday_pricing.py <frontend_dir>
"""
import hashlib
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = pathlib.Path(sys.argv[1])


def sub_once(s, old, new):
    assert s.count(old) == 1, (s.count(old), old[:100])
    return s.replace(old, new, 1)


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')

    s = sub_once(s, 'function Use(){', (HERE / 'holiday_pricing.src.js').read_text(encoding='utf-8').strip() + '\nfunction Use(){')
    # Route + menu entry.
    s = sub_once(s, "(0,U.jsx)(H,{path:`/accounts`,element:(0,U.jsx)(FmtAccountsPage,{})})",
                 "(0,U.jsx)(H,{path:`/accounts`,element:(0,U.jsx)(FmtAccountsPage,{})}),(0,U.jsx)(H,{path:`/holiday-pricing`,element:(0,U.jsx)(FmtHolidayPricingPage,{})})")
    s = sub_once(s, "{to:`/admin/holiday-packages`,label:`Manage packages (DMC)`,icon:`🗺`,roles:[`super_admin`,`staff`,`partner_admin`]}",
                 "{to:`/admin/holiday-packages`,label:`Manage packages (DMC)`,icon:`🗺`,roles:[`super_admin`,`staff`,`partner_admin`]},{to:`/holiday-pricing`,label:`Holiday & group pricing`,icon:`💹`,roles:[`super_admin`,`staff`,`partner_admin`,`agent`]}")

    # Package page: package and quote follow the chosen travel date.
    s = sub_once(s, "let S=zi({queryKey:[`package`,e],queryFn:()=>CY(e),enabled:!!e})",
                 "let S=zi({queryKey:[`package`,e,o],queryFn:async()=>(await K.get(`/packages/${e}`,{params:o?{travel_date:o}:{}})).data.data,enabled:!!e,placeholderData:p=>p})")
    s = sub_once(s, "fmtQ=zi({queryKey:[`package-quote`,e,i.filter(t=>t.name.trim()).map(t=>t.occupancy_type).join()],queryFn:async()=>{let{data:r}=await K.post(`/packages/${e}/quote`,{travelers:",
                 "fmtQ=zi({queryKey:[`package-quote`,e,o,i.filter(t=>t.name.trim()).map(t=>t.occupancy_type).join()],queryFn:async()=>{let{data:r}=await K.post(`/packages/${e}/quote`,{travel_date:o||void 0,travelers:")
    s = sub_once(s, "(0,U.jsx)(`div`,{className:`text-xs text-slate-400`,children:`Starts from`}),(0,U.jsxs)(`div`,{className:`text-2xl font-bold text-brand-navy`,children:[`₹`,B.sell_price]}),(0,U.jsx)(`div`,{className:`text-xs text-slate-400`,children:`per person, GST excluded`})]}),",
                 "(0,U.jsx)(`div`,{className:`text-xs text-slate-400`,children:o?`Price on ${fmtHpDate(o)}`:`Starts from`}),(0,U.jsxs)(`div`,{className:`text-2xl font-bold text-brand-navy`,\"data-testid\":`package-price`,children:[`₹`,o?B.sell_price:(B.from_price??B.sell_price)]}),(0,U.jsx)(`div`,{className:`text-xs text-slate-400`,children:`per person, GST excluded`})]}),(0,U.jsx)(FmtHolidayDatePricing,{pkg:B,date:o,setDate:s,quote:fmtQ.data}),")

    # Group requests: any service.
    s = sub_once(s, "[T,E]=(0,x.useState)(``),[D,O]=(0,x.useState)(null),k=W({mutationFn:()=>sse({trip_type:n,origin:i.toUpperCase(),destination:o.toUpperCase(),",
                 "[T,E]=(0,x.useState)(``),[D,O]=(0,x.useState)(null),[fmtGm,fmtGmS]=(0,x.useState)(`flight`),[fmtGp,fmtGpS]=(0,x.useState)(``),k=W({mutationFn:()=>sse({module:fmtGm,product_ref:fmtGp||void 0,trip_type:n,origin:fmtGm===`flight`?i.toUpperCase():i||void 0,destination:fmtGm===`flight`?o.toUpperCase():o,")
    s = sub_once(s, "children:`Request a group booking`}),(0,U.jsxs)(`form`,{onSubmit:A,className:`space-y-4`,children:[",
                 "children:`Request a group booking`}),(0,U.jsxs)(`form`,{onSubmit:A,className:`space-y-4`,children:[(0,U.jsx)(FmtGroupModulePicker,{module:fmtGm,setModule:fmtGmS,product:fmtGp,setProduct:fmtGpS}),")
    s = sub_once(s, "(0,U.jsx)(Y,{id:`origin`,label:`Origin (IATA code)`,value:i,onChange:e=>a(e.target.value),maxLength:3,required:!0}),(0,U.jsx)(Y,{id:`destination`,label:`Destination (IATA code)`,value:o,onChange:e=>s(e.target.value),maxLength:3,required:!0})",
                 "(0,U.jsx)(Y,{id:`origin`,label:fmtGm===`flight`?`Origin (IATA code)`:`From (city / place)`,value:i,onChange:e=>a(e.target.value),maxLength:fmtGm===`flight`?3:100,required:fmtGm===`flight`}),(0,U.jsx)(Y,{id:`destination`,label:fmtGm===`flight`?`Destination (IATA code)`:fmtGm===`visa`?`Country`:`Destination`,value:o,onChange:e=>s(e.target.value),maxLength:fmtGm===`flight`?3:100,required:!0})")
    # Trip type and return date only matter for flights and buses; cabin
    # class only for flights. Other services: an optional end date.
    T = "(fmtGm===`flight`||fmtGm===`bus`)"
    s = sub_once(s, "trip_type:n,origin:fmtGm", "trip_type:" + T + "?n:`one_way`,origin:fmtGm")
    s = sub_once(s, "return_date:n===`round_trip`?u:void 0,passenger_count:Number(f)",
                 "return_date:(n===`round_trip`||!" + T + ")&&u?u:void 0,passenger_count:Number(f)")
    s = sub_once(s, "if(n===`round_trip`&&!u){O(`Return date is required for a round trip.`);return}",
                 "if(" + T + "&&n===`round_trip`&&!u){O(`Return date is required for a round trip.`);return}")
    s = sub_once(s, "(0,U.jsx)(`div`,{className:`flex gap-2`,children:[`one_way`,`round_trip`].map(e=>(0,U.jsx)(`button`,{type:`button`,onClick:()=>r(e),",
                 T + "&&(0,U.jsx)(`div`,{className:`flex gap-2`,children:[`one_way`,`round_trip`].map(e=>(0,U.jsx)(`button`,{type:`button`,onClick:()=>r(e),")
    s = sub_once(s, "n===`round_trip`&&(0,U.jsx)(Y,{id:`return_date`,label:`Return date`,type:`date`,value:u,onChange:e=>d(e.target.value),required:!0})",
                 "(n===`round_trip`||!" + T + ")&&(0,U.jsx)(Y,{id:`return_date`,label:" + T + "?`Return date`:`End date (optional)`,type:`date`,value:u,onChange:e=>d(e.target.value),required:" + T + "})")
    s = sub_once(s, "label:`Passengers (10 minimum)`", "label:fmtGm===`flight`?`Passengers (10 minimum)`:`Travellers (10 minimum)`")
    s = sub_once(s, "onChange:e=>p(e.target.value),required:!0}),(0,U.jsxs)(`div`,{className:`space-y-1`,children:[(0,U.jsx)(`label`,{className:`block text-sm font-medium text-slate-700`,children:`Cabin class`})",
                 "onChange:e=>p(e.target.value),required:!0}),fmtGm===`flight`&&(0,U.jsxs)(`div`,{className:`space-y-1`,children:[(0,U.jsx)(`label`,{className:`block text-sm font-medium text-slate-700`,children:`Cabin class`})")
    s = sub_once(s, "O(`Group bookings are for 10 or more passengers — for fewer, book directly through flight search.`)",
                 "O(`Group bookings are for 10 or more travellers — for fewer, book directly.`)")
    s = sub_once(s, "(0,U.jsxs)(`td`,{className:`py-2 pr-3 font-medium text-slate-800`,children:[e.origin,` → `,e.destination]})",
                 "(0,U.jsxs)(`td`,{className:`py-2 pr-3 font-medium text-slate-800`,children:[e.summary??`${e.origin} → ${e.destination}`]})")
    s = sub_once(s, "(0,U.jsxs)(`h2`,{className:`text-lg font-semibold text-brand-navy`,children:[g.origin,` → `,g.destination,",
                 "(0,U.jsxs)(`h2`,{className:`text-lg font-semibold text-brand-navy`,children:[g.summary??`${g.origin} → ${g.destination}`,")
    s = sub_once(s, "(0,U.jsx)(Jp,{message:a}),g.status===`pending_quote`&&t&&(0,U.jsx)(bse,{groupBookingId:e,onDone:d,onError:o})",
                 "(0,U.jsx)(FmtGroupExtras,{g}),(0,U.jsx)(Jp,{message:a}),g.status===`pending_quote`&&t&&(0,U.jsx)(FmtGroupQuoteForm,{g,onDone:d,onError:o})")
    s = sub_once(s, "`For 10+ passengers on one flight where you'd rather our team negotiate a group fare than book instantly at the listed price.`",
                 "`For 10+ travellers on flights, buses, holiday packages, visas and more, when you'd like our team to give you a group price.`")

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
    print('holiday pricing patch applied:', new_main)


if __name__ == '__main__':
    main()
