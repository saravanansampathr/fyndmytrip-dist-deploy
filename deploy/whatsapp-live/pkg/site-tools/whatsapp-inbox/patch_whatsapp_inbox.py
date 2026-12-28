#!/usr/bin/env python3
"""WhatsApp page for the compiled portal (frontend/): one login for the inbox.

Run by tools/build_portal.sh after the money-approvals patch, or on its own
against a deployed portal folder (it only needs the money-approvals layer).
  - builds fmt-whatsapp.js in the web root from fmt-whatsapp.src.js
  - routes /whatsapp and adds a "WhatsApp" menu entry for super admins,
    FyndMyTrip staff and partner admins (the API decides what each may do).
Usage: python3 tools/whatsapp-inbox/patch_whatsapp_inbox.py <frontend_dir>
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
    '/* ===== WhatsApp inbox (fmt-whatsapp.js) ===== */'
    'function FmtWhatsAppPage(){kY(`WhatsApp`);let r=(0,x.useRef)(null);'
    '(0,x.useEffect)(()=>{r.current&&window.FMTWhatsApp&&window.FMTWhatsApp.mount(r.current)},[]);'
    'return(0,U.jsx)(`div`,{ref:r,className:`mx-auto w-full`})}\n'
)
ROUTE_AFTER = "(0,U.jsx)(H,{path:`/money-approvals`,element:(0,U.jsx)(FmtMoneyApprovalsPage,{})})"
MENU_BEFORE = "{to:`/money-approvals`,label:`Money approvals`,icon:`✅`,roles:[`super_admin`,`staff`]}"
MENU_ITEM = "{to:`/whatsapp`,label:`WhatsApp`,icon:`💬`,roles:[`super_admin`,`staff`,`partner_admin`]},"


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    assert 'FmtMoneyApprovalsPage' in s, 'run tools/money-approvals/patch_money_approvals.py first'
    assert 'FmtWhatsAppPage' not in s, 'already patched'

    s = dt.sub_once(s, 'function Use(){', COMPONENT + 'function Use(){')
    s = dt.sub_once(s, ROUTE_AFTER, ROUTE_AFTER + ",(0,U.jsx)(H,{path:`/whatsapp`,element:(0,U.jsx)(FmtWhatsAppPage,{})})")
    s = dt.sub_once(s, MENU_BEFORE, MENU_ITEM + MENU_BEFORE)

    js = (HERE / 'fmt-whatsapp.src.js').read_text(encoding='utf-8')
    (ROOT / 'fmt-whatsapp.js').write_text(js, encoding='utf-8')
    ver = hashlib.sha256(js.encode()).hexdigest()[:8]
    tag = f'<script type="module" crossorigin src="/assets/{main_name}"></script>'
    html = dt.sub_once(html, tag, f'<script src="/fmt-whatsapp.js?v={ver}" defer></script>\n    {tag}')

    print('whatsapp-inbox patch applied:', dt.rename_main(assets, html_p, html, main_name, s))


if __name__ == '__main__':
    main()
