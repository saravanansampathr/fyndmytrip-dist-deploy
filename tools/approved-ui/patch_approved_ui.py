#!/usr/bin/env python3
"""Approved UI layer for the compiled portal (Dec 2026). Saravanan approved 12 FyndMyTrip
designs (D01-D12) and asked to "use the UI for desktop, app, mobile, b2b as well", with 20+
templates in this style for tenants, the best few kept for FyndMyTrip itself:

- templates.json (make_templates.py): 24 templates, 4 for FyndMyTrip (logo colours) and 20 for
  white-label partners. Each is a set of choices (home layout D01/D04/D11/D02, search card,
  results density, header, footer, B2B shell) plus a palette, never only a recolour.
- Home: the approved hero for the template (FmtApHero), then offers from the live coupon codes,
  destinations (popular routes and live holiday packages), recent searches, the trust strip and,
  only with real store links, the app band (FmtApHomeSections).
- Phones: the D07 bottom bar on public pages (FmtApTabBar).
- B2B dashboard (agents, sub-agents, partner admins): the D10 top - welcome, service shortcuts,
  wallet / credit / markup / commission cards from the live API, recent bookings, quick actions.
- Results keep every filter and sort of the journey and results layers; only density and colours
  follow the template.

Runs last among the UI layers, after tools/results-ux, in tools/build_portal.sh:
    python3 tools/approved-ui/patch_approved_ui.py <built frontend dir>
Every anchor is asserted, so a changed bundle fails loudly.
"""
import hashlib
import json
import shutil
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip approved UI layer'
FONTS = {
    'inter': "'Inter', ui-sans-serif, system-ui, sans-serif",
    'poppins': "'Poppins', 'Inter', ui-sans-serif, system-ui, sans-serif",
    'manrope': "'Manrope', 'Inter', ui-sans-serif, system-ui, sans-serif",
    'quicksand': "'Quicksand', 'Inter', ui-sans-serif, system-ui, sans-serif",
    'lexend': "'Lexend', 'Inter', ui-sans-serif, system-ui, sans-serif",
    'playfair': "'Inter', ui-sans-serif, system-ui, sans-serif",  # body stays Inter; headings below
}


def sub_once(s, old, new, label=None):
    n = s.count(old)
    assert n == 1, f'{label or old[:80]!r}: expected 1, found {n}'
    return s.replace(old, new)


def shade(hex_, t):
    n = int(hex_[1:], 16)
    ch = [(n >> 16) & 255, (n >> 8) & 255, n & 255]
    ch = [round(c + (255 - c) * t) if t >= 0 else round(c * (1 + t)) for c in ch]
    return '#' + ''.join(f'{c:02x}' for c in ch)


def contrast(a, b):
    def lum(h):
        c = [int(h[i:i + 2], 16) / 255 for i in (1, 3, 5)]
        c = [x / 12.92 if x <= 0.03928 else ((x + 0.055) / 1.055) ** 2.4 for x in c]
        return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]
    hi, lo = sorted((lum(a), lum(b)), reverse=True)
    return (hi + 0.05) / (lo + 0.05)


def text_shade(cta):
    # The darker shade is used for links and small text, including on the pale
    # tint of the brand colour (shade(cta, 0.88)), so it must reach 4.5:1 there.
    t = -0.09
    while contrast(shade(cta, t), shade(cta, 0.88)) < 4.5 and t > -0.6:
        t -= 0.01
    return shade(cta, t)


