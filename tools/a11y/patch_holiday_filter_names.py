#!/usr/bin/env python3
"""Give the Holidays page filter boxes their own names (audit, 30 Dec 2026).

The region, country, package type and sort boxes on /packages had no label,
so screen readers read out the trip-length box's options as their name. This
adds an aria-label to each <select>, found by its first option's text.

  patch_holiday_filter_names.py <web root>            patch the bundle(s)
  patch_holiday_filter_names.py <web root> --check    report only

Safe to run twice: a box that already has a name is left alone.
"""
import glob
import os
import sys

NAMES = [
    ('Domestic & International', 'Domestic or international'),
    ('All countries', 'Country'),
    ('All package types', 'Package type'),
    ('Latest first', 'Sort packages'),
]
OPEN = '(`select`,{'


def patch(src: str):
    done, changed = [], 0
    for first, label in NAMES:
        anchor = 'children:`%s`' % first
        if src.count(anchor) != 1:
            done.append('%s: %d matches, skipped' % (label, src.count(anchor)))
            continue
        at = src.index(anchor)
        start = src.rfind(OPEN, 0, at)
        if start < 0 or at - start > 600:
            done.append('%s: box not found, skipped' % label)
            continue
        head = start + len(OPEN)
        if '"aria-label"' in src[head:at]:
            done.append('%s: already named' % label)
            continue
        src = src[:head] + '"aria-label":`%s`,' % label + src[head:]
        changed += 1
        done.append('%s: named' % label)
    return src, changed, done


def main():
    root, check = sys.argv[1], '--check' in sys.argv
    bundles = [b for b in glob.glob(os.path.join(root, 'assets', 'index-*.js')) if 'children:`All package types`' in open(b, encoding='utf-8').read()]
    if not bundles:
        print('holiday filter names: no bundle with the Holidays filters found')
        sys.exit(1)
    for b in bundles:
        src = open(b, encoding='utf-8').read()
        out, changed, notes = patch(src)
        print('%s: %s' % (os.path.basename(b), '; '.join(notes)))
        if changed and not check:
            open(b, 'w', encoding='utf-8').write(out)


if __name__ == '__main__':
    main()
