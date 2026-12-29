#!/usr/bin/env python3
"""Storefront (white-label partner sites): prefix only on the flight and bus
traveller forms (no gender box, no Dr); a passport scan sets Mr/Ms.
The server fills gender from the prefix.

Usage: python3 patch_store_prefix.py <store dir> check|apply
"""
import sys
from pathlib import Path

EDITS = [
    ("['title', 'Title', 'select', ['Mr', 'Mrs', 'Ms', 'Miss', 'Master', 'Dr']], ['first_name', 'First name'], ['last_name', 'Last name'], ['gender', 'Gender', 'select', ['male', 'female', 'other']],",
     "['title', 'Title', 'select', ['Mr', 'Mrs', 'Ms', 'Miss', 'Master']], ['first_name', 'First name'], ['last_name', 'Last name'],"),
    ("['title', 'Title', 'select', ['Mr', 'Mrs', 'Ms']], ['name', 'Full name'], ['age', 'Age', 'number'], ['gender', 'Gender', 'select', ['male', 'female']]],",
     "['title', 'Title', 'select', ['Mr', 'Mrs', 'Ms']], ['name', 'Full name'], ['age', 'Age', 'number']],"),
    ("fill: (f, s) => ({ first_name: f.first_name, last_name: f.last_name, gender: f.gender, dob:",
     "fill: (f, s) => ({ title: { female: 'Ms', male: 'Mr' }[f.gender], first_name: f.first_name, last_name: f.last_name, dob:"),
]


def main():
    p = Path(sys.argv[1]) / 'js' / 'services.js'
    mode = sys.argv[2]
    s = p.read_text(encoding='utf-8')
    for i, (old, new) in enumerate(EDITS, 1):
        if s.count(new) == 1:
            print(f'store edit {i}: already done')
        elif s.count(old) == 1:
            s = s.replace(old, new)
            print(f'store edit {i}: can apply')
        else:
            print(f'store edit {i}: anchor not found in {p}: stop and check')
            sys.exit(1)
    if mode == 'apply':
        p.write_text(s, encoding='utf-8')
        print('store prefix edits applied')


if __name__ == '__main__':
    main()
