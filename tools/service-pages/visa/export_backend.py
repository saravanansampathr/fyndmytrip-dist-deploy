#!/usr/bin/env python3
"""Copy the visa document checklists to the API, which emails them
("Email me this checklist" on the Visa page):
    python3 tools/service-pages/visa/export_backend.py
Writes backend/resources/visa/checklists.json from catalogue.json (the same
source as the website's /visa-info/<cc>.json). Run it after catalogue.json
changes; tools/service-pages/visa/export_backend.py --check fails when the
copy is out of date.
"""
import json
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
OUT = HERE.parents[2] / 'backend' / 'resources' / 'visa' / 'checklists.json'
cat = json.loads((HERE / 'catalogue.json').read_text(encoding='utf-8'))
data = {cc.upper(): {k: c[k] for k in ('name', 'types', 'docs')} for cc, c in sorted(cat.items())}
text = json.dumps(data, ensure_ascii=False, separators=(',', ':'), sort_keys=True) + '\n'
if '--check' in sys.argv:
    ok = OUT.exists() and OUT.read_text(encoding='utf-8') == text
    print('visa checklists for the API:', 'OK' if ok else 'OUT OF DATE (run export_backend.py)')
    sys.exit(0 if ok else 1)
OUT.parent.mkdir(parents=True, exist_ok=True)
OUT.write_text(text, encoding='utf-8')
print(f'visa checklists for the API: {len(data)} countries -> {OUT.relative_to(HERE.parents[2])}')
