#!/usr/bin/env python3
"""Booking accounts 3 on a website that already has booking accounts 2.

Patches the bundle on the server in place of a rebuild, so every layer the
server already has stays:
  - booking IDs that open the booking, and the gateway charge column in the
    payment transactions list (booking_links.py, same as the portal build)
  - Manage trip: Payments card (gateway, mode, amount, fee, status, reference;
    gateway charge for the accounts team) and, for staff and partners, a link to
    the activity page (same text as tools/trip-tools/trip_tools.src.js)
  - fmt-booking-accounts.js?v=... in index.html and seo/shell.html (Payments card
    on the activity page)
Run name_bundle.py afterwards (deploy-ba3.sh does). Safe to run twice.
    python3 apply_site3.py <site dir> check|apply
"""
import hashlib
import pathlib
import re
import sys

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
import booking_links  # noqa: E402

S = pathlib.Path(sys.argv[1])
MODE = sys.argv[2] if len(sys.argv) > 2 else 'check'
TRIP_PAIRS = [(' will remind you by email the day before.`))}\nfunction FmtTt', ' will remind you by email the day before.`))}\nfunction FmtTtPayments({b}){\nlet gw=g=>({razorpay:`Razorpay`,cashfree:`Cashfree`,payu:`PayU`,ccavenue:`CCAvenue`,phonepe:`PhonePe`,stripe:`Stripe`,wallet:`Wallet`}[String(g||``).toLowerCase()]||g||`Gateway`);\nlet tone={success:`ok`,failed:`bad`,initiated:`warn`,refunded:`info`};\nreturn fmtAsH(`ul`,{className:`divide-y divide-slate-100 text-sm`,"data-testid":`mt-payments`},...b.payments.map((p,i)=>fmtAsH(`li`,{key:i,className:`py-2`},\nfmtAsH(`div`,{className:`flex flex-wrap items-center justify-between gap-2`},fmtAsH(`span`,{className:`font-medium text-slate-800`},[gw(p.gateway),p.mode&&p.gateway!==`wallet`?p.mode:null].filter(Boolean).join(` · `)),fmtAsH(`span`,{className:`flex items-center gap-2`},fmtTtPill(String(p.status).replace(/_/g,` `),tone[p.status]||`plain`),fmtAsH(`b`,{},fmtAsMoney(p.amount,p.currency||b.currency)))),\nfmtAsH(`p`,{className:`text-xs text-slate-500`},[fmtTtDate(p.at,!0),Number(p.convenience_fee)>0?`fee ${fmtAsMoney(p.convenience_fee,p.currency||b.currency)}`:null,p.reference?`ref ${p.reference}`:null,p.test_mode&&p.gateway!==`wallet`?`test mode`:null].filter(Boolean).join(` · `)),\np.mdr_total!==void 0&&p.gateway!==`wallet`&&fmtAsH(`p`,{className:`text-xs text-slate-600`,title:p.mdr_note||``},p.mdr_total==null?`Gateway charge (MDR): not set in Booking accounts settings`:`Gateway charge (MDR) ${fmtAsMoney(p.mdr,p.currency||b.currency)} + GST ${fmtAsMoney(p.mdr_gst,p.currency||b.currency)} · net ${fmtAsMoney(p.net,p.currency||b.currency)}`))))}\nfunction FmtTt'), (' text-sm font-semibold hover:bg-white/25`},`Cancel booking`)', ' text-sm font-semibold hover:bg-white/25`},`Cancel booking`),b.activity_url&&fmtAsH(Mn,{to:b.activity_url,className:`rounded-lg bg-white/15 px-3 py-2 text-sm font-semibold hover:bg-white/25`,"data-testid":`mt-activity-link`},`🧾 Activity and accounts`)'), ('racker`),...b.refunds.map(r=>(0,U.jsx)(FmtTtRefund,{r},r.id)', 'racker`),...b.refunds.map(r=>(0,U.jsx)(FmtTtRefund,{r},r.id))),\n(b.payments||[]).length>0&&fmtP2Card(fmtP2Title(`Payments`),(0,U.jsx)(FmtTtPayments,{b}')]


def main():
    html_p = S / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    bundle = S / 'assets' / main_name
    s = bundle.read_text(encoding='utf-8')
    if 'mt-activity' not in s:
        sys.exit('booking accounts 2 is not on this site: apply deploy-ba2.sh first')

    if booking_links.MARKER in s:
        print('booking ID links: already in', main_name)
    else:
        s = booking_links.apply(s)
        print('booking ID links and gateway charge column: will add')

    if 'FmtTtPayments' in s:
        print('manage trip payments: already in', main_name)
    else:
        for old, new in TRIP_PAIRS:
            n = s.count(old)
            if n != 1:
                sys.exit(f'manage trip payments: found {n} times, expected 1: stop and check')
            s = s.replace(old, new, 1)
        print('manage trip payments and activity link: will add')

    js = (pathlib.Path(__file__).parent / 'fmt-booking-accounts.js').read_text(encoding='utf-8')
    ver = hashlib.sha256(js.encode()).hexdigest()[:8]
    tag = f'<script src="/fmt-booking-accounts.js?v={ver}" defer></script>'
    pages = {}
    for p in [html_p, S / 'seo' / 'shell.html']:
        if not p.exists():
            continue
        t = p.read_text(encoding='utf-8')
        t2, n = re.subn(r'<script src="/fmt-booking-accounts\.js(\?v=[0-9a-f]+)?" defer></script>', tag, t)
        if n != 1:
            sys.exit(f'{p.name}: fmt-booking-accounts.js tag found {n} times, expected 1: stop and check')
        pages[p] = t2
    print('script tag ?v=' + ver + ':', ', '.join(p.name for p in pages))

    if MODE == 'apply':
        bundle.write_text(s, encoding='utf-8')
        for p, t in pages.items():
            p.write_text(t, encoding='utf-8')
        print('SITE-APPLIED (now run name_bundle.py)')
    else:
        print('SITE-CHECK-OK')


if __name__ == '__main__':
    main()
