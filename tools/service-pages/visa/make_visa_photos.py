#!/usr/bin/env python3
"""Builds the Popular visa photos from Wikimedia Commons.

    python3 tools/service-pages/visa/make_visa_photos.py [cache_dir]

choices.json names one Commons file per country (a famous place there,
landscape, sharp, at least 1280px wide). Only licences that allow commercial
use are accepted (public domain, CC0, CC BY, CC BY-SA, FAL, KOGL Type 1);
each photo keeps its credit line, shown on the card. Writes img/<cc>.jpg
(1280px) and img/<cc>-800.jpg, both 16:10, and photos.json (credits).
Downloads are cached in cache_dir (default /tmp/fmt-visa-photos) and paced,
because Commons rate-limits shared addresses.
"""
import hashlib, html, io, json, re, sys, time, urllib.parse, urllib.request
from pathlib import Path
from PIL import Image, ImageOps

HERE = Path(__file__).resolve().parent
UA = {'User-Agent': 'FyndMyTrip visa photo picker (https://fyndmytrip.com)'}
OK_LICENCE = re.compile(r'^(public domain|pd|cc0|cc by(-sa)? [\d.]+|cc-by(-sa)?-[\d.]+|fal|free art licen[cs]e|kogl type 1)', re.I)


def fetch(url):
    for i in range(30):
        try:
            data = urllib.request.urlopen(urllib.request.Request(url, headers=UA), timeout=90).read()
            time.sleep(2)
            return data
        except urllib.error.HTTPError as e:
            if e.code not in (429, 503):
                raise
            time.sleep(int(e.headers.get('retry-after') or 30) + 5)
    raise SystemExit(f'gave up: {url}')


def meta(titles):
    out = {}
    for i in range(0, len(titles), 20):
        params = {'action': 'query', 'format': 'json', 'titles': '|'.join(titles[i:i + 20]), 'prop': 'imageinfo',
                  'iiprop': 'size|url|extmetadata', 'iiurlwidth': 1280, 'iiextmetadatafilter': 'LicenseShortName|Artist'}
        cont = {}
        while True:
            d = json.loads(fetch('https://commons.wikimedia.org/w/api.php?' + urllib.parse.urlencode({**params, **cont})))
            norm = {n['to']: n['from'] for n in d['query'].get('normalized', [])}
            for p in d['query']['pages'].values():
                ii = (p.get('imageinfo') or [{}])[0]
                e = out.setdefault(norm.get(p['title'], p['title']), {})
                for k in ('width', 'height', 'thumburl', 'descriptionurl'):
                    if k in ii:
                        e[k] = ii[k]
                if ii.get('extmetadata'):
                    e['meta'] = {k: v['value'] for k, v in ii['extmetadata'].items()}
            if 'continue' not in d:
                break
            cont = d['continue']
    return out


def credit(m):
    artist = html.unescape(re.sub(r'<[^>]+>', '', m.get('Artist', ''))).strip() or 'Unknown author'
    artist = re.sub(r'\s+', ' ', artist)[:80]
    return f"Photo: {artist}, {m.get('LicenseShortName', '').strip()}, via Wikimedia Commons"


def crop(im, ratio=1.6, focus=0.5):
    w, h = im.size
    if w / h > ratio:
        nw = round(h * ratio)
        x = round((w - nw) * focus)
        return im.crop((x, 0, x + nw, h))
    nh = round(w / ratio)
    y = round((h - nh) * focus)
    return im.crop((0, y, w, y + nh))


def main():
    cache = Path(sys.argv[1] if len(sys.argv) > 1 else '/tmp/fmt-visa-photos')
    cache.mkdir(parents=True, exist_ok=True)
    choices = json.loads((HERE / 'choices.json').read_text(encoding='utf-8'))
    info = meta([c['file'] if c['file'].startswith('File:') else 'File:' + c['file'] for c in choices.values()])
    photos, out = {}, HERE / 'img'
    out.mkdir(exist_ok=True)
    for cc, c in choices.items():
        title = c['file'] if c['file'].startswith('File:') else 'File:' + c['file']
        e = info.get(title) or info.get(title.replace('_', ' '))
        assert e and 'thumburl' in e, f'{cc}: {title} not on Commons'
        lic = e.get('meta', {}).get('LicenseShortName', '')
        assert OK_LICENCE.match(lic.strip()), f'{cc}: licence {lic!r} not allowed'
        url = re.sub(r'^https://thumb\.wikimedia\.org', 'https://upload.wikimedia.org', e['thumburl'].split('?')[0])
        url = re.sub(r'/\d+px-', '/1280px-', url) if e['width'] > 1280 else url
        f = cache / (hashlib.md5(title.encode()).hexdigest()[:10] + '.jpg')
        if not f.exists() or f.stat().st_size < 20000:
            f.write_bytes(fetch(url))
            time.sleep(8)
        im = ImageOps.exif_transpose(Image.open(f)).convert('RGB')
        im = crop(im, 1.6, c.get('focus', 0.5))
        for name, width in ((f'{cc.lower()}.jpg', 1280), (f'{cc.lower()}-800.jpg', 800)):
            r = im.resize((width, round(width / 1.6)), Image.LANCZOS) if im.width > width else im
            r.save(out / name, 'JPEG', quality=84 if width == 800 else 82, optimize=True, progressive=True)
        photos[cc] = {'file': title, 'source': e.get('descriptionurl'), 'licence': lic, 'credit': credit(e.get('meta', {})),
                      'size': [im.width, im.height]}
        print(cc, im.size, lic)
    (HERE / 'photos.json').write_text(json.dumps(photos, ensure_ascii=False, indent=1) + '\n', encoding='utf-8')


if __name__ == '__main__':
    main()
