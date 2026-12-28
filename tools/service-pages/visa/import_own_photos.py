#!/usr/bin/env python3
"""Import FyndMyTrip's own visa country photos (one JPG per country, named by
ISO code: ae.jpg, sg.jpg ...) and make the web sizes the Visa page uses.

  python3 tools/service-pages/visa/import_own_photos.py <folder with cc.jpg files>

For every country in catalogue.json the photo is cropped to 16:10 and written
to img/ as <cc>-800.jpg and <cc>-480.jpg (progressive JPEG, metadata stripped;
about 75 KB and 30 KB). Any older <cc>.jpg (1280 px) is removed. photos.json marks the country as an own photo, so the page
shows no third-party credit and no landmark caption. It stops if a country has
no photo or a photo has no country, so nothing is half imported.
"""
import json
import sys
from pathlib import Path

from PIL import Image, ImageOps

sys.path.insert(0, str(Path(__file__).resolve().parent))
from make_visa_photos import crop  # noqa: E402

HERE = Path(__file__).resolve().parent
SIZES = ((800, 72, '-800'), (480, 72, '-480'))


def main():
    src = Path(sys.argv[1])
    cat = json.loads((HERE / 'catalogue.json').read_text(encoding='utf-8'))
    files = {p.stem.upper(): p for p in src.iterdir() if p.suffix.lower() in ('.jpg', '.jpeg')}
    missing, extra = sorted(set(cat) - set(files)), sorted(set(files) - set(cat))
    if missing or extra:
        sys.exit(f'countries without a photo: {missing}\nphotos without a country: {extra}')
    photos = json.loads((HERE / 'photos.json').read_text(encoding='utf-8'))
    out = HERE / 'img'
    total = 0
    for cc in sorted(cat):
        im = crop(ImageOps.exif_transpose(Image.open(files[cc])).convert('RGB'), 1.6, 0.5)
        for width, quality, suffix in SIZES:
            r = im.resize((width, round(width / 1.6)), Image.LANCZOS) if im.width > width else im
            dst = out / f'{cc.lower()}{suffix}.jpg'
            r.save(dst, 'JPEG', quality=quality, optimize=True, progressive=True)
            total += dst.stat().st_size
        (out / f'{cc.lower()}.jpg').unlink(missing_ok=True)
        photos[cc] = {'source': 'fyndmytrip', 'credit': None, 'size': [im.width, im.height]}
    (HERE / 'photos.json').write_text(json.dumps(photos, ensure_ascii=False, indent=1) + '\n', encoding='utf-8')
    print(f'{len(cat)} countries, {len(SIZES) * len(cat)} files, {total / 1e6:.1f} MB')


if __name__ == '__main__':
    main()
