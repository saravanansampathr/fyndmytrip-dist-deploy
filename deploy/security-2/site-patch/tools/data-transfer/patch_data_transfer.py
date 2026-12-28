#!/usr/bin/env python3
"""Import / Export on every list page of the compiled portal (frontend/).

Run by tools/build_portal.sh (after bot-check, before premium-ui).
  - copies fmt-data-transfer.js to the web root and loads it before the bundle
  - exposes the portal's API client and store (window.FMTApi / FMTStore)
  - records every list the page loads (FMTDataTransfer.record), so Export
    can ask the same endpoint again with the page's own filters.
Usage: python3 tools/data-transfer/patch_data_transfer.py <frontend_dir>
"""
import hashlib
import pathlib
import re
import shutil
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = pathlib.Path(sys.argv[1])
VERSION = hashlib.sha256((HERE / 'fmt-data-transfer.js').read_bytes()).hexdigest()[:8]

HOOK = ('/* Import / Export (fmt-data-transfer.js): API client for the page tools, list recording. */'
        'window.FMTApi=K;window.FMTStore=qs;'
        'K.interceptors.response.use(r=>{try{window.FMTDataTransfer&&window.FMTDataTransfer.record(r.config,r)}catch(_){}return r});')


def sub_once(s, old, new):
    assert s.count(old) == 1, (s.count(old), old[:90])
    return s.replace(old, new, 1)


def rename_main(assets, html_p, html, main_name, s):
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
    return new_main


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')

    assert 'window.FMTApi=K' not in s, 'already patched'
    assert re.search(r'var K=Kd\.create\(\{baseURL:', s), 'portal API client not found'
    assert 'qs=Lo({reducer:{auth:' in s, 'portal store not found'
    s = sub_once(s, 'function fmtGuest(){', HOOK + 'function fmtGuest(){')

    shutil.copyfile(HERE / 'fmt-data-transfer.js', ROOT / 'fmt-data-transfer.js')
    tag = f'<script type="module" crossorigin src="/assets/{main_name}"></script>'
    html = sub_once(html, tag, f'<script src="/fmt-data-transfer.js?v={VERSION}"></script>\n    {tag}')

    print('data-transfer patch applied:', rename_main(assets, html_p, html, main_name, s))


if __name__ == '__main__':
    main()
