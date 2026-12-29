#!/usr/bin/env python3
"""Swap one or more layer sources inside the site bundle already on the server.

The build puts each layer's source into the main bundle as one block
(patch_*.py: src.strip() + 'function Use(){'). A small fix to a layer is
shipped as the old block and the new block: the old one must be found
exactly once (or the new one already be there). Nothing else in the bundle
changes, so other releases' layers on the server stay as they are.
Where the build rewrote parts of a layer as it put it in (home polish fills
in its landmark data), the changed lines are swapped one by one instead:
each old line must be found exactly once.

Usage: python3 swap_layers.py <site dir> check|apply <name>...
  (reads layers/<name>.old.js and layers/<name>.new.js next to this file)
After apply, run name_bundle.py so browsers fetch the new file.
"""
import difflib
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent


def by_lines(s, old, new):
    a, b = old.split('\n'), new.split('\n')
    pairs = []
    for tag, i1, i2, j1, j2 in difflib.SequenceMatcher(None, a, b, autojunk=False).get_opcodes():
        if tag == 'equal':
            continue
        if tag != 'replace' or i2 - i1 != j2 - j1:
            return s, 'neither version found, and the change is not line for line: stop and check'
        pairs += list(zip(a[i1:i2], b[j1:j2]))
    if all(len(o) > 40 and s.count(n) == 1 and s.count(o) == 0 for o, n in pairs):
        return s, 'already the new version (changed lines)'
    if not all(len(o) > 40 and s.count(o) == 1 for o, n in pairs):
        return s, 'neither version found in the bundle: the site has another build, stop and check'
    for o, n in pairs:
        s = s.replace(o, n)
    return s, f'old lines found, can swap {len(pairs)} line(s)'


def main():
    site, mode, names = Path(sys.argv[1]), sys.argv[2], sys.argv[3:]
    html = (site / 'index.html').read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    bundle = site / 'assets' / main_name
    s = bundle.read_text(encoding='utf-8')
    bad = False
    for n in names:
        old = (HERE / 'layers' / f'{n}.old.js').read_text(encoding='utf-8').strip()
        new = (HERE / 'layers' / f'{n}.new.js').read_text(encoding='utf-8').strip()
        if s.count(new) == 1:
            print(f'{n}: already the new version')
        elif s.count(old) == 1:
            print(f'{n}: old version found, can swap')
            s = s.replace(old, new)
        else:
            s, how = by_lines(s, old, new)
            print(f'{n}: {how}')
            bad = bad or how.startswith('neither')
    if bad:
        sys.exit(1)
    if mode == 'apply':
        bundle.write_text(s, encoding='utf-8')
        print(f'layers swapped in {main_name}')


if __name__ == '__main__':
    main()
