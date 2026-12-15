#!/usr/bin/env python3
"""Launch readiness page for the compiled portal (frontend/).

Run by tools/build_portal.sh after the id-cards patch (needs window.FMTApi).
  - builds fmt-launch.js in the web root from fmt-launch.src.js
  - routes /launch-readiness and adds a "Launch readiness" menu entry for
    FyndMyTrip admins and staff (GET /admin/launch-readiness is staff-only).
Usage: python3 tools/launch-readiness/patch_launch_readiness.py <frontend_dir>
"""
import hashlib
import importlib.util
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = pathlib.Path(sys.argv[1])

spec = importlib.util.spec_from_file_location('dt', HERE.parent / 'data-transfer' / 'patch_data_transfer.py')
dt = importlib.util.module_from_spec(spec)
sys.argv, _argv = [sys.argv[0], str(ROOT)], sys.argv
spec.loader.exec_module(dt)
sys.argv = _argv

COMPONENT = (
    '/* ===== Launch readiness (fmt-launch.js) ===== */'
    'function FmtLaunchReadinessPage(){kY(`Launch readiness`);let n=ht();let r=(0,x.useRef)(null);'
    '(0,x.useEffect)(()=>{r.current&&window.FMTLaunch&&window.FMTLaunch.mount(r.current,p=>n(p))},[]);'
    'return(0,U.jsx)(`div`,{ref:r,className:`mx-auto max-w-4xl`})}\n'
)


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    assert 'window.FMTApi=K' in s, 'run tools/data-transfer/patch_data_transfer.py first'
    assert 'FmtLaunchReadinessPage' not in s, 'already patched'

    s = dt.sub_once(s, 'function Use(){', COMPONENT + 'function Use(){')
    s = dt.sub_once(s, "(0,U.jsx)(H,{path:`/id-cards`,element:(0,U.jsx)(FmtIdCardsPage,{})})",
                    "(0,U.jsx)(H,{path:`/id-cards`,element:(0,U.jsx)(FmtIdCardsPage,{})}),(0,U.jsx)(H,{path:`/launch-readiness`,element:(0,U.jsx)(FmtLaunchReadinessPage,{})})")
    s = dt.sub_once(s, "{to:`/admin-settings`,label:`Admin settings`,icon:`🛠`,roles:[`super_admin`,`staff`,`partner_admin`]}",
                    "{to:`/launch-readiness`,label:`Launch readiness`,icon:`🚀`,roles:[`super_admin`,`staff`]},{to:`/admin-settings`,label:`Admin settings`,icon:`🛠`,roles:[`super_admin`,`staff`,`partner_admin`]}")

    js = (HERE / 'fmt-launch.src.js').read_text(encoding='utf-8')
    (ROOT / 'fmt-launch.js').write_text(js, encoding='utf-8')
    ver = hashlib.sha256(js.encode()).hexdigest()[:8]
    tag = f'<script type="module" crossorigin src="/assets/{main_name}"></script>'
    html = dt.sub_once(html, tag, f'<script src="/fmt-launch.js?v={ver}" defer></script>\n    {tag}')

    print('launch-readiness patch applied:', dt.rename_main(assets, html_p, html, main_name, s))


if __name__ == '__main__':
    main()
