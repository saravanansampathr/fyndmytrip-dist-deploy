#!/usr/bin/env python3
"""Payment charges and payment offers for the compiled portal (Dec 28 2026).

  - writes fmt-pay-offers.js (from fmt-pay-offers.src.js) into the web root and
    adds its script tag to index.html and seo/shell.html (or updates its ?v=):
    the payment step shows the payment charge per method (when switched on),
    "No extra charge" on UPI / RuPay debit, and the bank / card / wallet offers;
  - adds two admin pages to the main bundle, next to International card markup:
      /payment-charges  Payment charges (B2C / B2B switches, rules per gateway and method)
      /payment-offers   Payment offers (bank, card, wallet offers; discount code conditions)
    Each page is a small mount point; the screens themselves live in fmt-pay-offers.js.

Run by tools/build_portal.sh after card-fees (needs its menu entry and route).
Usage: python3 tools/payment-offers/patch_payment_offers.py <site_dir> [check]
"""
import hashlib
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = pathlib.Path(sys.argv[1])
CHECK = len(sys.argv) > 2 and sys.argv[2] == 'check'
TAG_RE = r'<script src="/fmt-pay-offers\.js(\?v=[0-9a-f]+)?" defer></script>'

ROUTE_ANCHOR = "(0,U.jsx)(H,{path:`/card-fees`,element:(0,U.jsx)(FmtCardFeesPage,{})})"
ROUTES = (ROUTE_ANCHOR +
          ",(0,U.jsx)(H,{path:`/payment-charges`,element:(0,U.jsx)(FmtPayChargesPage,{})})"
          ",(0,U.jsx)(H,{path:`/payment-offers`,element:(0,U.jsx)(FmtPayOffersPage,{})})")
MENU_ANCHOR = "{to:`/card-fees`,label:`International card markup`,icon:`🌐`,roles:[`super_admin`,`staff`]}"
MENU = (MENU_ANCHOR +
        ",{to:`/payment-charges`,label:`Payment charges`,icon:`💳`,roles:[`super_admin`,`staff`]}"
        ",{to:`/payment-offers`,label:`Payment offers`,icon:`🎁`,roles:[`super_admin`,`staff`]}")
# Mount point: waits for fmt-pay-offers.js (loaded with defer), then hands it the element.
PAGES = (
    "function fmtPayMount(fn){let r=(0,x.useRef)(null);(0,x.useEffect)(()=>{let n=0,t,go=()=>{let L=window.FMTPayOffers;"
    "L&&r.current?L[fn](r.current):n++<150&&(t=setTimeout(go,100))};go();return()=>clearTimeout(t)},[]);"
    "return(0,U.jsx)(`div`,{ref:r,className:`fmt-pay-admin`,children:(0,U.jsx)(`p`,{className:`text-sm text-slate-500`,children:`Loading…`})})}"
    "function FmtPayChargesPage(){return fmtPayMount(`mountCharges`)}"
    "function FmtPayOffersPage(){return fmtPayMount(`mountOffers`)}\n"
)


def sub_once(s, old, new):
    assert s.count(old) == 1, old[:80]
    return s.replace(old, new, 1)


def patch_bundle():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    if 'function FmtPayChargesPage(' in s:
        return main_name, False
    s = sub_once(s, 'function Use(){', PAGES + 'function Use(){')
    s = sub_once(s, ROUTE_ANCHOR, ROUTES)
    s = sub_once(s, MENU_ANCHOR, MENU)
    if CHECK:
        return main_name, True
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
    for p in (html_p, ROOT / 'seo' / 'shell.html'):
        if p.exists():
            p.write_text(p.read_text(encoding='utf-8').replace(main_name, new_main), encoding='utf-8')
    return new_main, True


def add_layer():
    js = (HERE / 'fmt-pay-offers.src.js').read_text(encoding='utf-8')
    ver = hashlib.sha256(js.encode()).hexdigest()[:8]
    tag = f'<script src="/fmt-pay-offers.js?v={ver}" defer></script>'
    pages = [p for p in (ROOT / 'index.html', ROOT / 'seo' / 'shell.html') if p.exists()]
    out = {}
    for p in pages:
        t = p.read_text(encoding='utf-8')
        if re.search(TAG_RE, t):
            t = re.sub(TAG_RE, tag, t)
        else:
            mod = re.search(r'<script type="module" crossorigin src="/assets/index-[A-Za-z0-9_-]+\.js"></script>', t)
            if not mod:
                print(f'payment offers: {p.name} has no main bundle script tag: stop and check')
                sys.exit(1)
            t = t[:mod.start()] + tag + '\n    ' + t[mod.start():]
        out[p] = t
    if CHECK:
        return ver, pages
    (ROOT / 'fmt-pay-offers.js').write_text(js, encoding='utf-8')
    for p, t in out.items():
        p.write_text(t, encoding='utf-8')
    return ver, pages


def main():
    bundle, changed = patch_bundle()
    ver, pages = add_layer()
    names = ', '.join(p.name for p in pages)
    if CHECK:
        print(f'payment offers: can apply (bundle {bundle}{"" if changed else ", pages already there"}; layer pages: {names})')
        return
    print(f'payment offers applied (bundle {bundle}; fmt-pay-offers.js v={ver}; pages: {names})')


if __name__ == '__main__':
    main()
