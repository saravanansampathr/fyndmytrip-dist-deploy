#!/usr/bin/env python3
"""Two-part mobile number fields (Dec 29 2026).

  - writes fmt-phone.js (fmt-phone.src.js with dial-table.json filled in) into the web root
  - adds its script tag to index.html and seo/shell.html (portal) or to every
    *.html at the top of a storefront folder, or updates its ?v=
The main bundle is not touched. Safe to re-run.

Usage: python3 tools/phone/patch_phone.py <site_dir> [check]
"""
import hashlib
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
TAG_RE = r'<script src="/?(?:js/)?fmt-phone\.js(\?v=[0-9a-f]+)?" defer></script>'


def build() -> str:
    js = (HERE / 'fmt-phone.src.js').read_text(encoding='utf-8')
    table = (HERE / 'dial-table.json').read_text(encoding='utf-8').strip()
    assert '/*DIAL_TABLE*/[]' in js
    return js.replace('/*DIAL_TABLE*/[]', table)


def main():
    root = pathlib.Path(sys.argv[1])
    check = len(sys.argv) > 2 and sys.argv[2] == 'check'
    js = build()
    ver = hashlib.sha256(js.encode()).hexdigest()[:8]
    portal = (root / 'index.html').exists() and (root / 'assets').is_dir()
    if portal:
        pages = [p for p in (root / 'index.html', root / 'seo' / 'shell.html') if p.exists()]
        src, dest = f'/fmt-phone.js?v={ver}', root / 'fmt-phone.js'
    else:
        pages = sorted(root.glob('*.html'))
        src, dest = f'js/fmt-phone.js?v={ver}', root / 'js' / 'fmt-phone.js'
    tag = f'<script src="{src}" defer></script>'
    out = {}
    for p in pages:
        t = p.read_text(encoding='utf-8')
        if re.search(TAG_RE, t):
            t = re.sub(TAG_RE, tag, t)
        elif '</body>' in t:
            t = t.replace('</body>', f'  {tag}\n</body>', 1)
        else:
            print(f'phone: {p.name} has no </body>: stop and check')
            sys.exit(1)
        out[p] = t
    if check:
        print(f'phone: can apply ({len(pages)} pages)')
        return
    dest.write_text(js, encoding='utf-8')
    for p, t in out.items():
        p.write_text(t, encoding='utf-8')
    print(f'phone layer applied (fmt-phone.js v={ver}; {len(pages)} pages)')


if __name__ == '__main__':
    main()
