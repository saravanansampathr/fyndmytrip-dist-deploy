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

    # Insurance abroad: the traveller-rules patch (runs first) draws each
    # traveller's DOB / passport boxes in FmtInsTraveller; add the optional
    # upload above them and send the scan id with the booking.
    s = sub_once(s, "overseas&&i===0&&(0,U.jsx)(`div`,{className:`sm:col-span-2`,children:(0,U.jsx)(FmtPaxPassportNote,{last:end,what:`trip end date`})})]})}",
                 "overseas&&i===0&&(0,U.jsx)(`div`,{className:`sm:col-span-2`,children:(0,U.jsx)(FmtPaxPassportNote,{last:end,what:`trip end date`})}),"
                 "overseas&&(0,U.jsx)(FmtPassportBox,{module:`insurance`,travelDate:end,className:`sm:col-span-2`,title:`Upload passport (optional)`,"
                 "hint:`Cover abroad is issued against your passport. Upload the photo page or PDF and we fill these in for you to check.`,"
                 "onConfirm:(f,s)=>set(i,fmtPpPerson(f,s)),onRemove:()=>set(i,{passport_scan_id:void 0})},`ip-${i}`)]})}")
    s = sub_once(s, "if(p.passport_issue_date)o.passport_issue_date=p.passport_issue_date}return o}",
                 "if(p.passport_issue_date)o.passport_issue_date=p.passport_issue_date;for(let k of[`passport_country`,`nationality`,`passport_scan_id`])p[k]&&(o[k]=p[k])}return o}")

    # Visa applicants: upload per applicant under the name / number row. The
    # applicant card (space-y-1) and its date of birth / issue / expiry boxes
    # come from the traveller-rules patch in holiday_pay.src.js; the upload
    # fills those same boxes.
    s = sub_once(s, "className:`text-xs text-red-600`,children:`✕`})]}),\n(0,U.jsxs)(`div`,{className:`grid grid-cols-3 gap-1`,",
                 "className:`text-xs text-red-600`,children:`✕`})]}),(0,U.jsx)(FmtPassportBox,{module:`visa`,travelDate:date,className:`w-full`,title:`Upload passport (optional)`,"
                 "hint:`We read applicant ${i+1}'s passport and fill in the details for you to check.`,"
                 "onConfirm:(f,s)=>setApps(x2=>x2.map((r,j)=>j===i?{...r,...fmtPpVisa(f,s)}:r)),onRemove:()=>setApps(x2=>x2.map((r,j)=>j===i?{...r,passport_scan_id:void 0}:r))},`vp-${i}`),\n(0,U.jsxs)(`div`,{className:`grid grid-cols-3 gap-1`,")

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
