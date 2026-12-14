#!/usr/bin/env python3
"""ID cards and business cards for the compiled portal (frontend/).

Run by tools/build_portal.sh after the data-transfer patch (needs window.FMTApi).
  - builds fmt-cards.js (vendor/qrcode.js, MIT, + fmt-cards.src.js) in the web root
  - routes /id-cards (signed in) and /verify-card/:fmtCardToken (public, what the
    QR code on an ID card opens), and an "ID & business cards" menu entry.
Usage: python3 tools/id-cards/patch_id_cards.py <frontend_dir>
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

COMPONENTS = (
    '/* ===== ID & business cards (fmt-cards.js) ===== */'
    'function FmtIdCardsPage(){kY(`ID & business cards`);let r=(0,x.useRef)(null);'
    '(0,x.useEffect)(()=>{r.current&&window.FMTCards&&window.FMTCards.mountPage(r.current)},[]);'
    'return(0,U.jsx)(`div`,{ref:r,className:`mx-auto max-w-7xl`,"data-testid":`id-cards-page`})}'
    'function FmtVerifyCardPage(){kY(`Check an ID card`);let{fmtCardToken:t}=yt();let r=(0,x.useRef)(null);'
    '(0,x.useEffect)(()=>{r.current&&window.FMTCards&&window.FMTCards.mountVerify(r.current,t)},[t]);'
    'return(0,U.jsx)(`div`,{ref:r,className:`px-4 py-6`})}\n'
)
ROLES = '[`super_admin`,`staff`,`partner_admin`,`agent`,`sub_agent`,`staff_user`]'


def build_js():
    qr = (HERE / 'vendor' / 'qrcode.js').read_text(encoding='utf-8')
    src = (HERE / 'fmt-cards.src.js').read_text(encoding='utf-8')
    return ('/* QR Code Generator for JavaScript 1.4.4, (c) 2009 Kazuhiko Arase, MIT licence (vendor/qrcode.js). */\n'
            '(function(){var define,exports,module;\n' + qr + '\nwindow.FMTQr=qrcode;})();\n' + src)


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    assert 'window.FMTApi=K' in s, 'run tools/data-transfer/patch_data_transfer.py first'

    s = dt.sub_once(s, 'function Use(){', COMPONENTS + 'function Use(){')
    s = dt.sub_once(s, "(0,U.jsx)(H,{path:`/quotes`,element:(0,U.jsx)(FmtQuotesPage,{})})",
                    "(0,U.jsx)(H,{path:`/quotes`,element:(0,U.jsx)(FmtQuotesPage,{})}),(0,U.jsx)(H,{path:`/id-cards`,element:(0,U.jsx)(FmtIdCardsPage,{})})")
    s = dt.sub_once(s, "(0,U.jsx)(H,{path:`/quote/:fmtQuoteToken`,element:(0,U.jsx)(FmtPublicQuotePage,{})})",
                    "(0,U.jsx)(H,{path:`/quote/:fmtQuoteToken`,element:(0,U.jsx)(FmtPublicQuotePage,{})}),(0,U.jsx)(H,{path:`/verify-card/:fmtCardToken`,element:(0,U.jsx)(FmtVerifyCardPage,{})})")
    s = dt.sub_once(s, "{to:`/quotes`,label:`Quotations`,icon:`📝`,roles:" + ROLES + "}",
                    "{to:`/quotes`,label:`Quotations`,icon:`📝`,roles:" + ROLES + "},{to:`/id-cards`,label:`ID & business cards`,icon:`🪪`,roles:" + ROLES + "}")

    js = build_js()
    (ROOT / 'fmt-cards.js').write_text(js, encoding='utf-8')
    ver = hashlib.sha256(js.encode()).hexdigest()[:8]
    tag = f'<script type="module" crossorigin src="/assets/{main_name}"></script>'
    html = dt.sub_once(html, tag, f'<script src="/fmt-cards.js?v={ver}" defer></script>\n    {tag}')

    print('id-cards patch applied:', dt.rename_main(assets, html_p, html, main_name, s))


if __name__ == '__main__':
    main()
