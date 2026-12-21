#!/usr/bin/env python3
"""One button colour from the logo (#ff234f) on the whole web app.

Adds tools/brand-buttons/brand_buttons.css as the LAST stylesheet of the built portal, so
it wins over every earlier layer. Runs last (before the SEO/domain steps) in
tools/build_portal.sh:
    python3 tools/brand-buttons/patch_brand_buttons.py <built frontend dir>
"""
import hashlib
import sys
from pathlib import Path

ROOT = Path(sys.argv[1])
HERE = Path(__file__).resolve().parent
css = (HERE / 'brand_buttons.css').read_text(encoding='utf-8')
name = f'fmt-brandbtn-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
(ROOT / 'assets').mkdir(exist_ok=True)
for old in (ROOT / 'assets').glob('fmt-brandbtn-*.css'):
    old.unlink()
(ROOT / 'assets' / name).write_text(css, encoding='utf-8')
html_p = ROOT / 'index.html'
html = html_p.read_text(encoding='utf-8')
html = html.replace('</head>', f'    <link rel="stylesheet" href="/assets/{name}">\n  </head>', 1)
html_p.write_text(html, encoding='utf-8')
print(f'brand buttons applied: {name}')
