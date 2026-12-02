#!/usr/bin/env python3
"""Passport upload with auto-check for the compiled portal (frontend/).

Run by tools/build_portal.sh after service-pages. Adds passport_portal.src.js
and wires the shared reader (backend/public/ocr/fmt-passport.js) into:
  - international flight travellers (replaces the old photo-only scanner;
    also sends issuing country, nationality and the upload id),
  - travel insurance abroad (optional passport per traveller),
  - visa applicants (prefills name, number, birth date, nationality, dates),
  - a staff page /passport-uploads (platform staff and partner admins).
Usage: python3 tools/passport/patch_passport.py <frontend_dir>
"""
import hashlib
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = pathlib.Path(sys.argv[1])


def sub_once(s, old, new):
    assert s.count(old) == 1, (s.count(old), old[:90])
    return s.replace(old, new, 1)


def sub_in(s, start_marker, old, new, window=60000):
    """Replace `old` once, inside the function that starts at start_marker."""
    a = s.index(start_marker)
    i = s.index(old, a)
    assert i < a + window, old[:80]
    return s[:i] + new + s[i + len(old):]


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')

    # Flights: the new upload + review replaces the photo-only MRZ scanner.
    s = sub_once(s, "N&&(0,U.jsx)(Wne,{onParsed:e=>Ae(t,e)})",
                 "N&&(0,U.jsx)(FmtPassportBox,{module:`flight`,travelDate:Ee.travelDate||Te.travelDate,title:`Upload passport (optional)`,"
                 "hint:`Photo or PDF of the photo page, any country. We read it, fill in this traveller's details and you check them before paying.`,"
                 "onConfirm:(f,s)=>ke(t,fmtPpFlight(f,s)),onRemove:()=>ke(t,{passport_scan_id:void 0})},`pp-${t}`)")
    s = sub_once(s, "passport_expiry_date:e.passport_expiry_date||void 0}))",
                 "passport_expiry_date:e.passport_expiry_date||void 0,passport_country:e.passport_country||void 0,nationality:e.nationality||void 0,passport_scan_id:e.passport_scan_id||void 0}))")

    # Insurance (function wie): optional passport per traveller when the cover is for abroad.
    ins_row = ("w.map((e,t)=>(0,U.jsx)(`div`,{className:`grid grid-cols-1 gap-3 border-t border-slate-100 pt-4 first:border-none first:pt-0`,"
               "children:(0,U.jsx)(Y,{id:`passenger-name-${t}`,label:`Traveller ${t+1} · Name`,value:e.name,onChange:e=>N(t,{name:e.target.value})})},t))")
    s = sub_in(s, 'function wie(){', ins_row,
               "w.map((e,t)=>(0,U.jsxs)(`div`,{className:`grid grid-cols-1 gap-3 border-t border-slate-100 pt-4 first:border-none first:pt-0`,"
               "children:[(0,U.jsx)(Y,{id:`passenger-name-${t}`,label:`Traveller ${t+1} · Name (as on passport)`,value:e.name,onChange:e=>N(t,{name:e.target.value})}),"
               "fmtPpIntl(ie)?(0,U.jsx)(FmtInsPassport,{value:e,index:t,travelDate:B,onChange:p=>N(t,p)},`ip-${t}`):null]},t))")
    s = sub_in(s, 'function wie(){', "let e=w.map(e=>({name:e.name.trim()}));", "let e=w.map(e=>fmtPpInsPax(e));")

    # Visa applicants: upload per applicant under the name / number row.
    s = sub_once(s, "apps.map((a,i)=>(0,U.jsxs)(`div`,{className:`flex gap-1`,children:[",
                 "apps.map((a,i)=>(0,U.jsxs)(`div`,{className:`space-y-1`,children:[(0,U.jsxs)(`div`,{className:`flex gap-1`,children:[")
    s = sub_once(s, "children:`✕`})]},i)),",
                 "children:`✕`})]}),(0,U.jsx)(FmtPassportBox,{module:`visa`,travelDate:date,className:`w-full`,title:`Upload passport (optional)`,"
                 "hint:`We read applicant ${i+1}'s passport and fill in the details for you to check.`,"
                 "onConfirm:(f,s)=>setApps(x2=>x2.map((r,j)=>j===i?{...r,...fmtPpVisa(f,s)}:r)),onRemove:()=>setApps(x2=>x2.map((r,j)=>j===i?{...r,passport_scan_id:void 0}:r))},`vp-${i}`),"
                 "a.passport_expiry_date?(0,U.jsx)(`p`,{className:`text-xs text-slate-500`,\"data-testid\":`visa-pp-${i}`,children:`Passport valid until ${a.passport_expiry_date}${a.date_of_birth?` · born ${a.date_of_birth}`:``}`}):null]},i)),")

    # Staff page.
    s = sub_once(s, 'function Use(){', (HERE / 'passport_portal.src.js').read_text(encoding='utf-8').strip() + '\nfunction Use(){')
    s = sub_once(s, "(0,U.jsx)(H,{path:`/loyalty-programme`,element:(0,U.jsx)(FmtLyPartnerPage,{})})",
                 "(0,U.jsx)(H,{path:`/loyalty-programme`,element:(0,U.jsx)(FmtLyPartnerPage,{})}),(0,U.jsx)(H,{path:`/passport-uploads`,element:(0,U.jsx)(FmtPassportsPage,{})})")
    s = sub_once(s, "{to:`/loyalty-programme`,label:`Loyalty points`,icon:`🎁`,roles:[`partner_admin`]}",
                 "{to:`/loyalty-programme`,label:`Loyalty points`,icon:`🎁`,roles:[`partner_admin`]},{to:`/passport-uploads`,label:`Passport uploads`,icon:`🛂`,roles:[`super_admin`,`staff`,`partner_admin`]}")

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
    print('passport patch applied:', new_main)


if __name__ == '__main__':
    main()
