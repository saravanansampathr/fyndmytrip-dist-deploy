#!/usr/bin/env python3
"""List kit for the compiled portal: S.No, "Showing X-Y of N", money totals,
rows per page 25/50/100/custom, pager, and date/status/user/search filters on
every signed-in table (see list_kit.src.js for the three modes).

Also: the shared Prev/Next pager says "Showing X-Y of N" and hands its page
size and dates to the API, and the Accounting "Bookings" card shows a count,
not rupees.

Runs after the other UI layers in tools/build_portal.sh:
    python3 tools/list-kit/patch_list_kit.py <built frontend dir>
Every anchor is asserted, so a changed bundle fails loudly.
"""
import hashlib
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip list kit'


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
        print('list kit already applied')
        return

    # 1. The kit itself + an axios interceptor on the API client.
    src = (HERE / 'list_kit.src.js').read_text(encoding='utf-8').strip()
    m = re.search(r'var (\w+)=(\w+)\.create\(\{baseURL:`[^`]+/api`,headers:\{Accept:`application/json`\}\}\);', s)
    assert m, 'API client (axios.create) not found'
    client = m.group(1)
    s = sub_once(s, m.group(0), m.group(0) + src + f'\n{client}.interceptors.request.use(function(c){{return window.FMTListKit?window.FMTListKit.request(c):c}});', 'api client')

    # 2. Shared pager: "Showing X-Y of N", registers with the kit (page size + dates).
    i = s.index('function S9({meta:e,onPage:t}){')
    j = s.index('var Coe=[25,50,100]', i)
    old = s[i:j]
    assert 'children:`Prev`' in old and 'children:`Next`' in old, 'shared pager changed'
    buttons = old[old.index('(0,U.jsxs)(`div`,{className:`flex items-center gap-2`'):-len(']})}')]
    new = ('function S9({meta:e,onPage:t}){let n=e.per_page||25,r=e.total?(e.current_page-1)*n+1:0,i=Math.min(e.total,e.current_page*n);'
           'return(0,U.jsxs)(`div`,{ref:a=>{a&&window.FMTListKit&&window.FMTListKit.pager(a,e,t)},className:`mt-3 flex flex-wrap items-center justify-between gap-2 text-xs text-slate-500`,'
           'children:[(0,U.jsx)(`span`,{children:e.total?`Showing ${r.toLocaleString(`en-IN`)}–${i.toLocaleString(`en-IN`)} of ${e.total.toLocaleString(`en-IN`)}`:`No records`}),'
           'e.last_page>1&&' + buttons + ']})}')
    s = s.replace(old, new)

    # 3. Accounting: the Bookings card is a count, not rupees.
    s = sub_once(s, 'function L9({label:e,amount:t,hint:n,tone:r=`neutral`}){', 'function L9({label:e,amount:t,hint:n,tone:r=`neutral`,plain:p}){', 'P&L card')
    s = sub_once(s, 'children:F9(t)}),(0,U.jsx)(`div`,{className:`mt-1 text-xs text-slate-400`,children:n})]})}', 'children:p?t:F9(t)}),(0,U.jsx)(`div`,{className:`mt-1 text-xs text-slate-400`,children:n})]})}', 'P&L card value')
    s = sub_once(s, 'label:`Bookings`,amount:String(ce.bookings_count)', 'label:`Bookings`,plain:!0,amount:Number(ce.bookings_count||0).toLocaleString(`en-IN`)', 'bookings card')

    css = (HERE / 'list_kit.css').read_text(encoding='utf-8')
    css_name = f'fmt-lists-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
    (assets / css_name).write_text(css, encoding='utf-8')
    new_main = f'index-{hashlib.sha256(s.encode()).hexdigest()[:8]}.js'
    for chunk in sorted(assets.glob('*.js')):
        if chunk.name == main_name:
            continue
        c = chunk.read_text(encoding='utf-8')
        if main_name in c:
            # Chunks are cached forever by name: a changed chunk gets a new name.
            c = c.replace(main_name, new_main)
            base = chunk.name.rsplit('-', 1)[0]
            nn = f'{base}-{hashlib.sha256(c.encode()).hexdigest()[:8]}.js'
            (assets / nn).write_text(c, encoding='utf-8')
            chunk.unlink()
            s = s.replace(chunk.name, nn)
    (assets / main_name).unlink()
    (assets / new_main).write_text(s, encoding='utf-8')
    html = html.replace(main_name, new_main)
    html = sub_once(html, '</head>', f'    <link rel="stylesheet" href="/assets/{css_name}">\n  </head>', 'head')
    html_p.write_text(html, encoding='utf-8')
    print(f'list kit applied: {new_main}, {css_name}')


if __name__ == '__main__':
    main()
