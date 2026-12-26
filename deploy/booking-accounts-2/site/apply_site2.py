#!/usr/bin/env python3
"""Booking accounts 2 on a website that already has booking accounts 1.

Patches the bundle on the server in place of a rebuild, so every layer the
server already has stays:
  - Manage trip: "Booking timeline" shows the trip's steps from the API
    (payment, ticket, refund, messages to the traveller), same text as
    tools/trip-tools/trip_tools.src.js
  - fmt-booking-accounts.js?v=... in index.html and seo/shell.html (new version:
    who sees what, page fits the screen)
Run name_bundle.py afterwards (deploy-ba2.sh does). Safe to run twice.
    python3 apply_site2.py <site dir> check|apply
"""
import hashlib
import pathlib
import re
import sys

S = pathlib.Path(sys.argv[1])
MODE = sys.argv[2] if len(sys.argv) > 2 else 'check'
TIMELINE_OLD = 'fmtP2Card(fmtP2Title(`Booking timeline`),fmtAsH(`ol`,{className:`space-y-3 text-sm`,style:{borderLeft:`2px solid #e2e8f0`,paddingLeft:`1rem`}},...[...b.history,'
TIMELINE_NEW = 'fmtP2Card(fmtP2Title(`Booking timeline`),b.activity&&b.activity.length?fmtAsH(`ol`,{className:`space-y-3 text-sm`,style:{borderLeft:`2px solid #e2e8f0`,paddingLeft:`1rem`},"data-testid":`mt-activity`},...b.activity.map((h,i)=>fmtAsH(`li`,{key:i,style:{position:`relative`}},fmtAsH(`span`,{className:`rounded-full`,style:{position:`absolute`,left:`calc(-1rem - 7px)`,top:`.3rem`,width:`12px`,height:`12px`,background:{good:`#10b981`,bad:`#f43f5e`,warn:`#f59e0b`}[h.tone]||`#0ea5a4`},"aria-hidden":!0}),fmtAsH(`div`,{className:`flex justify-between gap-2`},fmtAsH(`p`,{className:`font-medium text-slate-800`},h.title),h.amount!=null?fmtAsH(`span`,{className:`whitespace-nowrap text-slate-700`},fmtAsMoney(h.amount,b.currency)):null),fmtAsH(`p`,{className:`text-xs text-slate-500`},[fmtTtDate(h.at,!0),h.detail].filter(Boolean).join(` · `))))):fmtAsH(`ol`,{className:`space-y-3 text-sm`,style:{borderLeft:`2px solid #e2e8f0`,paddingLeft:`1rem`}},...[...b.history,'


def main():
    html_p = S / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    bundle = S / 'assets' / main_name
    s = bundle.read_text(encoding='utf-8')
    if 'FmtBookingAccountsPage' not in s:
        sys.exit('booking accounts 1 is not on this site: apply deploy-ba1.sh first')

    if 'mt-activity' in s:
        print('manage trip timeline: already in', main_name)
    else:
        n = s.count(TIMELINE_OLD)
        if n != 1:
            sys.exit(f'manage trip timeline: found {n} times, expected 1: stop and check')
        s = s.replace(TIMELINE_OLD, TIMELINE_NEW, 1)
        print('manage trip timeline: will update')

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
