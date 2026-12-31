#!/usr/bin/env python3
"""Single-name passengers (Dec 31 2026) for the compiled portal.

Adds to the main bundle (assets/index-*.js):
  - flight passenger form: "Passport has only one name" box under each passenger
    (pax_names.src.js). The traveller picks which name is missing and types the one
    name; the first / last name boxes are filled with the rule of the airline being
    booked and locked, with a note on the format, each later flight's format, and a
    warning for trips to the UAE. name_case and passport_name go to the API, which
    fills the names again for every flight (SingleNameService).
  - Admin page /airline-name-rules (airline_name_rules.src.js), its route and a menu
    entry for FyndMyTrip super admins and staff; robots.txt keeps it out of search.

Works on a fresh build (tools/build_portal.sh, before name_bundle.py) and on the
bundle already on a server (deploy/pax-names-1, then name_bundle.py):
    python3 tools/pax-names/patch_pax_names.py <site or build dir> [--check]
Each change is found by an exact piece of the current bundle; if one is missing or
appears twice nothing is written. The bundle keeps its name; run name_bundle.py after.
"""
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
site = Path(sys.argv[1])
check = '--check' in sys.argv
html = (site / 'index.html').read_text(encoding='utf-8')
main = site / 'assets' / re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
s = main.read_text(encoding='utf-8')
MARK = '/* fyndmytrip single-name passengers layer'

SRC = (HERE / 'pax_names.src.js').read_text(encoding='utf-8').strip() + '\n' \
    + (HERE / 'airline_name_rules.src.js').read_text(encoding='utf-8').strip() + '\n'
MENU = '{to:`/money-approvals`,label:`Money approvals`,icon:`✅`,roles:[`super_admin`,`staff`]}'
ROUTE = '(0,U.jsx)(H,{path:`/money-approvals`,element:(0,U.jsx)(FmtMoneyApprovalsPage,{})})'
EDITS = [
    ('layer code', 'function Use(){', SRC + 'function Use(){'),
    ('passenger form: one-name box',
     ']}),N&&(0,U.jsx)(FmtPaxPassportNote,{last:Ee.travelDate,what:Ce.length>1?',
     ']}),(0,U.jsx)(FmtPaxNameCase,{p:e,i:t,set:ke,legs:Ce}),N&&(0,U.jsx)(FmtPaxPassportNote,{last:Ee.travelDate,what:Ce.length>1?'),
    ('passenger form: first name filled for them',
     '(0,U.jsx)(Y,{id:`first-name-${t}`,label:`First name`,value:e.first_name,',
     '(0,U.jsx)(Y,{id:`first-name-${t}`,label:`First name`,readOnly:fmtNameLocked(e,Ce,`first`),value:e.first_name,'),
    ('passenger form: last name filled for them',
     '(0,U.jsx)(Y,{id:`last-name-${t}`,label:`Last name`,value:e.last_name,',
     '(0,U.jsx)(Y,{id:`last-name-${t}`,label:`Last name`,readOnly:fmtNameLocked(e,Ce,`last`),value:e.last_name,'),
    ('passenger form: one name typed before holding',
     '{let fpe=fmtPaxCheck(j,Te.travelDate,Ee.travelDate,N);if(fpe){c(fpe);return}}',
     '{let fne=fmtNameCheck(j);if(fne){c(fne);return}}{let fpe=fmtPaxCheck(j,Te.travelDate,Ee.travelDate,N);if(fpe){c(fpe);return}}'),
    ('hold request: case and passport name',
     'let e=j.map(e=>({title:e.title,first_name:e.first_name.trim(),',
     'let e=j.map(e=>({title:e.title,name_case:e.name_case||void 0,passport_name:e.name_case?fmtNameClean(e.passport_name):void 0,first_name:e.first_name.trim(),'),
    ('admin page route', ROUTE,
     ROUTE + ',(0,U.jsx)(H,{path:`/airline-name-rules`,element:(0,U.jsx)(FmtAirlineNameRulesPage,{})})'),
    ('admin menu entry', MENU,
     MENU + ',{to:`/airline-name-rules`,label:`Airline name rules`,icon:`✈️`,roles:[`super_admin`,`staff`]}'),
]

if MARK in s:
    print('bundle: already has the single-name passenger layer')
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
    if 'Disallow: /airline-name-rules' not in r:
        r = r.replace('Disallow: /verify-card\n', 'Disallow: /airline-name-rules\nDisallow: /verify-card\n', 1) if 'Disallow: /verify-card\n' in r else r.rstrip('\n') + '\nDisallow: /airline-name-rules\n'
        robots.write_text(r, encoding='utf-8')
print('bundle: single-name passenger layer added to', main.name)
