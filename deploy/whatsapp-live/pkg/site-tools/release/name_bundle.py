#!/usr/bin/env python3
"""Name the main bundle after its final content, as the last step of a build:
    python3 tools/release/name_bundle.py <built frontend dir>
The bundle (assets/index-XXXXXXXX.js) gets its name from a hash at an early
patch step (bot-check), but the layers after it still change its content. A
browser that cached the earlier file under the same name would keep running
old code. This renames it (and the lazy chunks that import it) to the sha256
of what they hold now, and updates index.html and seo/shell.html.
"""
import hashlib
import re
import sys
from pathlib import Path

out = Path(sys.argv[1])
assets = out / 'assets'
html_p = out / 'index.html'
html = html_p.read_text(encoding='utf-8')
main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
s = (assets / main_name).read_text(encoding='utf-8')
h8 = lambda t: hashlib.sha256(t.encode()).hexdigest()[:8]
new_main = f'index-{h8(s)}.js'
renamed = {main_name: new_main}
if new_main != main_name:
    for chunk in sorted(assets.glob('*.js')):
        if chunk.name == main_name:
            continue
        c = chunk.read_text(encoding='utf-8')
        if main_name in c:
            c = c.replace(main_name, new_main)
            nn = f"{chunk.name.rsplit('-', 1)[0]}-{h8(c)}.js"
            chunk.unlink()
            (assets / nn).write_text(c, encoding='utf-8')
            renamed[chunk.name] = nn
            s = s.replace(chunk.name, nn)
    (assets / main_name).unlink()
    (assets / new_main).write_text(s, encoding='utf-8')
    for page in [html_p, out / 'seo' / 'shell.html']:
        if page.exists():
            t = page.read_text(encoding='utf-8')
            for a, b in renamed.items():
                t = t.replace(a, b)
            page.write_text(t, encoding='utf-8')

# The app shell (served for every app route) must load the same main bundle
# as index.html, even if it pointed at an older one before this release.
shell = out / 'seo' / 'shell.html'
if shell.exists():
    t = shell.read_text(encoding='utf-8')
    fixed = re.sub(r'assets/index-[a-z0-9]+\.js', f'assets/{new_main}', t)
    if fixed != t:
        shell.write_text(fixed, encoding='utf-8')
        print('shell.html now loads', new_main)
print('bundle named by content:', ', '.join(f'{a} -> {b}' for a, b in renamed.items()))
