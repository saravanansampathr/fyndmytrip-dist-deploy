#!/usr/bin/env python3
"""Accounts list (tenant list layer, already in the bundle on the server): the account
name cell carries data-fmt-profile, so a click opens the account's profile (Dec 28 2026).
Same change as tools/tenant-list/tenant_list.src.js. Safe to re-run.

Usage: python3 tenant_name_link.py <site_dir> [check]
"""
import re
import sys
from pathlib import Path

site = Path(sys.argv[1])
check = len(sys.argv) > 2 and sys.argv[2] == 'check'
main = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', (site / 'index.html').read_text(encoding='utf-8')).group(1)
p = site / 'assets' / main
s = p.read_text(encoding='utf-8')
old = 'fmtH(`td`, {className: `tl-name`, title: tip}'
new = 'fmtH(`td`, {className: `tl-name`, title: tip, "data-fmt-profile": `account:${e.id}`}'
if new in s:
    print(f'accounts list name link: already in {main}')
    sys.exit(0)
if s.count(old) != 1:
    sys.exit(f'STOP: accounts list name cell found {s.count(old)} times in {main}: check by hand')
if check:
    print(f'accounts list name link: can apply to {main}')
    sys.exit(0)
p.write_text(s.replace(old, new, 1), encoding='utf-8')
print(f'accounts list name link applied to {main} (run name_bundle.py next)')
