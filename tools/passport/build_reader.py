#!/usr/bin/env python3
"""Builds the passport reader from tools/passport/fmt-passport.src.js.

Writes backend/public/ocr/fmt-passport.js (served next to the self-hosted
tesseract.js / pdf.js files and loaded by the portal, storefronts and the app).
Run from the repo root:  python3 tools/passport/build_reader.py
"""
import json
import pathlib

ROOT = pathlib.Path(__file__).resolve().parents[2]
HERE = ROOT / 'tools' / 'passport'
src = (HERE / 'fmt-passport.src.js').read_text(encoding='utf-8')
iso2 = json.dumps(json.loads((HERE / 'iso2.json').read_text(encoding='utf-8')), ensure_ascii=False, separators=(',', ':'))
icao = json.dumps(json.loads((HERE / 'icao.json').read_text(encoding='utf-8')), separators=(',', ':'))
out = src.replace('__ISO2__', iso2).replace('__ICAO__', icao)
(ROOT / 'backend' / 'public' / 'ocr' / 'fmt-passport.js').write_text(out, encoding='utf-8')
print('backend/public/ocr/fmt-passport.js', len(out), 'bytes')
