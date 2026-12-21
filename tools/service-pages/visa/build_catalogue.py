#!/usr/bin/env python3
"""Build visa/catalogue.json: every country our visa desk files for.

Inputs (not committed, re-scrape when supplier lists change):
  RAW/jm_visas.json   visa types, documents and notes per country (supplier 1)
  RAW/ak_visas.json   visa types and documents per country (supplier 2)
  RAW/ccmap.json      {"jm": {name: CC}, "ak": {slug: CC}}

Output: catalogue.json  {CC: {name, types:[...], docs:[...], notes:[...]}}

Rules
- Supplier names, links, phone numbers, e-mails and prices are dropped:
  the page shows our own desk, never a supplier, and never their fees.
- Types: supplier 1 first (structured), supplier 2 when it has none.
- Documents: supplier 1 tabs first, otherwise supplier 2 groups.

Usage: python3 build_catalogue.py RAW_DIR
"""
import json
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
SKIP = {'IN', 'TF'}  # our own country; uninhabited territory

BRAND = re.compile(r'akbar|journey\s*meister|journeymeister|atlys|https?://|www\.|@[a-z0-9-]+\.|'
                   r'\+?\d[\d\s-]{8,}\d|call us|contact us|our team|whatsapp|toll.?free|rs\.?\s*\d|₹|inr\s*\d|usd\s*\d|us\$',
                   re.I)
NAMES = {
    'AE': 'United Arab Emirates', 'GB': 'United Kingdom', 'US': 'United States', 'KR': 'South Korea',
    'KP': 'North Korea', 'RU': 'Russia', 'VN': 'Vietnam', 'LA': 'Laos', 'IR': 'Iran', 'SY': 'Syria',
    'TZ': 'Tanzania', 'BO': 'Bolivia', 'VE': 'Venezuela', 'MD': 'Moldova', 'CZ': 'Czechia',
    'TW': 'Taiwan', 'MO': 'Macau', 'HK': 'Hong Kong', 'VA': 'Vatican City', 'CD': 'DR Congo',
    'CG': 'Republic of the Congo', 'CI': "Côte d'Ivoire", 'FM': 'Micronesia', 'PS': 'Palestine',
    'BN': 'Brunei', 'CV': 'Cape Verde', 'SZ': 'Eswatini', 'MK': 'North Macedonia', 'TR': 'Türkiye',
    'FK': 'Falkland Islands', 'VC': 'St Vincent and the Grenadines', 'KN': 'St Kitts and Nevis',
    'LC': 'St Lucia', 'ST': 'São Tomé and Príncipe', 'TL': 'Timor-Leste', 'BS': 'Bahamas',
    'GM': 'Gambia',
}


def clean(t):
    t = re.sub(r'\s+', ' ', str(t or '')).strip(' :;-–')
    return t


def ok(t):
    return t and not BRAND.search(t)


def kind_of(*texts):
    s = ' '.join(t for t in texts if t).lower()
    if 'arrival' in s:
        return 'Visa on arrival'
    if re.search(r'e-?\s?visa|evisa|online|electronic|eta\b|e-?tourist', s):
        return 'e-Visa'
    if 'stamp' in s or 'sticker' in s or 'paper' in s or 'embassy' in s:
        return 'Sticker visa'
    return ''


def entry_of(*texts):
    s = ' '.join(t for t in texts if t).lower()
    for w in ('multiple', 'double', 'single'):
        if w in s:
            return w.capitalize() + ' entry'
    return ''


def days(t):
    """Rough number of days in a processing label, for picking the fastest."""
    s = (t or '').lower()
    m = re.findall(r'\d+', s)
    if not m:
        return 999
    n = int(m[0])
    if 'hour' in s or 'hrs' in s:
        return n / 24
    if 'week' in s:
        return n * 7
    if 'month' in s:
        return n * 30
    return n


def nice(t):
    t = clean(t)
    t = re.sub(r'\b(\d+)\s*-\s*(\d+)', r'\1-\2', t)
    t = re.sub(r'\bworking days?\b', 'working days', t, flags=re.I)
    t = re.sub(r'\bdays?\b', lambda m: m.group(0).lower(), t, flags=re.I)
    return t[:1].upper() + t[1:] if t else t


def jm_types(v):
    out = []
    for t in v.get('types') or []:
        name = clean(t.get('name'))
        if not name:
            continue
        vt = clean(t.get('Visa Type'))
        out.append({
            'name': name,
            'kind': kind_of(vt, name) or ('Sticker visa' if vt.lower() == 'stamping' else ''),
            'entry': entry_of(t.get('entry'), name),
            'stay': nice(t.get('Stay Duration')),
            'validity': nice(t.get('Visa Validity')),
            'processing': nice(t.get('Processing Time')),
        })
    return out


