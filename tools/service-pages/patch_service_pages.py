#!/usr/bin/env python3
"""Service pages layer for the compiled portal: one menu (header service links
hide while the page shows the big service tabs), a phone-friendly booking
stepper, a landing page per service (hero artwork, sections from
service_pages.src.js), hotel and bus result cards, the holiday detail hero,
and our own artwork for any photo that fails to load.

Runs LAST in tools/build_portal.sh (needs fmtH from booking-ux and
FmtServiceTabs/FmtRecent from ota-ui):
    python3 tools/service-pages/patch_service_pages.py <built frontend dir>
Every anchor is asserted, so a changed bundle fails loudly.
"""
import hashlib
import json
import re
import shutil
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip service pages layer'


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


def _visa_kind(c):
    """One label for the tile: the visa most travellers get."""
    kinds = [t['kind'] for t in c.get('types', []) if t.get('kind')]
    if kinds:
        for k in ('e-Visa', 'Visa on arrival', 'Sticker visa'):
            if k in kinds:
                return k
    text = ' '.join(c.get('notes', [])).lower()
    if re.search(r'without a visa|visa[- ]free|visa exempt|do not need a visa|don.t need a visa', text):
        return 'Visa-free entry'
    if 'on arrival' in text:
        return 'Visa on arrival'
    return ''


def _visa_pt(c):
    best, label = 1e9, ''
    for t in c.get('types', []):
        pt = t.get('processing') or ''
        m = re.findall(r'\d+', pt)
        if not m:
            continue
        n = int(m[0]) * (7 if 'week' in pt.lower() else 30 if 'month' in pt.lower() else 1) / (24 if re.search(r'hour|hrs', pt, re.I) else 1)
        if n < best:
            best, label = n, pt
    m = re.search(r'(\d+\s*(?:-|to|–)\s*\d+|\d+)\s*(working days?|business days?|days?|hours?|hrs|weeks?|months?)', label, re.I)
    return f'{m.group(1).replace(" ", "")} {m.group(2).lower()}' if m else ''


def visa_places():
    """Every visa country for the Visa page: the curated list (places.py) first,
    then every other country in visa/catalogue.json, with photo credits."""
    sys.path.insert(0, str(HERE / 'visa'))
    from places import PLACES
    from regions import region
    photos = json.loads((HERE / 'visa' / 'photos.json').read_text(encoding='utf-8'))
    choices = json.loads((HERE / 'visa' / 'choices.json').read_text(encoding='utf-8'))
    cat = json.loads((HERE / 'visa' / 'catalogue.json').read_text(encoding='utf-8'))
    out, seen = [], set()

    def row(cc, name, short, place, reg):
        ph, c = photos.get(cc), cat.get(cc, {})
        # Own photos (import_own_photos.py) carry no credit and no landmark
        # caption: the caption came with the old licensed photo of that place.
        own = bool(ph) and ph.get('source') == 'fyndmytrip'
        if own:
            place = ''
        r = {'cc': cc, 'name': name, 'short': short, 'place': place or (choices.get(cc, {}).get('place') if ph and not own else ''),
             'region': reg, 'photo': bool(ph), 'credit': ph['credit'] if ph else None,
             'kind': _visa_kind(c), 'pt': _visa_pt(c), 'info': bool(c)}
        if c.get('name') and c['name'] not in (name, short):
            r['alias'] = c['name']
        return r
    for cc, name, short, place, reg in PLACES:
        out.append(row(cc, name, short, place, reg))
        seen.add(cc)
    for cc in sorted(cat, key=lambda k: cat[k]['name']):
        if cc not in seen:
            out.append(row(cc, cat[cc]['name'], cat[cc]['name'], '', region(cc)))
    return out


