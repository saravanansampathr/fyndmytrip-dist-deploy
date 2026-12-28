#!/usr/bin/env python3
"""Import FyndMyTrip's own city photos for the route and destination cards.

  python3 tools/place-photos/import_place_photos.py <folder with one JPG per city>

Name each file after its city (chennai.jpg, bengaluru.jpg, port-blair.jpg, "Port Blair.jpg" also
works). Each photo is cropped to 16:10 and written to tools/place-photos/img/ as <city>-800.jpg
and <city>-480.jpg (progressive JPEG, metadata stripped). The next portal build ships them in
img/places/ and every card whose destination is that city shows the photo
(tools/place-photos/patch_place_photos.py). Use only photos FyndMyTrip owns or may use without a
credit line: no credit is shown anywhere.
"""
import re
import sys
import unicodedata
from pathlib import Path

from PIL import Image, ImageOps

HERE = Path(__file__).resolve().parent
SIZES = ((800, 74, '-800'), (480, 72, '-480'))


def slug(name):
    t = unicodedata.normalize('NFD', name).encode('ascii', 'ignore').decode().lower()
    return re.sub(r'[^a-z0-9]+', '-', t).strip('-')


def crop(im, ratio=1.6):
    w, h = im.size
    if w / h > ratio:
        nw = round(h * ratio)
        return im.crop(((w - nw) // 2, 0, (w - nw) // 2 + nw, h))
    nh = round(w / ratio)
    return im.crop((0, (h - nh) // 2, w, (h - nh) // 2 + nh))


def main():
    src = Path(sys.argv[1])
    files = [p for p in sorted(src.iterdir()) if p.suffix.lower() in ('.jpg', '.jpeg', '.png', '.webp')]
    if not files:
        sys.exit(f'no photos in {src}')
    out = HERE / 'img'
    out.mkdir(exist_ok=True)
    for f in files:
        im = crop(ImageOps.exif_transpose(Image.open(f)).convert('RGB'))
        for width, quality, suffix in SIZES:
            r = im.resize((width, round(width / 1.6)), Image.LANCZOS) if im.width > width else im
            r.save(out / f'{slug(f.stem)}{suffix}.jpg', 'JPEG', quality=quality, optimize=True, progressive=True)
        print(f'{f.name} -> img/{slug(f.stem)}-800.jpg, -480.jpg')
    print(f'{len(files)} city photos imported; rebuild the portal (bash tools/build_portal.sh).')


if __name__ == '__main__':
    main()