def ak_types(v):
    out = []
    for t in v.get('types') or []:
        name = clean(re.sub(r'\(popular\)', '', t.get('name', ''), flags=re.I))
        if not name:
            continue
        g = {k.lower(): clean(x) for k, x in t.items()}
        out.append({
            'name': name,
            'kind': kind_of(name, g.get('visa type'), g.get('visa'), 'arrival' if g.get('visa on arrival') else ''),
            'entry': entry_of(g.get('entry'), name),
            'stay': nice(g.get('stay period') or g.get('validity & stay period')),
            'validity': nice(g.get('validity') or g.get('validity & stay period')),
            'processing': nice(g.get('processing time')),
        })
    return out


def item(name, note, optional=False):
    name, note = clean(name), clean(note)
    if not name and ':' in note[:60]:
        name, note = note.split(':', 1)
        name, note = clean(name), clean(note)
    if not name:
        name, note = note, ''
    if len(name) > 70 and not note:
        name, note = name[:60].rsplit(' ', 1)[0], name
    if not ok(name) or (note and not ok(note)):
        return None
    if note.lower() == name.lower():
        note = ''
    d = {'name': name}
    if note:
        d['note'] = note
    if optional:
        d['optional'] = True
    return d


def group_title(t, tab=''):
    s = clean(t)
    low = s.lower()
    if low.startswith('must have') or 'mandatory' in low or low.startswith('the requirements'):
        s = 'Must-have documents'
    elif low.startswith('supporting'):
        s = 'Supporting documents (by occupation and visit type)'
    elif not s:
        s = 'Documents'
    if tab and tab.lower() not in ('stamping', 'e-visa', ''):
        s = f'{s} ({tab})'
    elif tab.lower() == 'e-visa' and 'e-visa' not in s.lower():
        s = f'{s} for e-Visa'
    elif tab.lower() == 'stamping':
        s = f'{s} for sticker visa'
    return s


def jm_docs(v):
    out = []
    docs = v.get('docs') or {}
    multi = len(docs) > 1
    for tab, groups in docs.items():
        for g in groups:
            items = [i for i in (item(x.get('name'), x.get('note'), (x.get('req') or '').lower() == 'optional')
                                 for x in g.get('items', [])) if i]
            if items:
                out.append({'title': group_title(g.get('title'), tab if multi else ''), 'items': items})
    return out


def ak_docs(v):
    out = []
    for g in v.get('docs') or []:
        items = [i for i in (item(x.get('name'), x.get('note')) for x in g.get('items', [])) if i]
        if items:
            out.append({'title': group_title(g.get('title')), 'items': items})
    return out


def notes(v):
    raw = v.get('notes') or []
    flat = []

    def walk(o):
        if isinstance(o, str):
            flat.append(o)
        elif isinstance(o, dict):
            for x in o.values():
                walk(x)
        elif isinstance(o, list):
            for x in o:
                walk(x)
    walk(raw)
    out, seen = [], set()
    for n in flat:
        n = clean(n)
        if len(n) < 25 or len(n) > 400 or not ok(n) or n.endswith(':'):
            continue
        k = n.lower()[:60]
        if k in seen:
            continue
        seen.add(k)
        out.append(n)
    return out[:8]


def country_name(cc):
    if cc in NAMES:
        return NAMES[cc]
    import pycountry
    c = pycountry.countries.get(alpha_2=cc)
    return getattr(c, 'common_name', None) or c.name


def main():
    raw = Path(sys.argv[1])
    jm = json.loads((raw / 'jm_visas.json').read_text(encoding='utf-8'))
    ak = json.loads((raw / 'ak_visas.json').read_text(encoding='utf-8'))
    cm = json.loads((raw / 'ccmap.json').read_text(encoding='utf-8'))
    by = {}
    for name, v in jm.items():
        cc = cm['jm'].get(name)
        if cc and cc not in SKIP:
            by.setdefault(cc, {})['jm'] = v
    for slug, v in ak.items():
        cc = cm['ak'].get(slug)
        if cc and cc not in SKIP:
            by.setdefault(cc, {}).setdefault('ak', v)
    cat = {}
    for cc in sorted(by):
        s = by[cc]
        types = jm_types(s.get('jm', {})) or ak_types(s.get('ak', {}))
        docs = jm_docs(s.get('jm', {})) or ak_docs(s.get('ak', {}))
        cat[cc] = {'name': country_name(cc), 'types': types, 'docs': docs, 'notes': notes(s.get('jm', {}))}
    out = HERE / 'catalogue.json'
    out.write_text(json.dumps(cat, ensure_ascii=False, indent=1) + '\n', encoding='utf-8')
    n_t = sum(1 for c in cat.values() if c['types'])
    n_d = sum(1 for c in cat.values() if c['docs'])
    print(f'{len(cat)} countries, {n_t} with visa types, {n_d} with documents -> {out}')


if __name__ == '__main__':
    main()
