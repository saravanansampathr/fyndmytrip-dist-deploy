#!/usr/bin/env python3
"""Write the app's visa country list (mobile/src/data/visa_countries.json) from the same
catalogue the website uses, so the app lists every country we help with.

  python3 tools/service-pages/visa/export_app.py [--check]
"""
import importlib.util
import json
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[3]
spec = importlib.util.spec_from_file_location('psp', ROOT / 'tools' / 'service-pages' / 'patch_service_pages.py')
psp = importlib.util.module_from_spec(spec)
sys.argv, argv = [sys.argv[0], str(ROOT / 'frontend')], sys.argv
spec.loader.exec_module(psp)
sys.argv = argv
OUT = ROOT / 'mobile' / 'src' / 'data' / 'visa_countries.json'
rows = [{k: p.get(k) for k in ('cc', 'name', 'short', 'region', 'kind', 'pt')} for p in psp.visa_places()]
text = json.dumps(rows, ensure_ascii=False, separators=(',', ':'))
if '--check' in argv:
    sys.exit(0 if OUT.read_text(encoding='utf-8') == text else f'{OUT} is out of date: run export_app.py')
OUT.write_text(text, encoding='utf-8')
print(f'{OUT.relative_to(ROOT)}: {len(rows)} countries')
