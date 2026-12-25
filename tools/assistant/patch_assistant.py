#!/usr/bin/env python3
"""Travel assistant chat window for the compiled website (frontend/).

Run by tools/build_portal.sh (after tenant-list, before brand-buttons).
  - writes fmt-assistant.js to the web root from fmt-assistant.src.js
    (and the same file to storefront/js/ for the template storefront)
  - the public layout draws the new window in place of the old built-in
    rule-based chat widget (the old one stays in the bundle but is no longer
    shown), so there is one chat button on every public page.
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

COMPONENT = (
    '/* ===== Travel assistant (fmt-assistant.js) ===== */'
    'function FmtAssistantMount(){let r=(0,x.useRef)(null);'
    '(0,x.useEffect)(()=>{r.current&&window.FMTAssistant&&window.FMTAssistant.mount(r.current);'
    'return()=>{window.FMTAssistant&&window.FMTAssistant.unmount()}},[]);'
    'return(0,U.jsx)(`div`,{ref:r,"data-testid":`fmt-assistant`})}\n'
)


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    assert 'FmtAssistantMount' not in s, 'already patched'

    s = dt.sub_once(s, 'function Dm(){', COMPONENT + 'function Dm(){')
    s = dt.sub_once(s, '(0,U.jsx)(gm,{}),(0,U.jsx)(Dm,{})]', '(0,U.jsx)(gm,{}),(0,U.jsx)(FmtAssistantMount,{})]')

    js = (HERE / 'fmt-assistant.src.js').read_text(encoding='utf-8')
    (ROOT / 'fmt-assistant.js').write_text(js, encoding='utf-8')
    (REPO / 'storefront' / 'js' / 'fmt-assistant.js').write_text(js, encoding='utf-8')
    ver = hashlib.sha256(js.encode()).hexdigest()[:8]
    tag = f'<script type="module" crossorigin src="/assets/{main_name}"></script>'
    html = dt.sub_once(html, tag, f'<script src="/fmt-assistant.js?v={ver}" defer></script>\n    {tag}')

    print('assistant patch applied:', dt.rename_main(assets, html_p, html, main_name, s))


if __name__ == '__main__':
    main()
