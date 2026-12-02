#!/usr/bin/env python3
"""Bot check for the compiled portal (frontend/).

Run by tools/build_portal.sh after the passport patch. It
  - copies the shared browser helper storefront/js/bot-check.js to
    frontend/bot-check.js (one source for website and portal),
  - loads it from index.html before the bundle,
  - adds axios interceptors to the portal's API client: every request
    carries the X-Human-Pass header, and a 422 with bot_check:true
    renews the pass once and repeats the request,
  - asks for the passport reader with a version query, so browsers do
    not keep an older cached copy without the bot-check header,
  - renames the bundle (and chunks that import it) by content hash, so
    browsers holding the old immutable bundle get the new one.
Usage: python3 tools/bot-check/patch_bot_check.py <frontend_dir>
"""
import hashlib
import pathlib
import re
import shutil
import sys

REPO = pathlib.Path(__file__).resolve().parents[2]
ROOT = pathlib.Path(sys.argv[1])
READER_VERSION = '20261202'

INTERCEPTORS = (
    '/* Bot check (/bot-check.js): human pass on every call, one retry after a 422 bot_check. */'
    'window.FMTBot&&(window.FMTBot.init(K.defaults.baseURL),'
    'K.interceptors.request.use(c=>{try{Object.assign(c.headers,window.FMTBot.headers())}catch(_){}return c}),'
    'K.interceptors.response.use(r=>r,async e=>{let r=e.response,c=e.config;'
    'if(c&&!c.__fmtBot&&r&&window.FMTBot.isBotCheck(r.status,r.data)&&await window.FMTBot.refresh())'
    '{c.__fmtBot=!0;return K.request(c)}return Promise.reject(e)}));'
)


def sub_once(s, old, new):
    assert s.count(old) == 1, (s.count(old), old[:90])
    return s.replace(old, new, 1)


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')

    client = re.search(r'var K=Kd\.create\(\{baseURL:`[^`]*`,headers:\{Accept:`application/json`\}\}\);', s)
    assert client and s.count(client.group(0)) == 1, 'portal API client not found'
    s = s.replace(client.group(0), client.group(0) + INTERCEPTORS, 1)
    s = sub_once(s, "s.src=fmtPpBase+`fmt-passport.js`", f"s.src=fmtPpBase+`fmt-passport.js?v={READER_VERSION}`")

    shutil.copyfile(REPO / 'storefront' / 'js' / 'bot-check.js', ROOT / 'bot-check.js')
    html = sub_once(html, f'<script type="module" crossorigin src="/assets/{main_name}"></script>',
                    f'<script src="/bot-check.js"></script>\n    <script type="module" crossorigin src="/assets/{main_name}"></script>')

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
    print('bot-check patch applied:', new_main)


if __name__ == '__main__':
    main()
