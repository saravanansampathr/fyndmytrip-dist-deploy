#!/usr/bin/env python3
"""Takes supplier names out of the website files every visitor downloads (Jan 2027).

The owner's rule: the public must never learn which suppliers FyndMyTrip uses. Staff
screens load supplier names from the API after sign-in; the texts below were hints on
those screens, but they sat in the public files. This script swaps them for neutral
words in the main bundle (assets/index-*.js named in index.html) and the extra portal
files, then checks that no supplier name is left.

    python3 patch_supplier_names.py <site folder> [--check]

Runs on the server's Python 3.6 and is safe to run again (it only swaps what is there).
Exit 1 when a supplier name is still in a public file afterwards.
"""
import re
import sys
from pathlib import Path

# (file pattern, old text, new text). Old texts that are not there are skipped.
SWAPS = [
    ('bundle', 'Connect TBO, TripJack, Akbar Travels or your own custom supplier', 'Connect a supplier or your own custom supplier'),
    ('bundle', 'placeholder:`e.g. AKBAR or TBO \u2014 blank applies to every supplier`', 'placeholder:`Supplier code from Suppliers \u2014 blank applies to every supplier`'),
    ('bundle', 'placeholder:`e.g. AKBAR`', 'placeholder:`Supplier code`'),
    ('bundle', '(for example Akbar for flights, OYO for hotels)', '(for example one for flights and another for hotels)'),
    ('bundle', '`Supplier code, e.g. TBO`', '`Supplier code`'),
    ('bundle', '"16 of 18 on \u00b7 off: OYO, TBO"', '"16 of 18 on \u00b7 off: and their names"'),
    ('bundle', '(for example TRIPJACK = amendments@\u2026)', '(for example SUPPLIER1 = amendments@\u2026)'),
    ('fmt-booking-accounts.js', 'placeholder="e.g. TRIPJACK"', 'placeholder="Supplier code"'),
    ('fmt-data-transfer.js', "{ options: ['manual', 'akbar', 'tripjack'] }", "{ example: 'manual', help: 'manual, or the supplier code from Admin > Suppliers' }"),
    ('fmt-gaps.js', 'partner finance pages from the TripJack comparison', 'partner finance pages from the supplier comparison'),
]
NAMES = re.compile(r'trip\s?jack|tripsafe|akbar\s?travels|\bakbar\b|\bTBO\b|\bOYO\b|fabhotels|riya\s?travel', re.I)
EXTRA = ['fmt-booking-accounts.js', 'fmt-data-transfer.js', 'fmt-gaps.js']


def main():
    site = Path(sys.argv[1])
    check = '--check' in sys.argv
    html = (site / 'index.html').read_text(encoding='utf-8')
    m = re.search(r'assets/(index-[0-9a-f]+\.js)', html)
    if not m:
        sys.exit('index.html names no main bundle: stop and check')
    files = {'bundle': site / 'assets' / m.group(1)}
    for name in EXTRA:
        if (site / name).exists():
            files[name] = site / name
    # Every other portal file the pages load (checked, not changed).
    for path in sorted(site.glob('fmt-*.js')):
        files.setdefault(path.name, path)
    left = 0
    for key, path in files.items():
        text = path.read_text(encoding='utf-8')
        new = text
        done = 0
        for target, old, repl in SWAPS:
            if target == key and old in new:
                new = new.replace(old, repl)
                done += 1
        rest = sorted(set(x.group(0) for x in NAMES.finditer(new)))
        left += len(rest)
        print('{}: {} text(s) to swap{}'.format(path.name, done, '; still names: ' + ', '.join(rest) if rest else ', no supplier name left'))
        if not check and new != text:
            path.write_text(new, encoding='utf-8')
    if left:
        print('SUPPLIER NAMES LEFT: stop and check')
        sys.exit(1)
    print('supplier names: none in the public files' + (' (check only, nothing changed)' if check else ''))


if __name__ == '__main__':
    main()
