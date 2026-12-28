#!/usr/bin/env python3
"""Find my booking page for the compiled portal / website (frontend/).

Run by tools/build_portal.sh after the data-transfer (window.FMTApi) and engagement (sign-in page) patches.
  - builds fmt-manage-booking.js in the web root from fmt-manage-booking.src.js
  - routes /manage-booking as a public page (beside /contact-us)
  - adds "Booked as a guest? Find your booking" under the sign-in page's first line
Usage: python3 tools/manage-booking/patch_manage_booking.py <frontend_dir>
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
    '/* ===== Find my booking (fmt-manage-booking.js) ===== */'
    'function FmtManageBookingPage(){kY(`Find my booking`);let r=(0,x.useRef)(null);'
    '(0,x.useEffect)(()=>{r.current&&window.FMTManageBooking&&window.FMTManageBooking.mount(r.current)},[]);'
    'return(0,U.jsx)(`div`,{ref:r,className:`mx-auto max-w-3xl px-4`})}\n'
)
ROUTE_AT = '(0,U.jsx)(H,{path:`/contact-us`,element:(0,U.jsx)(Lce,{})})'
SIGNIN_LINE = '`Sign in to see your trips, wallet and saved travellers.`'
SIGNIN_NEW = ('fmtAsH(`span`,null,`Sign in to see your trips, wallet and saved travellers. `,'
              'fmtAsH(`a`,{href:`/manage-booking`,className:`font-medium text-brand-teal-dark underline`,"data-testid":`find-my-booking`},`Booked as a guest? Find your booking`))')


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    assert 'window.FMTApi=K' in s, 'run tools/data-transfer/patch_data_transfer.py first'
    assert 'FmtManageBookingPage' not in s, 'already patched'

    s = dt.sub_once(s, 'function Use(){', COMPONENT + 'function Use(){')
    s = dt.sub_once(s, ROUTE_AT, ROUTE_AT + ',(0,U.jsx)(H,{path:`/manage-booking`,element:(0,U.jsx)(FmtManageBookingPage,{})})')
    s = dt.sub_once(s, SIGNIN_LINE, SIGNIN_NEW)

    js = (HERE / 'fmt-manage-booking.src.js').read_text(encoding='utf-8')
    (ROOT / 'fmt-manage-booking.js').write_text(js, encoding='utf-8')
    ver = hashlib.sha256(js.encode()).hexdigest()[:8]
    tag = f'<script type="module" crossorigin src="/assets/{main_name}"></script>'
    html = dt.sub_once(html, tag, f'<script src="/fmt-manage-booking.js?v={ver}" defer></script>\n    {tag}')

    print('manage-booking patch applied:', dt.rename_main(assets, html_p, html, main_name, s))


if __name__ == '__main__':
    main()
