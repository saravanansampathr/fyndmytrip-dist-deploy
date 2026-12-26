#!/usr/bin/env python3
"""Turns one commit's changes to existing API files into edits.json for apply_edits.php.
Each changed block becomes {file, anchor, text, marker}: the anchor is the old block with
two lines of context on each side, so the edit lands only where the old code still stands
and changes made by other releases to the same file stay.
    python3 deploy/fixes-1/make_api_edits.py <commit> <file under backend/> ... > edits.json
"""
import difflib
import json
import subprocess
import sys

commit, files = sys.argv[1], sys.argv[2:]
show = lambda rev, f: subprocess.run(['git', 'show', f'{rev}:backend/{f}'], capture_output=True, text=True, check=True).stdout
edits = []
for f in files:
    old, new = show(commit + '^', f).splitlines(True), show(commit, f).splitlines(True)
    for tag, i1, i2, j1, j2 in difflib.SequenceMatcher(None, old, new, autojunk=False).get_opcodes():
        if tag == 'equal':
            continue
        a, b = max(i1 - 2, 0), min(i2 + 2, len(old))
        anchor = ''.join(old[a:b])
        text = ''.join(old[a:i1] + new[j1:j2] + old[i2:b])
        added = sorted((l.strip() for l in new[j1:j2] if l.strip()), key=len, reverse=True)
        if not added:
            sys.exit(f'{f}: a block only deletes lines; write that edit by hand')
        edits.append({'file': f, 'anchor': anchor, 'text': text, 'marker': added[0]})
json.dump(edits, sys.stdout, indent=1)
print()
