#!/usr/bin/env python3
"""Staff sign-in code by email (Dec 28 2026): the portal's second sign-in step shows the API's
own words ("We sent a 6-digit sign-in code to s•••n@…") when the code went by email, and keeps
the authenticator-app wording otherwise. One small edit in the main bundle. Safe to re-run.

Usage: python3 tools/login-code/patch_login_code.py <site_dir> [check]
"""
import re
import sys
from pathlib import Path

site = Path(sys.argv[1])
check = len(sys.argv) > 2 and sys.argv[2] == 'check'
main = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', (site / 'index.html').read_text(encoding='utf-8')).group(1)
p = site / 'assets' / main
s = p.read_text(encoding='utf-8')
OLD = 'let c=prompt(`Enter the 6-digit code from your authenticator app (or a recovery code):`)'
NEW = 'let c=prompt(n.response.data.two_factor_method===`email`?n.response.data.message:`Enter the 6-digit code from your authenticator app (or a recovery code):`)'
if NEW in s:
    print(f'login code wording: already in {main}')
    sys.exit(0)
if s.count(OLD) != 1:
    sys.exit(f'STOP: sign-in code prompt found {s.count(OLD)} times in {main}: check by hand')
if check:
    print(f'login code wording: can apply to {main}')
    sys.exit(0)
p.write_text(s.replace(OLD, NEW, 1), encoding='utf-8')
print(f'login code wording applied to {main} (run name_bundle.py next)')
