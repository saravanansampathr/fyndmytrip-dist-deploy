#!/usr/bin/env python3
"""Page fixes found in the page-by-page audit (Dec 2026):

1. Delete buttons that removed a record on one click now ask first
   (markup, commission, cashback, cancellation, payment routes, supplier and
   gateway settings, holiday and visa products, report schedules).
2. The "Boost your brand" marketing kit button is for agents and partners,
   not customers.
3. Amounts shown as raw numbers ("₹500000.00") read "₹5,00,000.00".

Runs in tools/build_portal.sh just before the list kit:
    python3 tools/page-fixes/patch_page_fixes.py <built frontend dir>
Every anchor is counted, so a changed bundle fails loudly.
"""
import hashlib
import re
import sys
from pathlib import Path

ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip page fixes */'

FMT = (MARK + 'function fmtRs(v){if(v==null||v===``)return v??``;let n=Number(v);'
       'return Number.isNaN(n)?String(v):n.toLocaleString(`en-IN`,{minimumFractionDigits:2,maximumFractionDigits:2})}')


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
        print('page fixes already applied')
        return

    # 1. Ask before deleting.
    s, n = re.subn(r'onClick:\(\)=>([A-Za-z_$][\w$]*)\.mutate\(e\.id\),children:`Delete`',
                   r'onClick:()=>{window.confirm(`Delete this record? This cannot be undone.`)&&\1.mutate(e.id)},children:`Delete`', s)
    assert n >= 7, f'delete buttons: expected at least 7, found {n}'
    s = sub_once(s, 'async function B(t){R(t.id),ne(null);try{await zoe(t.id)',
                 'async function B(t){if(!window.confirm(`Remove this report schedule?`))return;R(t.id),ne(null);try{await zoe(t.id)',
                 'report schedule remove')

    # 2. Marketing kit button: not for customers.
    s = sub_once(s, 'function em(){return(0,U.jsxs)(Nn,{to:`/marketing-kit`',
                 FMT + 'function em(){let fmtR=Xs(e=>e.auth.user)?.role;if(fmtR===`customer`)return null;return(0,U.jsxs)(Nn,{to:`/marketing-kit`',
                 'marketing kit button')

    # 3. Raw amounts -> Indian grouping, 2 decimals.
    s, a = re.subn(r'`₹`,([A-Za-z_$][\w$]*(?:\??\.[A-Za-z_$][\w$]*)+)\]', r'`₹`,fmtRs(\1)]', s)
    s, b = re.subn(r'₹\$\{([A-Za-z_$][\w$]*(?:\??\.[A-Za-z_$][\w$]*)+(?:\?\?`[\d.]*`)?)\}', r'₹${fmtRs(\1)}', s)
    assert a >= 15 and b >= 8, f'amounts: {a} jsx, {b} template'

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
    print(f'page fixes applied: {new_main} ({n} delete confirms, {a + b} amounts)')


if __name__ == '__main__':
    main()
