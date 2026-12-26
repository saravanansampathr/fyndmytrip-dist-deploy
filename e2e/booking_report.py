#!/usr/bin/env python3
"""Pass/fail report for the booking test run (.github/workflows/booking-tests.yml):
reads every *_results.json the suites wrote into $RESULTS_DIR and the exit code of each
suite (steps.txt), and writes report.md (also shown on the run's summary page).
    python3 e2e/booking_report.py <results dir>
"""
import json
import sys
from pathlib import Path

R = Path(sys.argv[1])
rows, total, failed = [], 0, 0


def norm(items):
    out = []
    for it in items:
        name = it.get('n') or it.get('check') or it.get('name') or str(it)[:80]
        ok = it.get('ok', it.get('pass', False))
        out.append((name, bool(ok), it.get('d') or it.get('detail') or ''))
    return out


for f in sorted(list(R.glob('*_results.json')) + list(R.glob('ux-quality.json')) + list(R.parent.glob('storefront_results.json'))):
    data = json.loads(f.read_text(encoding='utf-8'))
    items = data.get('results', data) if isinstance(data, dict) else data
    if not isinstance(items, list):
        continue
    checks = norm(items)
    bad = [c for c in checks if not c[1]]
    total += len(checks)
    failed += len(bad)
    rows.append((f.stem.replace('_results', ''), len(checks) - len(bad), len(bad), bad))

steps = (R / 'steps.txt').read_text(encoding='utf-8').splitlines() if (R / 'steps.txt').exists() else []
lines = ['# Booking tests', '', f'**{total - failed} of {total} checks passed, {failed} failed.**', '',
         '| Suite | Passed | Failed |', '|---|---|---|']
lines += [f'| {name} | {p} | {b} |' for name, p, b, _ in rows]
if steps:
    lines += ['', '| Step | Result |', '|---|---|'] + [f'| {s.split("=")[0]} | {"pass" if s.endswith("=0") else "FAIL (exit " + s.split("=")[-1] + ")"} |' for s in steps]
for name, _, _, bad in rows:
    if bad:
        lines += ['', f'## Failed in {name}', ''] + [f'- {n}: {str(d)[:300]}' for n, _, d in bad]
(R / 'report.md').write_text('\n'.join(lines) + '\n', encoding='utf-8')
print('\n'.join(lines))
