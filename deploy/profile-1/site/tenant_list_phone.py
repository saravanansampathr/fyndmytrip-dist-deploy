#!/usr/bin/env python3
"""Accounts list on phones (Dec 28 2026): add the sideways-scroll rule to the site's
assets/fmt-tenants-*.css, so a wide row no longer makes the page wider than the phone.
Safe to re-run.  Usage: python3 tenant_list_phone.py <site_dir> [check]"""
import pathlib
import sys

ROOT = pathlib.Path(sys.argv[1])
CHECK = len(sys.argv) > 2 and sys.argv[2] == 'check'
MARK = '/* Phones (Dec 28): the list scrolls sideways'
RULE = ('\n' + MARK + ' inside its box, so the page stays phone-width\n'
        '   instead of zooming out (a wide row made the whole page wider than the screen). */\n'
        '@media (max-width: 760px) { .fmt-tl-wrap { overflow-x: auto; -webkit-overflow-scrolling: touch; } }\n'
        '/* Phones: the heading row above the list ("Accounts" with its link) wraps instead of running off the screen. */\n'
        '@media (max-width: 640px) { main:has(.fmt-tl-wrap) .flex.items-center.justify-between { flex-wrap: wrap; gap: 8px 12px; } main:has(.fmt-tl-wrap) .flex.items-center.justify-between > * { min-width: 0; } }\n')
files = sorted((ROOT / 'assets').glob('fmt-tenants-*.css'))
if len(files) != 1:
    print(f'accounts list css: found {len(files)} files: stop and check')
    sys.exit(1)
css = files[0].read_text(encoding='utf-8')
if MARK in css:
    print(f'accounts list phone rule: already in {files[0].name}')
elif CHECK:
    print(f'accounts list phone rule: can add to {files[0].name}')
else:
    files[0].write_text(css.rstrip('\n') + '\n' + RULE, encoding='utf-8')
    print(f'accounts list phone rule: added to {files[0].name}')
