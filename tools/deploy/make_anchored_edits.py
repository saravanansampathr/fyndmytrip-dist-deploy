#!/usr/bin/env python3
"""Turn the changes between two commits into anchored edits for apply_edits.php.

Each changed block becomes one edit: "anchor" is the old block with a little
context around it, "text" the new block, "marker" a line only the new text has
(so a second run skips it). An edit whose anchor is not unique in the old file
gets more context until it is. Servers that carry other releases' changes in
the same files keep them, as long as the anchors are still there.

Usage: python3 tools/deploy/make_anchored_edits.py <base> <head> <out.json> <path>...
(paths relative to the repo root, e.g. backend/routes/api.php; written relative to backend/)
"""
import difflib
import json
import subprocess
import sys


def show(rev, path):
    return subprocess.run(['git', 'show', f'{rev}:{path}'], capture_output=True, text=True, check=True).stdout


def edits_for(path, old, new):
    a, b = old.splitlines(keepends=True), new.splitlines(keepends=True)
    out = []
    # Changes close together become one edit, so no edit's anchor holds lines another edit changes.
    blocks = []
    for tag, i1, i2, j1, j2 in difflib.SequenceMatcher(None, a, b, autojunk=False).get_opcodes():
        if tag == 'equal':
            continue
        if blocks and i1 - blocks[-1][2] < 12:
            blocks[-1] = ('replace', blocks[-1][1], i2, blocks[-1][3], j2)
        else:
            blocks.append((tag, i1, i2, j1, j2))
    for tag, i1, i2, j1, j2 in blocks:
        # The marker must not be found anywhere in the old file, even inside a longer line,
        # or apply_edits.php would think the edit is already done.
        added = [l for l in b[j1:j2] if len(l.strip()) > 12 and l.strip() not in old and new.count(l) == 1]
        if not added:
            raise SystemExit(f'{path}: change at line {i1 + 1} adds no unique line to use as a marker')
        ctx = 2
        while True:
            lo, hi = max(0, i1 - ctx), min(len(a), i2 + ctx)
            anchor = ''.join(a[lo:hi])
            if anchor and old.count(anchor) == 1:
                break
            ctx += 1
            if ctx > 40:
                raise SystemExit(f'{path}: no unique anchor near line {i1 + 1}')
        text = ''.join(a[lo:i1]) + ''.join(b[j1:j2]) + ''.join(a[i2:hi])
        out.append({'file': path.removeprefix('backend/'), 'anchor': anchor, 'text': text, 'marker': added[0].strip()})
    # Edits are applied one after another on the same text: later anchors must survive earlier edits.
    return out


def main():
    base, head, dest, *paths = sys.argv[1:]
    edits = []
    for p in paths:
        edits += edits_for(p, show(base, p), show(head, p))
    with open(dest, 'w', encoding='utf-8') as f:
        json.dump(edits, f, indent=1, ensure_ascii=False)
    print(f'{len(edits)} edits in {len(paths)} files -> {dest}')


if __name__ == '__main__':
    main()
