#!/usr/bin/env python3
"""Audit-5 site change, applied to the portal already on the server (Dec 30 2026).

Adds to the main bundle (assets/index-*.js):
  - My Trips: "Cancel some travellers" (pax_cancel.js), the travellers' cancelled /
    asked state, and the button that opens it
  - the staff page /traveller-cancellations (traveller_cancellations.js), its route
    and its menu entry
and adds /traveller-cancellations to robots.txt. Run name_bundle.py afterwards.
  python3 patch_traveller_cancel_site.py <site dir> [--check]
Each change is found by an exact piece of the current bundle; if one is missing or
appears twice nothing is written.
"""
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
site = Path(sys.argv[1])
check = '--check' in sys.argv
html = (site / 'index.html').read_text(encoding='utf-8')
main = site / 'assets' / re.search(r'/assets/(index-[0-9a-f]+\.js)', html).group(1)
s = main.read_text(encoding='utf-8')

PAX = (HERE / 'pax_cancel.js').read_text(encoding='utf-8')
STAFF = (HERE / 'traveller_cancellations.js').read_text(encoding='utf-8').strip() + '\n'
TRIP = 'function FmtTripActions({booking:b}){'
EDITS = [
    ('My Trips: cancel some travellers', TRIP, PAX + TRIP),
    ('My Trips: show when there is something to show',
     'if(!b.pay_path&&!b.can_cancel)return null;',
     'let paxNotes=(b.travellers||[]).filter(t=>t.cancelled||t.cancel_requested);\n'
     'if(!b.pay_path&&!b.can_cancel&&!b.can_cancel_travellers&&!paxNotes.length)return null;'),
    ('My Trips: travellers cancelled or asked',
     'mode===`pay`&&(0,U.jsx)(FmtHolidayPay,{booking:{...b,status:`held`}',
     'paxNotes.length>0&&(0,U.jsx)(`ul`,{className:`space-y-1 text-xs`,"data-testid":`pax-cancel-status`,children:paxNotes.map(t=>(0,U.jsx)(`li`,{className:t.cancelled?`text-slate-500 line-through`:`text-amber-700`,children:t.name+(t.cancelled?` · cancelled`:` · cancellation asked, our team is confirming the refund`)},t.id))}),\n'
     'mode===`pax`&&(0,U.jsx)(FmtPaxCancel,{booking:b,onClose:()=>setMode(null),onDone:m=>{setDone(m);refresh()}}),\n'
     'mode===`pay`&&(0,U.jsx)(FmtHolidayPay,{booking:{...b,status:`held`}'),
    ('My Trips: open button',
     'b.can_cancel&&(0,U.jsx)(J,{variant:`secondary`,onClick:openCancel',
     'b.can_cancel_travellers&&(0,U.jsx)(J,{variant:`secondary`,onClick:()=>{setErr(null);setMode(`pax`)},"data-testid":`pax-cancel-open`,children:`Cancel some travellers`}),\n'
     'b.can_cancel&&(0,U.jsx)(J,{variant:`secondary`,onClick:openCancel'),
    ('staff page', 'function Use(){', STAFF + 'function Use(){'),
    ('staff page route',
     '(0,U.jsx)(H,{path:`/money-approvals`,element:(0,U.jsx)(FmtMoneyApprovalsPage,{})})',
     '(0,U.jsx)(H,{path:`/money-approvals`,element:(0,U.jsx)(FmtMoneyApprovalsPage,{})}),(0,U.jsx)(H,{path:`/traveller-cancellations`,element:(0,U.jsx)(FmtTravellerCancellationsPage,{})})'),
    ('staff menu entry',
     '{to:`/money-approvals`,label:`Money approvals`,icon:`✅`,roles:[`super_admin`,`staff`]}',
     '{to:`/money-approvals`,label:`Money approvals`,icon:`✅`,roles:[`super_admin`,`staff`]},{to:`/traveller-cancellations`,label:`Traveller cancellations`,icon:`🧳`,roles:[`super_admin`,`staff`]}'),
]

if 'FmtPaxCancel' in s or 'FmtTravellerCancellationsPage' in s:
    print('bundle: already has the traveller cancellation screens')
    sys.exit(0)
bad = 0
for name, old, new in EDITS:
    n = s.count(old)
    print(f'{name}: found {n}' + ('' if n == 1 else '  <- expected 1'))
    bad += n != 1
if bad:
    print('STOP: the bundle is not the one this release expects; nothing written')
    sys.exit(1)
if check:
    print('bundle: ready')
    sys.exit(0)
for _, old, new in EDITS:
    s = s.replace(old, new, 1)
main.write_text(s, encoding='utf-8')

robots = site / 'robots.txt'
if robots.exists():
    r = robots.read_text(encoding='utf-8')
    if 'Disallow: /traveller-cancellations' not in r:
        r = r.replace('Disallow: /verify-card\n', 'Disallow: /traveller-cancellations\nDisallow: /verify-card\n', 1) if 'Disallow: /verify-card\n' in r else r.rstrip('\n') + '\nDisallow: /traveller-cancellations\n'
        robots.write_text(r, encoding='utf-8')
print('bundle: traveller cancellation screens added to', main.name)
