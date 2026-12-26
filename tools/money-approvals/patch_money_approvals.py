#!/usr/bin/env python3
"""Money approvals page for the compiled portal (frontend/).

Run by tools/build_portal.sh after the launch-readiness patch.
  - builds fmt-money-approvals.js in the web root from fmt-money-approvals.src.js
  - routes /money-approvals and adds a "Money approvals" menu entry for
    FyndMyTrip super admins and staff (the API decides what each may do).
Usage: python3 tools/money-approvals/patch_money_approvals.py <frontend_dir>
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
    '/* ===== Money approvals (fmt-money-approvals.js) ===== */'
    'function FmtMoneyApprovalsPage(){kY(`Money approvals`);let r=(0,x.useRef)(null);'
    '(0,x.useEffect)(()=>{r.current&&window.FMTMoneyApprovals&&window.FMTMoneyApprovals.mount(r.current)},[]);'
    'return(0,U.jsx)(`div`,{ref:r,className:`mx-auto max-w-4xl`})}\n'
)


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    assert 'FmtLaunchReadinessPage' in s, 'run tools/launch-readiness/patch_launch_readiness.py first'
    assert 'FmtMoneyApprovalsPage' not in s, 'already patched'

    s = dt.sub_once(s, 'function Use(){', COMPONENT + 'function Use(){')
    s = dt.sub_once(s, "(0,U.jsx)(H,{path:`/launch-readiness`,element:(0,U.jsx)(FmtLaunchReadinessPage,{})})",
                    "(0,U.jsx)(H,{path:`/launch-readiness`,element:(0,U.jsx)(FmtLaunchReadinessPage,{})}),(0,U.jsx)(H,{path:`/money-approvals`,element:(0,U.jsx)(FmtMoneyApprovalsPage,{})})")
    s = dt.sub_once(s, "{to:`/launch-readiness`,label:`Launch readiness`,icon:`🚀`,roles:[`super_admin`,`staff`]}",
                    "{to:`/money-approvals`,label:`Money approvals`,icon:`✅`,roles:[`super_admin`,`staff`]},{to:`/launch-readiness`,label:`Launch readiness`,icon:`🚀`,roles:[`super_admin`,`staff`]}")

    js = (HERE / 'fmt-money-approvals.src.js').read_text(encoding='utf-8')
    (ROOT / 'fmt-money-approvals.js').write_text(js, encoding='utf-8')
    ver = hashlib.sha256(js.encode()).hexdigest()[:8]
    tag = f'<script type="module" crossorigin src="/assets/{main_name}"></script>'
    html = dt.sub_once(html, tag, f'<script src="/fmt-money-approvals.js?v={ver}" defer></script>\n    {tag}')

    print('money-approvals patch applied:', dt.rename_main(assets, html_p, html, main_name, s))


if __name__ == '__main__':
    main()
