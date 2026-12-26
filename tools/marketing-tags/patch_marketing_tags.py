#!/usr/bin/env python3
"""Analytics and ads tags on the compiled portal (frontend/).

Adds fmt-tags.js (built from fmt-tags.src.js) to index.html. It loads the
Google Analytics 4, Tag Manager, Google Ads and Meta Pixel IDs saved in
Admin settings -> Analytics & ads. The app bundle is not changed.
Run by tools/build_portal.sh, or on its own against a deployed portal.
Usage: python3 tools/marketing-tags/patch_marketing_tags.py <frontend_dir>
"""
import hashlib
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent


def add_tag(html: str, ver: str) -> str:
    html = re.sub(r'\s*<script src="/fmt-tags\.js\?v=[0-9a-f]+" defer></script>', '', html)
    m = re.search(r'<script type="module" crossorigin src="/assets/index-[A-Za-z0-9_-]+\.js"></script>', html)
    assert m, 'main bundle tag not found'
    return html[:m.end()] + f'\n    <script src="/fmt-tags.js?v={ver}" defer></script>' + html[m.end():]


def main(root: pathlib.Path) -> None:
    js = (HERE / 'fmt-tags.src.js').read_text(encoding='utf-8')
    (root / 'fmt-tags.js').write_text(js, encoding='utf-8')
    ver = hashlib.sha256(js.encode()).hexdigest()[:8]
    for name in ('index.html', 'seo/shell.html'):
        p = root / name
        if p.exists():
            p.write_text(add_tag(p.read_text(encoding='utf-8'), ver), encoding='utf-8')
            print('marketing-tags patch applied to', name)


if __name__ == '__main__':
    main(pathlib.Path(sys.argv[1]))
