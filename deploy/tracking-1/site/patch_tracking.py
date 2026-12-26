#!/usr/bin/env python3
"""Analytics and ads tags for the website (Dec 26 2026).

  - writes fmt-tracking.js (from fmt-tracking.src.js) into the web root
  - adds its script tag to index.html and seo/shell.html (or updates its ?v=)
  - brings the Admin settings -> Analytics & ads screen in the main bundle up to
    tags_screen.src.js (website picker for staff, enquiry label, consent switch),
    replacing the earlier screen (release/tags_screen.before.js) only where that
    exact text stands. A build from source already has the new screen.
The bundle keeps its name: run tools/release/name_bundle.py afterwards.

Usage: python3 tools/tracking/patch_tracking.py <site_dir> [check]
"""
import hashlib
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = pathlib.Path(sys.argv[1])
CHECK = len(sys.argv) > 2 and sys.argv[2] == 'check'
NEW_MARK = 'fmt-tag-sites'


def fail(msg):
    print('tracking: ' + msg + ': stop and check')
    sys.exit(1)


def main():
    js = (HERE / 'fmt-tracking.src.js').read_text(encoding='utf-8')
    ver = hashlib.sha256(js.encode()).hexdigest()[:8]
    tag = f'<script src="/fmt-tracking.js?v={ver}" defer></script>'

    pages = [p for p in (ROOT / 'index.html', ROOT / 'seo' / 'shell.html') if p.exists()]
    html = (ROOT / 'index.html').read_text(encoding='utf-8')
    m = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html)
    if not m:
        fail('index.html names no main bundle')
    bundle_p = ROOT / 'assets' / m.group(1)
    s = bundle_p.read_text(encoding='utf-8')
    assert 'window.FMTApi=' in s, 'run tools/data-transfer/patch_data_transfer.py first'

    # Admin screen
    if NEW_MARK in s:
        screen = 'already the new screen'
    elif 'function FmtAsTags(){' not in s:
        screen = 'no Analytics & ads screen in this bundle (left as it is)'
    else:
        before = (HERE / 'release' / 'tags_screen.before.js').read_text(encoding='utf-8')
        if s.count(before) != 1:
            fail('the Analytics & ads screen in the bundle is not the expected version')
        s = s.replace(before, (HERE / 'tags_screen.src.js').read_text(encoding='utf-8'))
        screen = 'updated'

    # Script tag in each page, just before the main bundle
    new_pages = {}
    for p in pages:
        t = p.read_text(encoding='utf-8')
        if re.search(r'<script src="/fmt-tracking\.js(\?v=[0-9a-f]+)?" defer></script>', t):
            t = re.sub(r'<script src="/fmt-tracking\.js(\?v=[0-9a-f]+)?" defer></script>', tag, t)
        else:
            mod = re.search(r'<script type="module" crossorigin src="/assets/index-[A-Za-z0-9_-]+\.js"></script>', t)
            if not mod:
                fail(f'{p.name} has no main bundle script tag')
            t = t[:mod.start()] + tag + '\n    ' + t[mod.start():]
        new_pages[p] = t

    if CHECK:
        print(f'tracking: can apply (screen: {screen}; pages: {", ".join(p.name for p in pages)})')
        return
    (ROOT / 'fmt-tracking.js').write_text(js, encoding='utf-8')
    for p, t in new_pages.items():
        p.write_text(t, encoding='utf-8')
    bundle_p.write_text(s, encoding='utf-8')
    print(f'tracking layer applied (fmt-tracking.js v={ver}; screen: {screen}; pages: {", ".join(p.name for p in pages)})')


if __name__ == '__main__':
    main()
