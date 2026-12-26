#!/usr/bin/env python3
"""Writes backend/database/data/visa_country_fees.json from research.py: one row per country
our visa desk files for (tools/service-pages/visa/catalogue.json), with the embassy fee for
Indian passport holders converted to rupees at the rates below. Countries without a confirmed
official fee are 'unconfirmed' and keep showing "plus the embassy visa fee" on the site.

    python3 tools/visa-fees/make_data.py
"""
import json
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
REPO = HERE.parents[1]
sys.path.insert(0, str(HERE))
from research import R, UNCONFIRMED  # noqa: E402

CHECKED_ON = '2026-12-23'
# INR per 1 unit, x-rates.com mid-market, 22 Dec 2026 17:40 UTC (JOD from its USD peg, 0.709 JOD = 1 USD).
FX_SOURCE = 'https://www.x-rates.com/table/?from=INR&amount=1 (22 Dec 2026)'
FX = {'INR': 1.0, 'EUR': 99.205538, 'GBP': 118.561729, 'USD': 92.744423, 'CAD': 64.637458, 'AED': 25.253757,
      'THB': 2.721427, 'IDR': 0.005040, 'MYR': 22.212180, 'KZT': 0.200382, 'BHD': 246.660699,
      'AUD': 60.266231, 'NZD': 49.925417, 'JOD': 92.744423 / 0.709}

cat = json.loads((REPO / 'tools/service-pages/visa/catalogue.json').read_text(encoding='utf-8'))
rows = []
for cc in sorted(set(cat) | set(R)):
    if cc in R:
        status, amount, cur, label, src, note = R[cc]
        rate = FX[cur]
        inr = 0 if status == 'free' else round(amount * rate)
        notes = ' '.join(x for x in [note, '' if cur == 'INR' or status == 'free' else f'Converted at {rate:.4f} INR per {cur}, {FX_SOURCE}.'] if x)
        rows.append({'country_code': cc, 'status': status, 'visa_label': label, 'fee_amount': amount, 'fee_currency': cur,
                     'fee_inr': inr, 'fx_rate': None if cur == 'INR' or status == 'free' else round(rate, 6),
                     'source_url': src, 'checked_on': CHECKED_ON, 'notes': notes or None})
    else:
        rows.append({'country_code': cc, 'status': 'unconfirmed', 'visa_label': None, 'fee_amount': None, 'fee_currency': None,
                     'fee_inr': None, 'fx_rate': None, 'source_url': None, 'checked_on': CHECKED_ON,
                     'notes': UNCONFIRMED.get(cc, 'Official fee not confirmed yet: enter it here once the embassy or e-visa site shows it.')})
out = REPO / 'backend/database/data/visa_country_fees.json'
out.parent.mkdir(parents=True, exist_ok=True)
out.write_text(json.dumps({'checked_on': CHECKED_ON, 'fx_source': FX_SOURCE, 'rows': rows}, indent=1, ensure_ascii=False) + '\n', encoding='utf-8')
n = {s: sum(r['status'] == s for r in rows) for s in ('fee', 'free', 'unconfirmed')}
print(f'{out.relative_to(REPO)}: {len(rows)} countries, {n}')
