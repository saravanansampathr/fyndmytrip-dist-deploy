#!/usr/bin/env python3
"""Search-card photos: one per page (home and each service), made for FyndMyTrip.

Put the originals in a folder named by page, e.g. flights.jpg, hotels.png ... then run
    python3 tools/approved-ui/prepare_svc_photos.py <folder>
It writes tools/approved-ui/svc-photos/<key>.jpg (2400 wide), <key>-1280.jpg and <key>-800.jpg,
cropped to 12:5 around the centre, plus <key>-m.jpg (960x720) for phones. If the folder has a
mobile/ subfolder, a photo there (wider-framed original) is used for that page's phone crop.
The approved-UI build copies them to /img/svc/ and each page uses its own photo. Keys: home flight hotel bus cab holiday cruise
activity insurance visa (plurals such as flights.jpg are accepted).
"""
import sys
from pathlib import Path
from PIL import Image

KEYS = {'home': 'home', 'flight': 'flight', 'flights': 'flight', 'hotel': 'hotel', 'hotels': 'hotel', 'bus': 'bus', 'buses': 'bus',
        'cab': 'cab', 'cabs': 'cab', 'holiday': 'holiday', 'holidays': 'holiday', 'package': 'holiday', 'packages': 'holiday',
        'cruise': 'cruise', 'cruises': 'cruise', 'activity': 'activity', 'activities': 'activity', 'insurance': 'insurance', 'visa': 'visa', 'visas': 'visa'}
OUT = Path(__file__).resolve().parent / 'svc-photos'


def main(src):
    OUT.mkdir(exist_ok=True)
    done = []
    for f in sorted(Path(src).iterdir()):
        key = KEYS.get(f.stem.lower().strip())
        if not key or f.suffix.lower() not in ('.jpg', '.jpeg', '.png', '.webp'):
            continue
        im = Image.open(f).convert('RGB')
        w, h = im.size
        tw, th = (w, round(w * 5 / 12)) if w * 5 / 12 <= h else (round(h * 12 / 5), h)
        im = im.crop(((w - tw) // 2, (h - th) // 2, (w - tw) // 2 + tw, (h - th) // 2 + th))
        for width, name in ((2400, f'{key}.jpg'), (1280, f'{key}-1280.jpg'), (800, f'{key}-800.jpg')):
            r = im if im.width <= width else im.resize((width, round(width * 5 / 12)), Image.LANCZOS)
            r.save(OUT / name, 'JPEG', quality=82, optimize=True, progressive=True)
        mob = next((m for m in (Path(src) / 'mobile').glob(f.stem + '.*')), None) if (Path(src) / 'mobile').is_dir() else None
        mi = Image.open(mob).convert('RGB') if mob else Image.open(f).convert('RGB')
        mw, mh = mi.size
        cw = min(mw, round(mh * 4 / 3))
        mi = mi.crop(((mw - cw) // 2, 0, (mw - cw) // 2 + cw, mh)).resize((960, 720), Image.LANCZOS)
        mi.save(OUT / f'{key}-m.jpg', 'JPEG', quality=80, optimize=True, progressive=True)
        done.append(f'{f.name} -> {key} ({w}x{h}){" + phone crop from mobile/" if mob else ""}')
    print('\n'.join(done) or 'no photos found')


if __name__ == '__main__':
    main(sys.argv[1])
