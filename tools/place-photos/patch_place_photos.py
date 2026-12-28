#!/usr/bin/env python3
"""Place photos for the compiled portal (Dec 22, 2026). From Saravanan: popular flight routes,
Plan your next getaway, hotel top destinations, bus routes and every similar card need a proper
picture of the destination, not the same few drawings (a Singapore-like skyline on Chennai →
Bengaluru, Delhi → Manali's mountains on Mumbai → Pune).

Every such card asks fmtPlaceImg (tools/place-photos/place_photos.src.js) for the card's
destination: our own city photo when we have one (/img/places, see import_place_photos.py),
else FyndMyTrip's own photo of the country for a city abroad, else that city's own landmark
drawing.

Runs after tools/visa-list in tools/build_portal.sh:
    python3 tools/place-photos/patch_place_photos.py <built frontend dir>
"""
import hashlib
import json
import re
import shutil
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip place photos'


def sub_once(s, old, new, label=None):
    n = s.count(old)
    assert n == 1, f'{label or old[:80]!r}: expected 1, found {n}'
    return s.replace(old, new)


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    if MARK in s:
        print('place photos patch already applied')
        return
    for need in ('function fmtLandmark(', 'function FmtDestTiles(', 'function FmtLandSection(', 'var FMT_LM_CITY='):
        assert need in s, f'{need} missing: run the earlier layers first'

    # Our own city photos (tools/place-photos/img, from import_place_photos.py) ship in img/places.
    dst = ROOT / 'img' / 'places'
    dst.mkdir(parents=True, exist_ok=True)
    for f in (HERE / 'img').glob('*.jpg'):
        shutil.copy(f, dst / f.name)
    own = sorted(p.name[:-8] for p in dst.glob('*-800.jpg'))
    src = (HERE / 'place_photos.src.js').read_text(encoding='utf-8').strip()
    src = src.replace('var FMT_PLACE_OWN=[];', f'var FMT_PLACE_OWN={json.dumps(own)};', 1)
    s = sub_once(s, 'function Use(){', src + '\nfunction Use(){', 'insert point')

    # Service landing tiles (popular flight routes, hotel top destinations, bus routes ...).
    s = sub_once(s, "let body=[fmtH(`img`,{key:`i`,src:fmtArtUrl(t.art),alt:``,loading:`lazy`,\"data-fsp-art\":`1`}),",
                 "let fpp=fmtPlacePhoto(t.title),body=[fpp?fmtH(`img`,{key:`i`,src:fpp,alt:fmtPlaceDest(t.title),loading:`lazy`,decoding:`async`,className:`fpp-photo`}):fmtH(`img`,{key:`i`,src:fmtPlaceArt(t.title,t.art),alt:``,loading:`lazy`,\"data-fsp-art\":`1`}),",
                 'landing tiles')
    # Holiday destination tiles (until the live list with photos loads).
    s = sub_once(s, 'let src=t.img||fmtArtFor(t.title,t.art||`beach`),props=t.img?',
                 'let fpp=!t.img&&fmtPlacePhoto(t.title),src=t.img||fpp||fmtPlaceArt(t.title,t.art||`beach`),props=t.img?', 'destination tiles')
    # Home: route cards, Plan your next getaway, live hotel rows.
    s = sub_once(s, 'function fmtLandmark(code,city){',
                 'function fmtLandmark(code,city){let fpp=fmtPlacePhoto(city||``);if(fpp)return fpp;', 'landmark photo first')
    s = sub_once(s, 'return k?fmtArtUrl(`lm-`+k):fmtArtFor(city,`city`)}', 'return k?fmtArtUrl(`lm-`+k):fmtPlaceArt(city,`lm-city`)}', 'landmark fallback')

    css = (HERE / 'place_photos.css').read_text(encoding='utf-8')
    css_name = f'fmt-places-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
    (assets / css_name).write_text(css, encoding='utf-8')
    (assets / main_name).write_text(s, encoding='utf-8')
    html = html.replace('</head>', f'    <link rel="stylesheet" href="/assets/{css_name}">\n  </head>', 1)
    html_p.write_text(html, encoding='utf-8')
    print(f'place photos patch applied: {len(own)} own city photos, {css_name} (bundle renamed at the end of the build)')


if __name__ == '__main__':
    main()
