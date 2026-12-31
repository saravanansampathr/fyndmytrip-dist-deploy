#!/usr/bin/env python3
"""pax-names-1, storefront part (Dec 31 2026): flight travellers get the
"Passport has only one name" box (js/pax-names.js, copied by the deploy script).
Three anchored edits in js/pages.js: the import, mounting the box on flight
forms, and the check before holding. Already-done edits are skipped.
  python3 patch_store_paxnames.py <store dir> check|apply
"""
import sys
from pathlib import Path

store = Path(sys.argv[1])
mode = sys.argv[2] if len(sys.argv) > 2 else 'check'
p = store / 'js' / 'pages.js'
s = p.read_text(encoding='utf-8')
EDITS = [
    ("import * as paxr from './pax.js';\n",
     "import * as paxr from './pax.js';\nimport * as single from './pax-names.js';\n",
     "import * as single from './pax-names.js';"),
    ("  f.querySelector('[data-login]')?.addEventListener('click', async (e) => {\n",
     "  // Passports with only one name: names filled the way the flight's airline wants (pax-names.js).\n"
     "  if (svc.key === 'flight') single.mountPaxNames(f, pick.offer);\n"
     "  f.querySelector('[data-login]')?.addEventListener('click', async (e) => {\n",
     "single.mountPaxNames(f, pick.offer)"),
    ("    const bad = paxr.problem(pp, rules);\n",
     "    const bad = single.problem(pp) || paxr.problem(pp, rules);\n",
     "single.problem(pp) || paxr.problem"),
]
bad = 0
for old, new, marker in EDITS:
    if marker in s:
        print(f'pages.js: already done ({marker[:40]})')
        continue
    n = s.count(old)
    if n != 1:
        print(f'pages.js: anchor found {n}x, expected 1 ({old.strip()[:50]})')
        bad += 1
        continue
    print(f'pages.js: will change ({marker[:40]})')
    s = s.replace(old, new, 1)
if bad:
    print('STOP: storefront pages.js is not the one this release expects; nothing written')
    sys.exit(1)
if mode == 'apply':
    p.write_text(s, encoding='utf-8')
    print('storefront: APPLIED')
else:
    print('storefront: CHECK-OK')
