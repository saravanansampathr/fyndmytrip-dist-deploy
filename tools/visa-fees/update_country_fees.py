#!/usr/bin/env python3
"""Refresh backend/database/data/visa_country_fees.json from the 28 Dec 2026 embassy-fee research.

    python3 tools/visa-fees/update_country_fees.py <research.csv> [--write]

Only rows the research marks high or medium confidence change. Low-confidence and
unfinished rows (no fee, or no rupee amount) keep what the file already has, for the
visa team to check by hand. The visa fee here is what the embassy or its official
e-visa portal charges: where the research lists a fixed must-pay government part
beside the fee (Canada biometrics, New Zealand levies, Malaysia eVISA processing,
UAE VAT, Morocco tourism charge), it is added in, so a price never comes out short.
Visa-centre (VFS/BLS) charges and insurance are not embassy fees and stay out.
"""
import csv
import json
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
OUT = ROOT / 'backend' / 'database' / 'data' / 'visa_country_fees.json'
CHECKED = '2026-12-28'
FX_SOURCE = 'x-rates.com, 28 Dec 2026, unless the official India page lists rupees'

# Fixed government parts paid with the visa fee: (amount in the fee's currency, label).
EXTRAS = {
    'CA': (85, 'biometrics CAD 85'),
    'NZ': (141, 'immigration levy NZD 41 + visitor levy NZD 100'),
    'MY': (105, 'eVISA processing fee RM 105'),
    'AE': (10, '5% VAT AED 10'),
}
EXTRAS_INR = {'MA': (140, 'tourism promotional charge INR 140')}
FREE_RULES = {'visa-free'}


def num(s):
    s = (s or '').strip().replace(',', '')
    try:
        return float(s)
    except ValueError:
        return None


def main():
    research, write = sys.argv[1], '--write' in sys.argv
    data = json.loads(OUT.read_text(encoding='utf-8'))
    rows = {r['country_code']: r for r in data['rows']}
    changes = []
    for r in csv.DictReader(open(research, encoding='utf-8')):
        cc = r['ISO'].strip().upper()
        if not cc or r['Confidence'].startswith('low'):
            continue
        old = rows.get(cc) or {'country_code': cc}
        fee, cur, inr = num(r['Govt / embassy fee']), r['Currency'].strip().upper(), num(r['Govt fee in INR'])
        rule = r['Entry rule for Indians'].strip()
        new = dict(old)
        label = r['Visa type'].strip()
        notes = r['Notes'].strip()
        if rule in FREE_RULES or (fee == 0 and inr in (0, None)):
            new.update(status='free', visa_label=label or rule, fee_amount=0, fee_currency=cur or None, fee_inr=0, fx_rate=None)
        elif fee and inr:
            fx = inr / fee if cur != 'INR' else 1.0
            extra_note = []
            if cc in EXTRAS:
                add, what = EXTRAS[cc]
                fee, inr = fee + add, round(inr + add * fx)
                extra_note.append(f'includes {what}')
            if cc in EXTRAS_INR:
                add, what = EXTRAS_INR[cc]
                inr = round(inr + add)
                extra_note.append(f'includes {what}')
            new.update(status='fee', visa_label=label, fee_amount=round(fee, 2), fee_currency=cur, fee_inr=round(inr),
                       fx_rate=None if cur == 'INR' else round(fx, 6))
            if extra_note:
                notes = ('; '.join(extra_note) + '. ' + notes).strip()
        else:
            continue  # no usable amount: keep the row as it is
        new.update(source_url=r['Official source'].strip() or old.get('source_url'), checked_on=CHECKED,
                   notes=(notes[:480] + ('…' if len(notes) > 480 else '')) or old.get('notes'))
        if {k: new.get(k) for k in ('status', 'fee_inr')} != {k: old.get(k) for k in ('status', 'fee_inr')}:
            changes.append((cc, old.get('status'), old.get('fee_inr'), new['status'], new['fee_inr']))
        rows[cc] = new
    data['rows'] = [rows[k] for k in sorted(rows)]
    data['checked_on'] = CHECKED
    data['fx_source'] = FX_SOURCE
    for c in changes:
        print('%s: %s %s -> %s %s' % c)
    print(f'{len(changes)} countries change')
    if write:
        OUT.write_text(json.dumps(data, ensure_ascii=False, indent=1) + '\n', encoding='utf-8')
        print('written', OUT.relative_to(ROOT))


if __name__ == '__main__':
    main()
