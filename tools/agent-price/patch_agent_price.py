#!/usr/bin/env python3
"""B2B partner's price to their customer at checkout (Dec 27 2026).

  - writes fmt-agent-price.js (from fmt-agent-price.src.js) into the web root
  - adds its script tag to index.html and seo/shell.html (or updates its ?v=)
The main bundle is not touched. Safe to re-run.

Usage: python3 tools/agent-price/patch_agent_price.py <site_dir> [check]
"""
import hashlib
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = pathlib.Path(sys.argv[1])
CHECK = len(sys.argv) > 2 and sys.argv[2] == 'check'
TAG_RE = r'<script src="/fmt-agent-price\.js(\?v=[0-9a-f]+)?" defer></script>'


def main():
    js = (HERE / 'fmt-agent-price.src.js').read_text(encoding='utf-8')
    ver = hashlib.sha256(js.encode()).hexdigest()[:8]
    tag = f'<script src="/fmt-agent-price.js?v={ver}" defer></script>'
    pages = [p for p in (ROOT / 'index.html', ROOT / 'seo' / 'shell.html') if p.exists()]
    out = {}
    for p in pages:
        t = p.read_text(encoding='utf-8')
        if re.search(TAG_RE, t):
            t = re.sub(TAG_RE, tag, t)
        else:
            mod = re.search(r'<script type="module" crossorigin src="/assets/index-[A-Za-z0-9_-]+\.js"></script>', t)
            if not mod:
                print(f'agent price: {p.name} has no main bundle script tag: stop and check')
                sys.exit(1)
            t = t[:mod.start()] + tag + '\n    ' + t[mod.start():]
        out[p] = t
    if CHECK:
        print(f'agent price: can apply (pages: {", ".join(p.name for p in pages)})')
        return
    (ROOT / 'fmt-agent-price.js').write_text(js, encoding='utf-8')
    for p, t in out.items():
        p.write_text(t, encoding='utf-8')
    print(f'agent price layer applied (fmt-agent-price.js v={ver}; pages: {", ".join(p.name for p in pages)})')


if __name__ == '__main__':
    main()
