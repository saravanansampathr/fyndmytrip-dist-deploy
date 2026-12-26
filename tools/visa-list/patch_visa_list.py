#!/usr/bin/env python3
"""Visa list for the compiled portal (Dec 22, 2026). From Saravanan: "in visa part still shows
6 visas, but we have more". The /visa results listed only the visas with a price in the CRM.

- /visa results: FmtVisaAll (tools/visa-list/visa_list.src.js) lists every country we help with
  (201): priced visas first, then each other country with our service charge or "fees on
  request" and its details popup. Region chips; the search box narrows the list; more load as
  the visitor scrolls. The count reads "N countries".
- The "Popular visas" section further down the same page listed the same countries again, so it
  goes from the visa page.
- Visas are fetched 100 at a time, so more priced visas show as the team adds them.

Runs after tools/cruise-search in tools/build_portal.sh:
    python3 tools/visa-list/patch_visa_list.py <built frontend dir>
"""
import hashlib
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip visa list: every country'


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
        print('visa list patch already applied')
        return
    for need in ('function FmtVisaTile(', 'function FmtVisaInfo(', 'var FMT_VISA_PLACES=', 'function FmtResultList('):
        assert need in s, f'{need} missing: run the earlier layers first'

    src = (HERE / 'visa_list.src.js').read_text(encoding='utf-8').strip()
    s = sub_once(s, 'function Use(){', src + '\nfunction Use(){', 'insert point')

    s = sub_once(s, 'i=zi({queryKey:[`visa`,e],queryFn:()=>Jse(1,e?{q:e}:{})})',
                 'i=zi({queryKey:[`visa`,e],queryFn:()=>Jse(1,{per_page:100,...(e?{q:e}:{})})})', 'visa fetch 100')
    s = sub_once(s, '(0,U.jsx)(FmtApVisaMore,{q:e,have:i.data?.data||[]}),(0,U.jsx)(FmtResultList,{k:`visa`,n:i.data?.data.length||0,children:i.data?.data.map(e=>(0,U.jsx)(FmtVisaCard,{p:e,open:n===e.id,onDetails:()=>r(n===e.id?null:e.id),applying:fmtVa===e.id,onApply:()=>fmtVaS(fmtVa===e.id?null:e.id),Apply:FmtVisaApply},e.id))}),!i.isLoading&&i.data?.data.length===0&&',
                 '(0,U.jsx)(FmtVisaAll,{q:e,have:i.data?.data||[],loading:i.isLoading,renderCard:e=>(0,U.jsx)(FmtVisaCard,{p:e,open:n===e.id,onDetails:()=>r(n===e.id?null:e.id),applying:fmtVa===e.id,onApply:()=>fmtVaS(fmtVa===e.id?null:e.id),Apply:FmtVisaApply},e.id)}),!1&&',
                 'visa results list')
    s = sub_once(s, 'visa:[`visa`,`visas`]}[k]', 'visa:[`country`,`countries`]}[k]', 'visa count label')
    # The same countries were listed again further down the visa page.
    s, n = re.subn(r"\{type:`visas`,title:`Popular visas`,sub:`[^`]*`\},", '', s)
    assert n == 1, f'popular visas section: {n}'

    css = (HERE / 'visa_list.css').read_text(encoding='utf-8')
    css_name = f'fmt-visalist-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
    (assets / css_name).write_text(css, encoding='utf-8')
    (assets / main_name).write_text(s, encoding='utf-8')
    html = html.replace('</head>', f'    <link rel="stylesheet" href="/assets/{css_name}">\n  </head>', 1)
    html_p.write_text(html, encoding='utf-8')
    print(f'visa list patch applied: {css_name} (bundle renamed at the end of the build)')


if __name__ == '__main__':
    main()
