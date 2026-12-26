#!/usr/bin/env python3
"""Booking activity / accounts on a website that is already live (demo or live).

Patches the bundle on the server in place of a rebuild, so every layer the
server already has (legal pages, assistant, WhatsApp, booking list...) stays:
  - /booking-activity, /booking-activity/:id, /booking-accounts routes and menu
    entries (same text as tools/booking-accounts/patch_booking_accounts.py)
  - My bookings cancel dialog: "Where should the refund go?" (wallet or the
    card / UPI paid with), as in tools/frontend-margin-patch/holiday_pay.src.js
  - <script src="/fmt-booking-accounts.js?v=..."> in index.html and seo/shell.html
Run name_bundle.py afterwards (deploy-ba1.sh does). Safe to run twice.
    python3 apply_site.py <site dir> check|apply
"""
import hashlib
import pathlib
import re
import sys

S = pathlib.Path(sys.argv[1])
MODE = sys.argv[2] if len(sys.argv) > 2 else 'check'
COMPONENT = (
    '/* ===== Booking activity / accounts (fmt-booking-accounts.js) ===== */'
    'function FmtBookingActivityPage(){kY(`Booking activity`);let r=(0,x.useRef)(null);'
    '(0,x.useEffect)(()=>{r.current&&window.FMTBookingAccounts&&window.FMTBookingAccounts.mountActivity(r.current)},[]);'
    'return(0,U.jsx)(`div`,{ref:r,className:`mx-auto max-w-7xl`})}\n'
    'function FmtBookingAccountsPage(){kY(`Booking accounts`);let r=(0,x.useRef)(null);'
    '(0,x.useEffect)(()=>{r.current&&window.FMTBookingAccounts&&window.FMTBookingAccounts.mountAccounts(r.current)},[]);'
    'return(0,U.jsx)(`div`,{ref:r,className:`mx-auto max-w-7xl`})}\n'
)
MA_ROUTE = "(0,U.jsx)(H,{path:`/money-approvals`,element:(0,U.jsx)(FmtMoneyApprovalsPage,{})})"
MA_MENU = "{to:`/money-approvals`,label:`Money approvals`,icon:`✅`,roles:[`super_admin`,`staff`]}"
ROUTES = (",(0,U.jsx)(H,{path:`/booking-activity`,element:(0,U.jsx)(FmtBookingActivityPage,{})})"
                    ",(0,U.jsx)(H,{path:`/booking-activity/:id`,element:(0,U.jsx)(FmtBookingActivityPage,{})})"
                    ",(0,U.jsx)(H,{path:`/booking-accounts`,element:(0,U.jsx)(FmtBookingAccountsPage,{})})")
MENU = ("{to:`/booking-accounts`,label:`Booking accounts`,icon:`📒`,roles:[`super_admin`,`staff`]},"
                    "{to:`/booking-activity`,label:`Booking activity`,icon:`🧾`,roles:[`super_admin`,`staff`,`partner_admin`,`agent`,`sub_agent`]},")
# Cancel dialog: refund to the wallet or back to the card / UPI (old -> new, verbatim from holiday_pay.src.js).
REFUND_CHOICE = [
    ("[busy,setBusy]=(0,x.useState)(!1),[done,setDone]=(0,x.useState)(null);\nlet refresh=",
     "[busy,setBusy]=(0,x.useState)(!1),[done,setDone]=(0,x.useState)(null),[refundTo,setRefundTo]=(0,x.useState)(`wallet`);\nlet refresh="),
    ("await K.post(`/my-bookings/${b.id}/cancel`,{});",
     "await K.post(`/my-bookings/${b.id}/cancel`,{refund_to:refundTo});"),
    ("(0,U.jsxs)(`div`,{className:`flex justify-between font-semibold`,children:[(0,U.jsx)(`span`,{children:`Refund to your wallet`}),(0,U.jsx)(`span`,{\"data-testid\":`refund-amount`,children:money(quote.refund_amount)})]})]})",
     "(0,U.jsxs)(`div`,{className:`flex justify-between font-semibold`,children:[(0,U.jsx)(`span`,{children:refundTo===`source`||!(quote.refund_options||[`wallet`]).includes(`wallet`)?`Refund to the card / UPI you paid with`:`Refund to your wallet`}),(0,U.jsx)(`span`,{\"data-testid\":`refund-amount`,children:money(quote.refund_amount)})]}),\n(quote.refund_options||[]).length>1&&parseFloat(quote.refund_amount||0)>0&&(0,U.jsxs)(`fieldset`,{className:`space-y-1 pt-1`,\"data-testid\":`refund-to`,children:[(0,U.jsx)(`legend`,{className:`text-xs font-semibold text-slate-700`,children:`Where should the refund go?`}),[[`wallet`,`My wallet (instant, use it for your next booking)`],[`source`,`The card / UPI I paid with (5 to 7 working days)`]].map(([v,l])=>(0,U.jsxs)(`label`,{className:`flex items-center gap-2 text-sm`,children:[(0,U.jsx)(`input`,{type:`radio`,name:`fmt-refund-to-${b.id}`,value:v,checked:refundTo===v,onChange:()=>setRefundTo(v)}),l]},v))]})]})"),
]


def one(s, old, new, what):
    n = s.count(old)
    if n != 1:
        sys.exit(f'{what}: found {n} times, expected 1: stop and check')
    return s.replace(old, new, 1)


def main():
    html_p = S / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    bundle = S / 'assets' / main_name
    s = bundle.read_text(encoding='utf-8')

    if 'FmtBookingAccountsPage' in s:
        print('pages: already in', main_name)
    else:
        if 'FmtMoneyApprovalsPage' not in s:
            sys.exit('money approvals layer missing from the bundle: stop and check')
        s = one(s, 'function Use(){', COMPONENT + 'function Use(){', 'page components')
        s = one(s, MA_ROUTE, MA_ROUTE + ROUTES, 'routes')
        s = one(s, MA_MENU, MENU + MA_MENU, 'menu')
        print('pages: will add /booking-activity and /booking-accounts')

    if 'refund_to:refundTo' in s:
        print('refund choice: already in', main_name)
    else:
        for old, new in REFUND_CHOICE:
            s = one(s, old, new, 'refund choice')
        print('refund choice: will add')

    js = (pathlib.Path(__file__).parent / 'fmt-booking-accounts.js').read_text(encoding='utf-8')
    ver = hashlib.sha256(js.encode()).hexdigest()[:8]
    tag = f'<script src="/fmt-booking-accounts.js?v={ver}" defer></script>'
    pages = {}
    for p in [html_p, S / 'seo' / 'shell.html']:
        if not p.exists():
            continue
        t = p.read_text(encoding='utf-8')
        if 'fmt-booking-accounts.js' in t:
            t = re.sub(r'<script src="/fmt-booking-accounts\.js(\?v=[0-9a-f]+)?" defer></script>', tag, t)
        else:
            m = re.search(r'<script type="module" crossorigin src="/assets/index-[A-Za-z0-9_-]+\.js"></script>', t)
            if not m:
                sys.exit(f'{p.name}: bundle script tag not found: stop and check')
            t = t.replace(m.group(0), tag + '\n    ' + m.group(0), 1)
        pages[p] = t
    print('script tag:', ', '.join(p.name for p in pages))

    if MODE == 'apply':
        bundle.write_text(s, encoding='utf-8')
        for p, t in pages.items():
            p.write_text(t, encoding='utf-8')
        print('SITE-APPLIED (now run name_bundle.py)')
    else:
        print('SITE-CHECK-OK')


if __name__ == '__main__':
    main()
