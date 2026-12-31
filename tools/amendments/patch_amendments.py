#!/usr/bin/env python3
"""Amendment desk screens for the compiled portal (31 Dec 2026).

Adds to the main bundle (assets/index-*.js):
  - amendments.src.js: the request form, the booker's cards, /amendments,
    /amendment-desk (staff) and its settings
  - My Trips: a "Request a change" button on held, confirmed and ticketed bookings
  - routes /amendments and /amendment-desk, a menu entry for everyone
    ("Changes & cancellations") and one for staff ("Amendment desk")
and adds both paths to robots.txt and seo/pages.json (routes and private), so the
server answers them on a direct link.

  python3 tools/amendments/patch_amendments.py <site dir> [--check] [--rename]

Works on frontend/ (tools/build_portal.sh, with --rename) and on the portal
already on the server (deploy/amendments-1, followed by name_bundle.py). Each change
is found by an exact piece of the bundle; if one is missing or appears twice,
nothing is written.
"""
import hashlib
import json
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
site = Path(sys.argv[1])
check = '--check' in sys.argv
html_p = site / 'index.html'
html = html_p.read_text(encoding='utf-8')
main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
main = site / 'assets' / main_name
s = main.read_text(encoding='utf-8')

SRC = (HERE / 'amendments.src.js').read_text(encoding='utf-8').strip() + '\n'
TRIP = 'function FmtTripActions({booking:b}){'
ACTIVE = '[`held`,`confirmed`,`ticketed`].includes(b.status)'
EDITS = [
    ('screens', TRIP, SRC + TRIP),
    ('My Trips: show for bookings that can change',
     'if(!b.pay_path&&!b.can_cancel&&!b.can_cancel_travellers&&!paxNotes.length)return null;',
     'if(!b.pay_path&&!b.can_cancel&&!b.can_cancel_travellers&&!paxNotes.length&&!' + ACTIVE + ')return null;'),
    ('My Trips: request form',
     'mode===`pax`&&(0,U.jsx)(FmtPaxCancel,',
     'mode===`amend`&&(0,U.jsx)(FmtAmendAsk,{booking:b,onClose:()=>setMode(null),onDone:m=>{setDone(m);refresh()}}),\nmode===`pax`&&(0,U.jsx)(FmtPaxCancel,'),
    ('My Trips: button',
     'b.can_cancel_travellers&&(0,U.jsx)(J,{variant:`secondary`,onClick:()=>{setErr(null);setMode(`pax`)}',
     ACTIVE + '&&(0,U.jsx)(J,{variant:`secondary`,onClick:()=>{setErr(null);setMode(`amend`)},"data-testid":`amend-open`,children:`Request a change`}),\n'
     'b.can_cancel_travellers&&(0,U.jsx)(J,{variant:`secondary`,onClick:()=>{setErr(null);setMode(`pax`)}'),
    ('routes',
     '(0,U.jsx)(H,{path:`/traveller-cancellations`,element:(0,U.jsx)(FmtTravellerCancellationsPage,{})})',
     '(0,U.jsx)(H,{path:`/traveller-cancellations`,element:(0,U.jsx)(FmtTravellerCancellationsPage,{})}),'
     '(0,U.jsx)(H,{path:`/amendments`,element:(0,U.jsx)(FmtAmendmentsPage,{})}),(0,U.jsx)(H,{path:`/amendment-desk`,element:(0,U.jsx)(FmtAmendmentDeskPage,{})})'),
    ('staff menu',
     '{to:`/traveller-cancellations`,label:`Traveller cancellations`,icon:`🧳`,roles:[`super_admin`,`staff`]}',
     '{to:`/traveller-cancellations`,label:`Traveller cancellations`,icon:`🧳`,roles:[`super_admin`,`staff`]},{to:`/amendment-desk`,label:`Amendment desk`,icon:`🛠`,roles:[`super_admin`,`staff`]}'),
    ('menu for everyone',
     '{to:`/my-bookings`,label:`My Trips`,icon:`▤`}',
     '{to:`/my-bookings`,label:`My Trips`,icon:`▤`},{to:`/amendments`,label:`Changes & cancellations`,icon:`✎`}'),
]
PATHS = ['/amendments', '/amendment-desk']

if 'FmtAmendmentDeskPage' in s:
    print('bundle: already has the amendment screens')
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

if '--rename' in sys.argv:
    new_name = f'index-{hashlib.sha256(s.encode()).hexdigest()[:8]}.js'
    for chunk in sorted((site / 'assets').glob('*.js')):
        if chunk.name != main_name and main_name in (c := chunk.read_text(encoding='utf-8')):
            chunk.write_text(c.replace(main_name, new_name), encoding='utf-8')
    main.unlink()
    main = site / 'assets' / new_name
    for page in [html_p, site / 'seo' / 'shell.html']:
        if page.exists():
            page.write_text(page.read_text(encoding='utf-8').replace(main_name, new_name), encoding='utf-8')
main.write_text(s, encoding='utf-8')

robots = site / 'robots.txt'
if robots.exists():
    r = robots.read_text(encoding='utf-8')
    for p in PATHS:
        if f'Disallow: {p}\n' not in r:
            r = r.replace('Disallow: /verify-card\n', f'Disallow: {p}\nDisallow: /verify-card\n', 1) if 'Disallow: /verify-card\n' in r else r.rstrip('\n') + f'\nDisallow: {p}\n'
    robots.write_text(r, encoding='utf-8')
pages = site / 'seo' / 'pages.json'
if pages.exists():
    d = json.loads(pages.read_text(encoding='utf-8'))
    for key in ('routes', 'private'):
        for p in PATHS:
            if p not in d.get(key, []):
                d.setdefault(key, []).append(p)
    pages.write_text(json.dumps(d, ensure_ascii=False, indent=4), encoding='utf-8')
print('bundle: amendment screens added to', main.name)
