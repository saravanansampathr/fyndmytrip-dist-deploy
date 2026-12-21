#!/usr/bin/env python3
"""Add landmark photos that were downloaded by hand (Commons rate-limits the
build machine, so make_visa_photos.py cannot always fetch).

  python3 add_visa_photos.py MAP.json LICENCES.tsv

MAP.json       {"CC": {"path": "/local/file.jpg", "file": "File:...", "place": "...", "focus": 0.5}}
LICENCES.tsv   File:<title> <TAB> licence short name <TAB> author  (from the Commons API)

Each photo is cropped to 16:10 and written as img/<cc>.jpg (1280) and
img/<cc>-800.jpg; choices.json and photos.json get the file, place, licence
and credit. Only free licences are accepted (same rule as make_visa_photos.py).
"""
import difflib
import json
import sys
import urllib.parse
from pathlib import Path

from PIL import Image, ImageOps

sys.path.insert(0, str(Path(__file__).resolve().parent))
from make_visa_photos import OK_LICENCE, crop  # noqa: E402

HERE = Path(__file__).resolve().parent


def main():
    mp = json.loads(Path(sys.argv[1]).read_text(encoding='utf-8'))
    lic = {}
    for line in Path(sys.argv[2]).read_text(encoding='utf-8').splitlines():
        p = (line.split('\t') + ['', ''])[:3]
        lic[p[0]] = (p[1].strip(), p[2].strip())
    choices = json.loads((HERE / 'choices.json').read_text(encoding='utf-8'))
    photos = json.loads((HERE / 'photos.json').read_text(encoding='utf-8'))
    out = HERE / 'img'
    for cc, c in sorted(mp.items()):
        key = c['file'] if c['file'] in lic else difflib.get_close_matches(c['file'], lic, 1, 0.9)[0]
        name, author = lic[key]
        assert OK_LICENCE.match(name) or name in ('Attribution',), f'{cc}: licence {name!r} not allowed'
        author = author or c.get('author') or 'Wikimedia Commons contributor'
        im = ImageOps.exif_transpose(Image.open(c['path'])).convert('RGB')
        im = crop(im, 1.6, c.get('focus', 0.5))
        for fn, width in ((f'{cc.lower()}.jpg', 1280), (f'{cc.lower()}-800.jpg', 800)):
            r = im.resize((width, round(width / 1.6)), Image.LANCZOS) if im.width > width else im
            r.save(out / fn, 'JPEG', quality=84 if width == 800 else 82, optimize=True, progressive=True)
        choices[cc] = {'file': c['file'], 'place': c['place']} | ({'focus': c['focus']} if 'focus' in c else {})
        photos[cc] = {'file': c['file'],
                      'source': 'https://commons.wikimedia.org/wiki/' + urllib.parse.quote(c['file'].replace(' ', '_')),
                      'licence': name, 'credit': f'Photo: {author[:80]}, {name}, via Wikimedia Commons',
                      'size': [im.width, im.height]}
        print(cc, im.size, name)
    (HERE / 'choices.json').write_text(json.dumps(choices, ensure_ascii=False, indent=1) + '\n', encoding='utf-8')
    (HERE / 'photos.json').write_text(json.dumps(photos, ensure_ascii=False, indent=1) + '\n', encoding='utf-8')


if __name__ == '__main__':
    main()
