#!/usr/bin/env python3
"""Partner API keys: test or live, and server addresses (Dec 28 2026).

  - writes fmt-partner-keys.js (from fmt-partner-keys.src.js) into the web root
  - adds its script tag to index.html and seo/shell.html (or updates its ?v=)
The main bundle is not touched. Safe to re-run.

Usage: python3 tools/partner-keys/patch_partner_keys.py <site_dir> [check]
"""
import hashlib
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = pathlib.Path(sys.argv[1])
CHECK = len(sys.argv) > 2 and sys.argv[2] == 'check'
TAG_RE = r'<script src="/fmt-partner-keys\.js(\?v=[0-9a-f]+)?" defer></script>'


def main():
    js = (HERE / 'fmt-partner-keys.src.js').read_text(encoding='utf-8')
    ver = hashlib.sha256(js.encode()).hexdigest()[:8]
    tag = f'<script src="/fmt-partner-keys.js?v={ver}" defer></script>'
    pages = [p for p in (ROOT / 'index.html', ROOT / 'seo' / 'shell.html') if p.exists()]
    out = {}
    for p in pages:
        t = p.read_text(encoding='utf-8')
        if re.search(TAG_RE, t):
            t = re.sub(TAG_RE, tag, t)
        else:
            mod = re.search(r'<script type="module" crossorigin src="/assets/index-[A-Za-z0-9_-]+\.js"></script>', t)
            if not mod:
                print(f'partner keys: {p.name} has no main bundle script tag: stop and check')
                sys.exit(1)
            t = t[:mod.start()] + tag + '\n    ' + t[mod.start():]
        out[p] = t
    if CHECK:
        print(f'partner keys: can apply (pages: {", ".join(p.name for p in pages)})')
        return
    (ROOT / 'fmt-partner-keys.js').write_text(js, encoding='utf-8')
    for p, t in out.items():
        p.write_text(t, encoding='utf-8')
    print(f'partner keys layer applied (fmt-partner-keys.js v={ver}; pages: {", ".join(p.name for p in pages)})')


if __name__ == '__main__':
    main()
