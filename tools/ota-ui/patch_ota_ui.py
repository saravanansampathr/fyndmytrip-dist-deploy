#!/usr/bin/env python3
"""OTA UI layer for the compiled portal (design system, home hero service
tabs, recent searches, results date strip + sort tabs, why-book strip,
mobile app-shell drawer, stepper label on phones, white-label brand name).

Runs after tools/booking-ux/patch_booking_ux.py (it reuses that layer's
fmtH/fmtBrandInfo helpers). Called by tools/build_portal.sh:
    python3 tools/ota-ui/patch_ota_ui.py <built frontend dir>
Every anchor is asserted, so a changed bundle fails loudly instead of
silently skipping a change.
"""
import hashlib
import re
import shutil
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip OTA UI layer'


def sub_once(s, old, new, label=None):
    n = s.count(old)
    assert n == 1, f'{label or old[:70]!r}: expected 1, found {n}'
    return s.replace(old, new)


# Literals that must keep the platform name (protocol names, admin-only
# platform settings, the fallback itself).
KEEP = ('Signature', 'PRODID', '(Master)', 'own company profile', 'genuinely holds', 'fmt.brand')


def brandify(s):
    """`...FyndMyTrip...` -> `...${fmtBN()}...` in plain template literals."""
    count = 0

    def rep(m):
        nonlocal count
        lit = m.group(0)
        if lit == '`FyndMyTrip`' or any(k in lit for k in KEEP):
            return lit
        # A match with a line break or a JSON key is not a template literal
        # but the code between two literals (e.g. the FMT_SEO page titles);
        # rewriting it would print a literal "${fmtBN()}" in those titles.
        if '\n' in lit or '":"' in lit:
            return lit
        count += lit.count('FyndMyTrip')
        return lit.replace('FyndMyTrip', '${fmtBN()}')
    s = re.sub(r'`[^`$\\]*FyndMyTrip[^`$\\]*`', rep, s)
    return s, count


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    if MARK in s:
        print('OTA UI patch already applied')
        return
    assert 'function fmtH(' in s and 'function fmtBrandInfo(' in s, 'run tools/booking-ux first'

    # White-label: visible "FyndMyTrip" text follows the tenant's name.
    s, n_brand = brandify(s)
    assert n_brand > 40, n_brand

    src = (HERE / 'ota_ui.src.js').read_text(encoding='utf-8').strip()
    s = sub_once(s, 'function Use(){', src + '\nfunction Use(){')

    # 1. App shell: sidebar drawer + top bar on phones/tablets.
    s = sub_once(s, '(0,U.jsxs)(`div`,{className:`flex min-h-screen bg-slate-50`,children:[(0,U.jsxs)(`aside`,{className:`shrink-0 bg-brand-navy text-white flex flex-col sticky top-0 h-screen transition-[width] duration-200 ${i?`',
                 '(0,U.jsxs)(`div`,{className:`flex min-h-screen bg-slate-50 fmt-shell`,children:[(0,U.jsx)(FmtAppBar,{}),(0,U.jsxs)(`aside`,{id:`fmt-side`,className:`fmt-side shrink-0 bg-brand-navy text-white flex flex-col sticky top-0 h-screen transition-[width] duration-200 ${i?`')
    s = sub_once(s, 'children:[(0,U.jsx)($p,{}),(0,U.jsx)(`div`,{className:`mx-auto w-full max-w-6xl px-6 py-8`,children:(0,U.jsx)(Ht,{})',
                 'children:[(0,U.jsx)(FmtBrandSync,{}),(0,U.jsx)($p,{}),(0,U.jsx)(`div`,{className:`mx-auto w-full max-w-6xl px-6 py-8`,children:(0,U.jsx)(Ht,{})')
    s = sub_once(s, 'className:`flex-1`,children:(0,U.jsx)(`div`,{className:`mx-auto max-w-7xl px-4 py-8 sm:px-6`,children:(0,U.jsx)(Ht,{})',
                 'className:`flex-1`,children:(0,U.jsx)(`div`,{className:`mx-auto max-w-7xl px-4 py-8 sm:px-6`,children:[(0,U.jsx)(FmtBrandSync,{}),(0,U.jsx)(Ht,{})]')

    # 2. Home hero: OTA headline, service tabs over the form, recent searches
    #    under it, then the trust strip.
    s = sub_once(s, '(0,U.jsx)(MY,{eyebrow:`India\'s all-in-one travel platform`,title:`Search flights`,subtitle:`Compare live fares and book in minutes — use the menu above for Hotels, Buses, Cabs, Holidays, Cruise, Activities, Insurance and Visa.`,backgroundImageUrl:R,variant:c,children:(0,U.jsx)(XY,{',
                 '(0,U.jsx)(MY,{eyebrow:`Flights · Hotels · Holidays · Buses & more`,title:`Book your next trip at the best fares`,subtitle:`Live fares from airlines, hotels and operators — taxes included, instant confirmation, secure payment.`,backgroundImageUrl:R,variant:c,children:(0,U.jsxs)(x.Fragment,{children:[(0,U.jsx)(FmtServiceTabs,{home:!0}),(0,U.jsx)(XY,{')
    s = sub_once(s, 'onSubmit:F})})}),I.length>0&&(0,U.jsxs)(`section`,{id:`offers`',
                 'onSubmit:F}),(0,U.jsx)(FmtRecent,{})]})})}),(0,U.jsx)(FmtWhyBook,{}),I.length>0&&(0,U.jsxs)(`section`,{id:`offers`')
    # Service pages' hero card (flights, hotels, buses, ...).
    s = sub_once(s, '(0,U.jsx)(`div`,{className:`-mt-10 sm:-mt-11`,children:(0,U.jsx)(`div`,{className:`rounded-2xl bg-white p-5 shadow-xl ring-1 ring-black/5 sm:p-7`,children:n})})',
                 '(0,U.jsx)(`div`,{className:`-mt-10 sm:-mt-11`,children:(0,U.jsxs)(`div`,{className:`ota-search-card rounded-2xl bg-white p-5 shadow-xl ring-1 ring-black/5 sm:p-7`,children:[(0,U.jsx)(FmtSearchSummary,{}),(0,U.jsx)(FmtServiceTabs,{}),n,(0,U.jsx)(FmtRecent,{})]})})')

    # 3. Flight results: date strip + Best/Cheapest/Fastest/Earliest tabs.
    s = sub_once(s, '(0,U.jsxs)(`div`,{className:`flex items-center justify-between`,children:[(0,U.jsxs)(`p`,{className:`text-sm text-slate-500`,children:[ce.length,` of `,oe.offers.length,` flight`',
                 '(0,U.jsx)(FmtDateStrip,{date:oe.departure_date,offers:ce}),(0,U.jsx)(FmtSortTabs,{value:j,onChange:M,offers:ce}),(0,U.jsxs)(`div`,{className:`flex items-center justify-between`,children:[(0,U.jsxs)(`p`,{className:`text-sm text-slate-500`,children:[ce.length,` of `,oe.offers.length,` flight`')

    # 4. Booking stepper: phones show the current step's name.
    s = sub_once(s, '(0,U.jsx)(`span`,{className:`hidden text-sm font-medium sm:inline ${i===`todo`?`text-slate-400`:`text-brand-navy`}`,children:n.label})',
                 '(0,U.jsx)(`span`,{className:`hidden text-sm font-medium sm:inline ${i===`todo`?`text-slate-400`:`text-brand-navy`}${i===`active`?` fmt-step-on`:``}`,children:n.label})')

    # --- write ---------------------------------------------------------------
    css = (HERE / 'ota_ui.css').read_text(encoding='utf-8')
    css_name = f'fmt-ota-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
    (assets / css_name).write_text(css, encoding='utf-8')
    fonts = ROOT / 'fonts'
    fonts.mkdir(exist_ok=True)
    for f in (HERE / 'fonts').iterdir():
        shutil.copy(f, fonts / f.name)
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
    html = html.replace('</head>', f'    <link rel="preload" href="/fonts/inter-latin-wght-normal.woff2" as="font" type="font/woff2" crossorigin>\n'
                                   f'    <link rel="stylesheet" href="/assets/{css_name}">\n  </head>', 1)
    html_p.write_text(html, encoding='utf-8')
    print(f'OTA UI patch applied: {new_main} {css_name} ({n_brand} brand strings)')


if __name__ == '__main__':
    main()