def visa_info(dst):
    """Per-country details for the Visa page panel: /visa-info/<cc>.json."""
    cat = json.loads((HERE / 'visa' / 'catalogue.json').read_text(encoding='utf-8'))
    dst.mkdir(parents=True, exist_ok=True)
    for cc, c in cat.items():
        (dst / f'{cc.lower()}.json').write_text(json.dumps({k: c[k] for k in ('name', 'types', 'docs', 'notes')},
                                                           ensure_ascii=False, separators=(',', ':')), encoding='utf-8')


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    if MARK in s:
        print('service pages patch already applied')
        return
    for need in ('function fmtH(', 'function FmtServiceTabs(', 'function fmtLandNow('):
        assert need in s, f'{need} missing: run booking-ux and ota-ui first'

    src = (HERE / 'service_pages.src.js').read_text(encoding='utf-8').strip()
    src = 'var FMT_VISA_PLACES=' + json.dumps(visa_places(), ensure_ascii=False, separators=(',', ':')) + ';\n' + src
    s = sub_once(s, 'function Use(){', src + '\nfunction Use(){')

    # 1. Booking stepper (flights, hotels, buses, cabs, ... checkout).
    s = sub_once(s, 'function _7({steps:e,currentIndex:t}){', 'function _7(p){return(0,U.jsx)(FmtStepper,p)}function _7old({steps:e,currentIndex:t}){')

    # 2. One menu: mark the header rows of service links.
    s = sub_once(s, '(0,U.jsx)(`nav`,{className:`hidden flex-1 items-center justify-center gap-0.5 lg:flex`,children:$f.map(',
                 '(0,U.jsx)(`nav`,{className:`fsp-hnav hidden flex-1 items-center justify-center gap-0.5 lg:flex`,children:$f.map(')
    s = sub_once(s, '(0,U.jsx)(`div`,{className:`grid grid-cols-3 gap-2`,children:$f.map(',
                 '(0,U.jsx)(`div`,{className:`fsp-mnav grid grid-cols-3 gap-2`,children:$f.map(')
    s = sub_once(s, '(0,U.jsx)(`div`,{className:`flex min-w-0 items-center gap-0.5 overflow-x-auto`,children:$f.map(',
                 '(0,U.jsx)(`div`,{className:`fsp-hnav flex min-w-0 items-center gap-0.5 overflow-x-auto`,children:$f.map(')
    s = sub_once(s, '(0,U.jsx)(FmtServiceTabs,{home:!0})', '(0,U.jsx)(FmtOneMenu,{}),(0,U.jsx)(FmtServiceTabs,{home:!0})')

    # 3. Service page hero + landing sections (every service uses h5).
    s = sub_once(s, 'function h5({title:e,subtitle:t,children:n}){let fmtL=fmtLandNow();fmtL&&(e=fmtL.h1,t=fmtL.lead);return(0,U.jsxs)(`div`,{children:[(0,U.jsxs)(`div`,{className:`rounded-2xl bg-gradient-to-br',
                 'function h5({title:e,subtitle:t,children:n}){let fmtL=fmtLandNow(),fmtK=fmtSvcKey(),fmtC=fmtK&&FMT_SVC_CFG[fmtK];fmtL?(e=fmtL.h1,t=fmtL.lead):fmtC&&(e=fmtC.h1,t=fmtC.lead);return(0,U.jsxs)(`div`,{className:`fsp-h5`,children:[(0,U.jsxs)(`div`,{className:`fsp-hero fsp-hero--${fmtK||`x`} rounded-2xl bg-gradient-to-br')
    s = sub_once(s, '(0,U.jsx)(`h1`,{className:`text-xl font-bold sm:text-2xl`,children:e}),t&&(0,U.jsx)(`p`,{className:`mt-1.5 max-w-2xl text-sm text-white/80`,children:t})]})',
                 '(0,U.jsx)(`h1`,{className:`text-xl font-bold sm:text-2xl`,children:e}),t&&(0,U.jsx)(`p`,{className:`mt-1.5 max-w-2xl text-sm text-white/80`,children:t}),(0,U.jsx)(FmtHeroDeco,{})]})')
    s = sub_once(s, 'n,(0,U.jsx)(FmtRecent,{})]})})]})}', 'n,(0,U.jsx)(FmtRecent,{})]})}),(0,U.jsx)(FmtSvcLanding,{})]})}')

    # 4. Hotel results: one rich card per room offer.
    s = sub_between(s, 'M.map(e=>(0,U.jsxs)(X,{className:`flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between`,children:[(0,U.jsxs)(`div`,{className:`flex-1 space-y-1`,children:[(0,U.jsxs)(`div`,{className:`flex flex-wrap items-center gap-2`,children:[(0,U.jsx)(`span`,{className:`font-semibold text-brand-navy`,children:e.carrier_or_provider}),(0,U.jsx)(`span`,{className:`text-sm text-brand-gold`',
                    'children:`Select`})]})]},e.external_id))',
                    '(0,U.jsx)(FmtResultList,{k:`hotel`,n:M.length,children:M.map(e=>(0,U.jsx)(FmtHotelCard,{o:e,data:h,best:e.external_id===N,fmt:$,margin:w&&h.can_view_margin,onSelect:()=>P(e)},e.external_id))})', 'hotel card')

    # 5. Bus results: card head (operator, times, seats, price).
    s = sub_between(s, '(0,U.jsxs)(`div`,{className:`flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between`,children:[(0,U.jsxs)(`div`,{className:`flex-1 space-y-1`,children:[(0,U.jsxs)(`div`,{className:`flex flex-wrap items-center gap-2`,children:[(0,U.jsx)(`span`,{className:`font-semibold text-brand-navy`,children:e.carrier_or_provider}),e.bus_brand&&',
                    'children:v===e.external_id?`Hide seats`:`View seats`})]})]})',
                    '(0,U.jsx)(FmtBusHead,{o:e,data:c,best:e.external_id===j,fmt:$,margin:g&&c.can_view_margin,open:v===e.external_id,onSeats:()=>P(e),seatLabel:ff[e.seat_type],tm:tY,dur:eY})', 'bus card')

    # 6. Holiday package detail: photo hero with title, facts and what is included.
    s = sub_between(s, '(0,U.jsxs)(`div`,{children:[(0,U.jsxs)(`div`,{className:`flex flex-wrap items-center gap-2`,children:[(0,U.jsxs)(Z,{tone:`teal`,children:[B.duration_nights,`N / `,B.duration_days,`D`]})',
                    '(0,U.jsx)(Hse,{coverImageUrl:B.cover_image_url,media:B.media??[]})',
                    '(0,U.jsx)(FmtPkgHero,{p:B,Gallery:Hse})', 'package hero')

    # 7. Holiday list and visa list: card grid by default, list on request.
    s = sub_between(s, '(0,U.jsx)(`div`,{className:`grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3`,children:v.data?.data.map(e=>(0,U.jsxs)(X,{className:`flex flex-col overflow-hidden !p-0`',
                    'children:`View details`})]})]})]},e.id))})',
                    '(0,U.jsx)(FmtResultList,{k:`holiday`,n:v.data?.data.length||0,total:v.data?.total||0,busy:v.isFetching,more:()=>setHdPg(e=>e+1),children:v.data?.data.map(e=>(0,U.jsx)(FmtPkgCard,{p:e,Link:Mn},e.id))})', 'package list')
    # Every matching package can be listed: "Show more" loads the next 12.
    s = sub_once(s, 'v=zi({queryKey:[`packages`,_],queryFn:()=>xY(1,_)})',
                 'fmtPk=JSON.stringify(_),[hdPg,setHdPg]=(0,x.useState)(1);(0,x.useEffect)(()=>{setHdPg(1)},[fmtPk]);let v=zi({queryKey:[`packages`,_,hdPg],queryFn:()=>xY(1,{..._,per_page:12*hdPg}),placeholderData:e=>e})',
                 'holiday list paging')

    # Holiday search: travel dates / month chips (fixed departures, DMC style).
    s = sub_once(s, ',[p,m]=(0,x.useState)([]);(0,x.useEffect)(()=>{H5().then(m)',
                 ',[p,m]=(0,x.useState)([]),[hdW,setHdW]=(0,x.useState)(()=>({travel_from:e.get(`travel_from`)||``,travel_to:e.get(`travel_to`)||``,month:e.get(`month`)||``}));(0,x.useEffect)(()=>{H5().then(m)',
                 'holiday dates state')
    s = sub_once(s, 'fixed_departure:s?`1`:void 0,sort:l||void 0,q:d||void 0}',
                 'fixed_departure:s?`1`:void 0,sort:l||void 0,q:d||void 0,travel_from:!hdW.month&&hdW.travel_from||void 0,travel_to:!hdW.month&&hdW.travel_to||void 0,month:hdW.month||void 0}',
                 'holiday dates params')
    s = sub_once(s, '(0,U.jsxs)(`label`,{className:`flex w-fit items-center gap-2 text-sm text-slate-600`,children:[(0,U.jsx)(`input`,{type:`checkbox`,checked:s,onChange:e=>c(e.target.checked),className:`rounded border-slate-300 text-brand-teal focus:ring-brand-teal`}),`Fixed departures only`]})',
                 '(0,U.jsx)(FmtHdDates,{w:hdW,set:setHdW,fixed:s,setFixed:c})',
                 'holiday dates bar')
    s = sub_between(s, '(0,U.jsx)(`div`,{className:`grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3`,children:i.data?.data.map(e=>(0,U.jsxs)(X,{className:`space-y-2`',
                    'n===e.id&&(0,U.jsx)(Zse,{product:e})]})]},e.id))})',
                    '(0,U.jsx)(FmtResultList,{k:`visa`,n:i.data?.data.length||0,children:i.data?.data.map(e=>(0,U.jsx)(FmtVisaCard,{p:e,open:n===e.id,onDetails:()=>r(n===e.id?null:e.id),applying:fmtVa===e.id,onApply:()=>fmtVaS(fmtVa===e.id?null:e.id),Apply:FmtVisaApply},e.id))})', 'visa list')

    # Holiday search finds destinations, cities and routes too (the API matches them).
    s = sub_once(s, '(0,U.jsx)(`input`,{placeholder:`Search by name`,value:d,onChange:e=>f(e.target.value),',
                 '(0,U.jsx)(`input`,{placeholder:`Search destination, city or package`,"aria-label":`Search holidays`,value:d,onChange:e=>f(e.target.value),',
                 'holiday search box')

    # --- write ---------------------------------------------------------------
    css = (HERE / 'service_pages.css').read_text(encoding='utf-8')
    css_name = f'fmt-svc-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
    (assets / css_name).write_text(css, encoding='utf-8')
    art = ROOT / 'img' / 'art'
    art.mkdir(parents=True, exist_ok=True)
    # Popular visa photos (tools/service-pages/visa/make_visa_photos.py) and flags. A photo that
    # needs a credit line is never shown (owner, 21 Dec 2026), so it is not shipped either; the
    # tile shows the flag and our artwork instead.
    credited = {cc.lower() for cc, ph in json.loads((HERE / 'visa' / 'photos.json').read_text(encoding='utf-8')).items() if ph.get('credit')}
    for sub, pat in (('img', '*.jpg'), ('flags', '*.svg')):
        dst = ROOT / 'img' / ('visa' if sub == 'img' else 'flags')
        dst.mkdir(parents=True, exist_ok=True)
        for f in (HERE / 'visa' / sub).glob(pat):
            if sub == 'img' and f.stem.replace('-800', '').replace('-480', '') in credited:
                continue
            shutil.copy(f, dst / f.name)
    for f in (HERE / 'art').glob('*.svg'):
        shutil.copy(f, art / f.name)
    visa_info(ROOT / 'visa-info')
    # City landmark drawings (tools/home-polish/make_landmarks.py) as lm-<city>.
    for f in (HERE.parent / 'home-polish' / 'landmarks').glob('*.svg'):
        shutil.copy(f, art / f'lm-{f.name}')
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
    print(f'service pages patch applied: {new_main} {css_name}')


if __name__ == '__main__':
    main()
