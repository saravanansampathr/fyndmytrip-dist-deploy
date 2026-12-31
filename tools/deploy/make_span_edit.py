#!/usr/bin/env python3
"""One anchored edit per file that spans every change between two commits.

For files where make_anchored_edits.py can't split the changes (a change that only
removes lines, far from the others, has no new line to use as a marker), this makes a
single edit from the first changed line to the last, with a few lines of context.

Usage: python3 tools/deploy/make_span_edit.py <base> <head> <out.json> <path>...
"""
import difflib
import json
import subprocess
import sys


def show(rev, path):
    return subprocess.run(['git', 'show', f'{rev}:{path}'], capture_output=True, text=True, check=True).stdout


def span_edit(path, old, new):
    a, b = old.splitlines(keepends=True), new.splitlines(keepends=True)
    ops = [o for o in difflib.SequenceMatcher(None, a, b, autojunk=False).get_opcodes() if o[0] != 'equal']
    i1, j1 = ops[0][1], ops[0][3]
    i2, j2 = ops[-1][2], ops[-1][4]
    ctx = 2
    while True:
        lo, hi = max(0, i1 - ctx), min(len(a), i2 + ctx)
        anchor = ''.join(a[lo:hi])
        if old.count(anchor) == 1:
            break
        ctx += 1
    text = ''.join(a[lo:i1]) + ''.join(b[j1:j2]) + ''.join(a[i2:hi])
    added = [l.strip() for l in b[j1:j2] if len(l.strip()) > 12 and l.strip() not in old and new.count(l) == 1]
    if not added:
        raise SystemExit(f'{path}: no new line to use as a marker')
    assert old.replace(anchor, text, 1) == new
    return {'file': path.removeprefix('backend/'), 'anchor': anchor, 'text': text, 'marker': added[0]}


if __name__ == '__main__':
    base, head, dest, *paths = sys.argv[1:]
    edits = [span_edit(p, show(base, p), show(head, p)) for p in paths]
    json.dump(edits, open(dest, 'w'), indent=1, ensure_ascii=False)
    print(f'{len(edits)} edits -> {dest}')
