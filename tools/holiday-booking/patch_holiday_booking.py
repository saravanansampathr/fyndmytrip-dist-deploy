#!/usr/bin/env python3
"""Holiday package booking form (compiled portal, frontend/).

Run by tools/build_portal.sh after the bot-check patch. On the package page:
  - each traveller gets a type with ages (adult / child with or without bed /
    infant), title, first and last name and gender, not just a full name;
  - the contact phone gets the country-code picker used on the other
    checkouts;
  - prices show as whole rupees with Indian digit grouping (₹32,865).
Usage: python3 tools/holiday-booking/patch_holiday_booking.py <frontend_dir>
"""
import hashlib
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = pathlib.Path(sys.argv[1])


def sub_once(s, old, new):
    assert s.count(old) == 1, (s.count(old), old[:120])
    return s.replace(old, new, 1)


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')

    s = sub_once(s, 'function Use(){', (HERE / 'holiday_booking.src.js').read_text(encoding='utf-8').strip() + '\nfunction Use(){')
    # New travellers start with a title and gender.
    s = sub_once(s, "[{name:``,occupancy_type:`adult_sharing`}]),[o,s]=(0,x.useState)(``),[c,l]=(0,x.useState)(``),[u,d]=(0,x.useState)(``)",
                 "[fmtHolNew()]),[o,s]=(0,x.useState)(``),[c,l]=(0,x.useState)(``),[u,d]=(0,x.useState)(``)")
    s = sub_once(s, "function z(){a(e=>[...e,{name:``,occupancy_type:`adult_sharing`}])}",
                 "function z(){a(e=>[...e,fmtHolNew()])}")
    # Each traveller: type with ages, title, first/last name, gender, DOB for children.
    s = sub_once(s, "children:i.map((e,t)=>(0,U.jsxs)(`div`,{className:`flex flex-wrap gap-1`,children:[(0,U.jsx)(`input`,{placeholder:`Full name`,value:e.name,onChange:e=>ne(t,{name:e.target.value}),className:`flex-1 rounded-md border border-slate-300 px-2 py-1 text-sm`,style:{minWidth:0}}),(0,U.jsx)(`select`,{value:e.occupancy_type,onChange:e=>ne(t,{occupancy_type:e.target.value}),className:`rounded-md border border-slate-300 px-1 py-1 text-xs`,style:{maxWidth:`48%`},children:Object.entries(Cf).map(([e,t])=>(0,U.jsx)(`option`,{value:e,children:t},e))}),i.length>1&&(0,U.jsx)(`button`,{type:`button`,onClick:()=>re(t),className:`text-xs text-red-600`,children:`✕`}),(0,U.jsx)(FmtHolDob,{t:e,i:t,set:ne,date:o})]},t))",
                 "children:i.map((e,t)=>(0,U.jsx)(FmtHolTraveller,{t:e,i:t,set:ne,remove:re,canRemove:i.length>1,date:o},t))")
    s = sub_once(s, "children:`Travelers`}),(0,U.jsx)(`button`,{type:`button`,onClick:z,className:`text-xs font-medium text-brand-teal-dark hover:underline`,children:`+ Add traveler`})",
                 "children:`Travellers`}),(0,U.jsx)(`button`,{type:`button`,onClick:z,className:`text-xs font-medium text-brand-teal-dark hover:underline`,children:`+ Add traveller`})")
    s = sub_once(s, "{let fpe=fmtHolPaxProblem(i,o);if(fpe){h(fpe);return}}",
                 "{let fpe=fmtHolTravProblem(i)||fmtHolPaxProblem(i,o);if(fpe){h(fpe);return}}")
    # Contact: email on its own line, mobile with country code.
    s = sub_once(s, "(0,U.jsxs)(`div`,{className:`grid grid-cols-2 gap-2`,children:[(0,U.jsx)(`input`,{placeholder:T?`Email (used for your booking account)`:`Contact email`,value:c,onChange:e=>l(e.target.value),className:`col-span-1 rounded-md border border-slate-300 px-3 py-2 text-sm shadow-sm focus:border-brand-teal focus:outline-none focus:ring-1 focus:ring-brand-teal`}),(0,U.jsx)(`input`,{placeholder:`Contact phone`,value:u,onChange:e=>d(e.target.value),className:`col-span-1 rounded-md border border-slate-300 px-3 py-2 text-sm shadow-sm focus:border-brand-teal focus:outline-none focus:ring-1 focus:ring-brand-teal`})]})",
                 "(0,U.jsxs)(`div`,{className:`space-y-2`,children:[(0,U.jsx)(`input`,{type:`email`,autoComplete:`email`,placeholder:T?`Email (used for your booking account)`:`Contact email`,value:c,onChange:e=>l(e.target.value),className:`w-full rounded-md border border-slate-300 px-3 py-2 text-sm shadow-sm focus:border-brand-teal focus:outline-none focus:ring-1 focus:ring-brand-teal`}),(0,U.jsx)(U5,{id:`hol-contact-phone`,label:`Mobile number`,value:u,onChange:d})]})")
    # Whole rupees.
    s = sub_once(s, "\"data-testid\":`package-price`,children:[`₹`,o?B.sell_price:(B.from_price??B.sell_price)]",
                 "\"data-testid\":`package-price`,children:[`₹`,fmtHolInr(o?B.sell_price:(B.from_price??B.sell_price))]")
    s = sub_once(s, "children:Cf[e.occupancy_type]}),(0,U.jsx)(`td`,{children:e.age_label??`—`}),(0,U.jsxs)(`td`,{className:`font-medium text-brand-navy`,children:[`₹`,e.sell_price]})",
                 "children:Cf[e.occupancy_type]}),(0,U.jsx)(`td`,{children:e.age_label??`—`}),(0,U.jsxs)(`td`,{className:`font-medium text-brand-navy`,children:[`₹`,fmtHolInr(e.sell_price)]})")
    s = sub_once(s, "children:[`₹`,(fmtQ.data&&i.some(t=>t.name.trim())?Number(fmtQ.data.total_amount):oe).toFixed(2)]",
                 "children:[`₹`,fmtHolInr(fmtQ.data&&i.some(t=>t.name.trim())?Number(fmtQ.data.total_amount):oe)]")

    # Taxes on top, like the suppliers: "+ 5% GST + 2% TCS" by the price, lines before the total.
    s = sub_once(s, "(0,U.jsx)(`div`,{className:`text-xs text-slate-400`,children:`per person, GST excluded`})",
                 "(0,U.jsx)(`div`,{className:`text-xs text-slate-400`,\"data-testid\":`package-tax-note`,children:fmtHolTaxLabel(B)})")
    s = sub_once(s, "(0,U.jsxs)(`div`,{className:`flex items-center justify-between border-t border-slate-100 pt-3`,children:[(0,U.jsx)(`span`,{className:`text-sm text-slate-500`,children:fmtQ.data?`Total payable`:`Estimated total`}),(0,U.jsxs)(`span`,{className:`text-lg font-bold text-brand-navy`,\"data-testid\":`package-total`,children:[`₹`,fmtHolInr(fmtQ.data&&i.some(t=>t.name.trim())?Number(fmtQ.data.total_amount):oe)]})]})",
                 "(0,U.jsx)(FmtHolTaxLines,{pkg:B,q:fmtQ.data&&i.some(t=>t.name.trim())?fmtQ.data:null,est:oe})")

    # Package cards: same "+ 5% GST + 2% TCS" note under the starting price.
    s = sub_once(s, "children:`Starts from`}),(0,U.jsxs)(`div`,{className:`text-lg font-bold text-brand-navy`,children:[`₹`,e.sell_price]})]})",
                 "children:`Starts from`}),(0,U.jsxs)(`div`,{className:`text-lg font-bold text-brand-navy`,children:[`₹`,fmtHolInr(e.sell_price)]}),(0,U.jsx)(`div`,{className:`text-[11px] text-slate-400`,\"data-testid\":`card-tax-note`,children:fmtHolTaxLabel(e)})]})")

    s = sub_once(s, "fmtH(`small`,{},`Starts from`),fmtH(`strong`,{},price),fmtH(`small`,{},`per person`)",
                 "fmtH(`small`,{},`Starts from`),fmtH(`strong`,{},price),fmtH(`small`,{\"data-testid\":`card-tax-note`},fmtHolTaxLabel(p))")

    # Sharp photos: cards and thumbnails load the 800px copy of our photos,
    # big photos the full one.
    s = sub_once(s, "(0,U.jsx)(`img`,{src:i[Math.min(a,i.length-1)].url,alt:i[Math.min(a,i.length-1)].caption??`Package photo`,className:`h-72 w-full rounded-lg object-cover`})",
                 "(0,U.jsx)(`img`,{src:i[Math.min(a,i.length-1)].url,alt:`Package photo`,className:`h-72 w-full rounded-lg object-cover sm:h-96`,...fmtImgSet(i[Math.min(a,i.length-1)].url,`(max-width: 1100px) 100vw, 1100px`)})")
    # Photos that need a credit line are never shown (owner's rule: no credits anywhere).
    s = sub_once(s, "n=t.filter(e=>e.media_type===`image`),r=t.filter(e=>e.media_type===`video`)",
                 "n=t.filter(e=>e.media_type===`image`&&!/^Photo: /.test(e.caption||``)),r=t.filter(e=>e.media_type===`video`)")
    s = sub_once(s, "(0,U.jsx)(`img`,{src:e.url,alt:``,className:`h-full w-full object-cover`})",
                 "(0,U.jsx)(`img`,{src:fmtThumbSrc(e.url),alt:``,loading:`lazy`,className:`h-full w-full object-cover`,onError:t=>{t.currentTarget.src!==e.url&&(t.currentTarget.src=e.url)}})")
    s = sub_once(s, "e.cover_image_url?(0,U.jsx)(`img`,{src:e.cover_image_url,alt:e.name,loading:`lazy`,className:`absolute inset-0 h-full w-full object-cover`})",
                 "e.cover_image_url?(0,U.jsx)(`img`,{src:e.cover_image_url,alt:e.name,loading:`lazy`,className:`absolute inset-0 h-full w-full object-cover`,...fmtImgSet(e.cover_image_url)})")
    s = sub_once(s, "e.image?(0,U.jsx)(`img`,{src:e.image,alt:e.category,loading:`lazy`,",
                 "e.image?(0,U.jsx)(`img`,{src:e.image,alt:e.category,loading:`lazy`,...fmtImgSet(e.image),")
    hero = '{src:r,alt:``,"aria-hidden":`true`,loading:`eager`,'
    assert s.count(hero) >= 1, 'hero image'
    s = s.replace(hero, '{src:r,alt:``,"aria-hidden":`true`,loading:`eager`,...fmtImgSet(r,`(max-width: 1024px) 100vw, 60vw`),')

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
    print(f'holiday booking patch applied: {new_main}')


if __name__ == '__main__':
    main()