def palette_css(templates):
    out = ['\n/* ---- palettes, one rule per template (generated from templates.json) ---- */']
    for t in templates:
        cta, ink = t['cta'], t['ink']
        cta_d = text_shade(cta)
        v = {
            '--color-brand-teal': cta, '--color-brand-teal-dark': cta_d, '--color-brand-navy': ink,
            # Read through the brand variables, so a partner's own colours (set on <html> by
            # ThemeProvider, or tried in the template gallery) reach every part of the page.
            '--ota-primary': 'var(--color-brand-teal)', '--ota-primary-strong': 'var(--color-brand-teal-dark)', '--ota-ink': 'var(--color-brand-navy)',
            '--frx-pink': 'var(--color-brand-teal)', '--frx-pink-d': 'var(--color-brand-teal-dark)', '--frx-navy': 'var(--color-brand-navy)',
            '--ap-accent': t['accent'], '--ap-bg': t['bg'], '--ap-r': f"{t['radius']}px",
            '--ap-font': FONTS[t['font']],
        }
        out.append(f'html[data-ap="{t["id"]}"]{{' + ';'.join(f'{k}:{val}' for k, val in v.items()) + '}')
        if t['font'] == 'playfair':
            out.append(f'html[data-ap="{t["id"]}"] :is(h1,h2,.ap-hero-promo-t b){{font-family:\'Playfair Display\',Georgia,serif;letter-spacing:0}}')
    return '\n'.join(out) + '\n'


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    if MARK in s:
        print('approved UI patch already applied')
        return
    for need in ('function fmtH(', 'function FmtRecent(', 'function fmtRunSearch(', 'function fmtLandmark(',
                 'function fmtVisaPlace(', 'function FmtFlightCard(', 'var FMT_RECENT_KEY='):
        assert need in s, f'{need} missing: run the earlier layers first'

    templates = json.loads((HERE / 'templates.json').read_text(encoding='utf-8'))
    src = (HERE / 'approved_ui.src.js').read_text(encoding='utf-8').strip()
    # Search-card photos made for FyndMyTrip (tools/approved-ui/svc-photos, see prepare_svc_photos.py).
    svc_dir = HERE / 'svc-photos'
    svc_keys = sorted(p.stem for p in svc_dir.glob('*.jpg') if '-' not in p.stem) if svc_dir.is_dir() else []
    if svc_keys:
        (ROOT / 'img' / 'svc').mkdir(parents=True, exist_ok=True)
        for p in svc_dir.glob('*.jpg'):
            shutil.copyfile(p, ROOT / 'img' / 'svc' / p.name)
    src = src.replace('__FMT_AP_SVC_PHOTOS__', json.dumps(svc_keys))
    keys = ('id', 'name', 'audience', 'ref', 'home', 'search', 'results', 'header', 'footer', 'b2b', 'img', 'font', 'blend')
    src = src.replace('__FMT_AP_TEMPLATES__', json.dumps([{k: t[k] for k in keys if k in t} for t in templates],
        separators=(',', ':')))
    s = sub_once(s, 'function Use(){', src + '\nfunction Use(){')

    # 1. Home hero: the template's approved hero around the same search card.
    s = sub_once(s, '(0,U.jsx)(MY,{eyebrow:`Flights · Hotels · Holidays · Buses & more`',
                 '(0,U.jsx)(FmtApHero,{Base:MY,eyebrow:`Flights · Hotels · Holidays · Buses & more`', 'home hero')
    # 2. Home sections right under the hero.
    s = sub_once(s, '(0,U.jsx)(FmtRecent,{})]})})}),',
                 '(0,U.jsx)(FmtRecent,{})]})})}),(0,U.jsx)(FmtApHomeSections,{coupons:I,packages:ee,routes:sm}),', 'home sections')
    # 3. Root: html attributes for the live template + the phone bottom bar (public and portal shells).
    n = s.count('(0,U.jsx)(FmtBrandSync,{})')
    assert n == 2, f'brand sync mounts: {n}'
    s = s.replace('(0,U.jsx)(FmtBrandSync,{})', '(0,U.jsx)(FmtBrandSync,{}),(0,U.jsx)(FmtApRoot,{})')
    # 4. B2B dashboard: the D10 top above the command center.
    s = sub_once(s, 'fmtH(`section`,{className:`fmt-cc`,"data-testid":`fmt-command-center`},',
                 'fmtH(`section`,{className:`fmt-cc`,"data-testid":`fmt-command-center`},fmtH(FmtApAgentTop,{}),', 'b2b dashboard')

    # 5. Footer: transparent logo for the footer's colour, and the company line under the blurb.
    s = sub_once(s, "(0,U.jsx)(`img`,{src:`/logo.png`,alt:`FyndMyTrip`,className:`h-7 w-auto`}),(0,U.jsx)(`p`,{className:`mt-3 max-w-xs text-sm text-slate-500`,children:`India's all-in-one travel platform — flights, hotels, buses & more, booked in minutes.`})",
                 "(0,U.jsx)(FmtApFootLogo,{}),(0,U.jsx)(`p`,{className:`mt-3 max-w-xs text-sm text-slate-500`,children:`India's all-in-one travel platform — flights, hotels, buses & more, booked in minutes.`}),(0,U.jsx)(FmtApSocial,{links:t})", 'footer brand')

    s = sub_once(s, "(0,U.jsxs)(`div`,{children:[`© `,new Date().getFullYear(),` ${fmtBN()}. All rights reserved.`]})",
                 "(0,U.jsx)(FmtApCopyright,{})", 'footer copyright')

    # 6. Home: class hooks on the theme and quick-link sections, and the join band as two cards.
    s = sub_once(s, "(0,U.jsxs)(`section`,{children:[(0,U.jsxs)(`div`,{className:`mb-4`,children:[(0,U.jsx)(`h2`,{className:`text-xl font-bold text-brand-navy`,children:`Browse holidays by theme`}",
                 "(0,U.jsxs)(`section`,{className:`ap-themes`,children:[(0,U.jsxs)(`div`,{className:`mb-4`,children:[(0,U.jsx)(`h2`,{className:`text-xl font-bold text-brand-navy`,children:`Browse holidays by theme`}", 'themes')
    s = sub_once(s, "(0,U.jsxs)(`section`,{className:u.panel,children:[(0,U.jsx)(`h2`,{className:`mb-1 text-xl font-bold text-brand-navy`,children:`Quick links`})",
                 "(0,U.jsxs)(`section`,{className:u.panel+` ap-ql`,children:[(0,U.jsx)(`h2`,{className:`mb-1 text-xl font-bold text-brand-navy`,children:`Quick links`})", 'quick links')
    a = s.index("!t&&(0,U.jsx)(`section`,{className:`relative overflow-hidden rounded-2xl border border-brand-teal/20")
    end_mark = "children:`Travel agent? Create a free partner account`})]})})"
    b = s.index(end_mark, a) + len(end_mark)
    assert b - a < 3000, 'join band'
    s = s[:a] + "!t&&(0,U.jsx)(FmtApJoin,{})" + s[b:]

    # 7. Visa search: country suggestions as you type, and matching countries with no visa listed yet.
    s = sub_once(s, "(0,U.jsx)(`input`,{placeholder:`Type a destination country (e.g. Thailand)`,value:e,onChange:e=>t(e.target.value),className:`w-full rounded-md border border-slate-300 px-3 py-2 text-sm shadow-sm focus:border-brand-teal focus:outline-none focus:ring-1 focus:ring-brand-teal`})",
                 "(0,U.jsx)(FmtApTypeahead,{placeholder:`Type a destination country (e.g. Thailand)`,value:e,onChange:t,items:fmtApVisaItems(),testid:`visa-typeahead`})", 'visa typeahead')
    s = sub_once(s, "(0,U.jsx)(FmtResultList,{k:`visa`,n:i.data?.data.length||0,",
                 "(0,U.jsx)(FmtApVisaMore,{q:e,have:i.data?.data||[]}),(0,U.jsx)(FmtResultList,{k:`visa`,n:i.data?.data.length||0,", 'visa more')

    # 8. Holiday search: destination suggestions as you type.
    s = sub_once(s, "(0,U.jsx)(`input`,{placeholder:`Search destination, city or package`,\"aria-label\":`Search holidays`,value:d,onChange:e=>f(e.target.value),className:`rounded-md border border-slate-300 px-3 py-2 text-sm shadow-sm focus:border-brand-teal focus:outline-none focus:ring-1 focus:ring-brand-teal`})",
                 "(0,U.jsx)(FmtApHolSearch,{value:d,onChange:f})", 'holiday typeahead')

    # 9. Footer: the old letter/emoji social icons in the bottom row give way to FmtApSocial under the logo.
    s = sub_once(s, "i&&(0,U.jsx)(`div`,{className:`flex items-center gap-2`,children:pm.filter(e=>t?.[e.key]).map(e=>(0,U.jsx)(`a`,{href:t?.[e.key]??void 0,target:`_blank`,rel:`noopener noreferrer`,title:e.label,className:`flex h-8 w-8 items-center justify-center rounded-full border border-slate-200 text-sm text-slate-500 hover:border-brand-teal hover:text-brand-teal-dark`,children:e.icon},e.key))})",
                 "null", 'old social icons')

    # 10. Portal menu: line icons from one set instead of mixed emoji (original icon stays as fallback).
    s = sub_once(s, "${e?`bg-brand-teal text-white`:`text-white/80 hover:bg-white/10`}`,children:[(0,U.jsx)(`span`,{\"aria-hidden\":`true`,children:e.icon}),",
                 "${e?`bg-brand-teal text-white`:`text-white/80 hover:bg-white/10`}`,children:[(0,U.jsx)(FmtApNavIcon,{to:e.to,icon:e.icon}),", 'portal menu icons')

    # --- write ------------------------------------------------------------------------------
    css = (HERE / 'approved_ui.css').read_text(encoding='utf-8') + palette_css(templates)
    css_name = f'fmt-approved-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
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
    (ROOT / 'approved-templates.json').write_text(json.dumps(templates, indent=1) + '\n', encoding='utf-8')
    print(f'approved UI patch applied: {new_main} {css_name}')


if __name__ == '__main__':
    main()
