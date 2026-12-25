#!/usr/bin/env python3
"""Travel assistant chat window for the compiled website (frontend/).

Run by tools/build_portal.sh (after tenant-list, before brand-buttons).
  - writes fmt-assistant.js to the web root from fmt-assistant.src.js
    (and the same file to storefront/js/ for the template storefront)
  - loads it from index.html. The script itself hides the bundle's older
    built-in chat button and shows the new window on the same (public) pages,
    so the site bundle is not changed and a release only adds one file and
    one script tag.
Usage: python3 tools/assistant/patch_assistant.py <frontend_dir>
"""
import hashlib
import importlib.util
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
REPO = HERE.parent.parent
ROOT = pathlib.Path(sys.argv[1])

spec = importlib.util.spec_from_file_location('dt', HERE.parent / 'data-transfer' / 'patch_data_transfer.py')
dt = importlib.util.module_from_spec(spec)
sys.argv, _argv = [sys.argv[0], str(ROOT)], sys.argv
spec.loader.exec_module(dt)
sys.argv = _argv


def main():
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    assert 'fmt-assistant.js' not in html, 'already patched'
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    # The script finds the old chat button by this title; stop the build if the bundle changes it.
    assert 'title:`Chat with our assistant`' in (ROOT / 'assets' / main_name).read_text(encoding='utf-8')

    js = (HERE / 'fmt-assistant.src.js').read_text(encoding='utf-8')
    (ROOT / 'fmt-assistant.js').write_text(js, encoding='utf-8')
    (REPO / 'storefront' / 'js' / 'fmt-assistant.js').write_text(js, encoding='utf-8')
    ver = hashlib.sha256(js.encode()).hexdigest()[:8]
    tag = f'<script type="module" crossorigin src="/assets/{main_name}"></script>'
    html = dt.sub_once(html, tag, f'<script src="/fmt-assistant.js?v={ver}" defer></script>\n    {tag}')

    html_p.write_text(html, encoding='utf-8')
    print('assistant patch applied: fmt-assistant.js', ver)


if __name__ == '__main__':
    main()
