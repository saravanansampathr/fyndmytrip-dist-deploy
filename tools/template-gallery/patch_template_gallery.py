#!/usr/bin/env python3
"""Template gallery for the compiled portal (Dec 23, 2026). From Saravanan:
"Every tenent pick either one, We will show them a available readymade and customisable
templates lets them choose like color, button, font, and CTA all" and "Currently already
developed unable to preview properly, so need a clean preview and easy view".

The old picker embedded the storefront's Theme studio, which only knows the 69 older
storefront designs, so none of the 24 approved templates could be previewed. This layer:

- White-label settings and Platform settings: the template picker becomes a gallery of the
  approved templates (a partner sees its 20; FyndMyTrip's own site all 24). Preview opens
  the real site full screen, on a laptop or a phone, with the partner's name and logo.
  Customise changes colours, font, button shape and the search button text live; "Use this
  template" puts the choice in the form, and Save puts it live, as before.
- /theme-studio becomes the same gallery, preview only ("Template gallery" in the menu).
- Every page: the saved font, button shape and search button text are applied on the
  approved templates (fmtTgUse in FmtApRoot).
- fmt-preview-boot.js (copied to the site root, loaded first on every page) runs only in
  the preview frame (?fmtpv=...).

Runs after tools/visa-fees, before tools/brand-buttons, in tools/build_portal.sh:
    python3 tools/template-gallery/patch_template_gallery.py <built frontend dir>
"""
import hashlib
import re
import shutil
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip template gallery */'
BOOT = 'fmt-preview-boot.js'


def sub_once(s, old, new, label):
    n = s.count(old)
    assert n == 1, f'{label}: expected 1, found {n}'
    return s.replace(old, new)


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    if MARK in s:
        print('template gallery patch already applied')
        return

    # 1. The picker in both settings forms is now the gallery.
    s = sub_once(s, 'function v9(p){return fmtH(FmtStudioPicker,p)}', 'function v9(p){return fmtH(FmtTemplateGallery,p)}', 'picker')
    s = sub_once(s, '(0,U.jsx)(v9,{fmtBrand:{name:s.data?.name,logo_url:a.logo_url},templates:c.data?.templates??[],selectedId:a.template_id,',
                 '(0,U.jsx)(v9,{fmtBrand:{name:s.data?.name,logo_url:a.logo_url,domain:s.data?.custom_domain||(s.data?.subdomain?s.data.subdomain+(c.data?.subdomain_hosting_suffix||``):``)},'
                 'fmtTheme:a.theme,fmtSetTheme:e=>h(`theme`,e),fmtFonts:c.data?.fonts,fmtMaster:s.data?.type===`master`,'
                 'templates:c.data?.templates??[],selectedId:a.template_id,', 'partner settings')
    s = sub_once(s, '(0,U.jsx)(v9,{templates:o.data?.templates??[],selectedId:r.template_id,',
                 '(0,U.jsx)(v9,{fmtMaster:!0,fmtFonts:o.data?.fonts,templates:o.data?.templates??[],selectedId:r.template_id,', 'platform settings')
    # The form keeps the search button text, so Save does not drop it.
    s = sub_once(s, 'button_style:e.theme?.button_style??null}', 'button_style:e.theme?.button_style??null,cta_label:e.theme?.cta_label??null}', 'form theme')

    # 2. /theme-studio is the gallery, preview only.
    s = sub_once(s, '(0,U.jsx)(FmtThemeStudioPage,{})', '(0,U.jsx)(FmtTgStudioPage,{})', 'studio route')
    s = sub_once(s, "{to:`/theme-studio`,label:`Theme studio`,", "{to:`/theme-studio`,label:`Template gallery`,", 'menu label')

    # 3. The saved font, button shape and search button text on every page.
    s = sub_once(s, 'function FmtApRoot(){let q=Pf(),', 'function FmtApRoot(){fmtTgUse();let q=Pf(),', 'apply on every page')

    src = (HERE / 'template_gallery.src.js').read_text(encoding='utf-8')
    s = sub_once(s, 'function Use(){', MARK + '\n' + src + '\nfunction Use(){', 'insert point')

    css = (HERE / 'template_gallery.css').read_text(encoding='utf-8')
    css_name = f'fmt-gallery-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
    for old in assets.glob('fmt-gallery-*.css'):
        old.unlink()
    (assets / css_name).write_text(css, encoding='utf-8')
    (assets / main_name).write_text(s, encoding='utf-8')

    # The preview frame's boot script runs before the app (a classic script ahead of the module).
    shutil.copyfile(HERE / BOOT, ROOT / BOOT)
    assert f'/{BOOT}' not in html
    html = sub_once(html, '<head>', f'<head>\n    <script src="/{BOOT}"></script>', 'boot script')
    html = html.replace('</head>', f'    <link rel="stylesheet" href="/assets/{css_name}">\n  </head>', 1)
    html_p.write_text(html, encoding='utf-8')
    print(f'template gallery patch applied: {css_name}')


if __name__ == '__main__':
    main()
