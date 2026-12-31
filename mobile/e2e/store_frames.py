#!/usr/bin/env python3
"""Google Play phone screenshots with a caption (Dec 31).

Takes the raw app screens from store_screens_all.js (1080 x 2280) and makes
1080 x 1920 PNGs (Play: 9:16, long side at most twice the short side, no
transparency): brand navy background, a white caption at the top and the
screen in a phone frame.

  python3 e2e/store_frames.py RAW_DIR OUT_DIR
"""
import sys
from pathlib import Path
from PIL import Image, ImageDraw, ImageFont, ImageFilter

NAVY = (30, 28, 102)        # #1e1c66, the app's dark brand colour
PINK = (255, 35, 79)        # #ff234f, the app's primary colour
WHITE = (255, 255, 255)
SOFT = (205, 208, 236)
W, H = 1080, 1920
FONT_DIR = Path('/usr/share/fonts/opentype/inter')

# Play shows up to 8 phone screenshots, so two pairs share a screenshot:
# (output name, title, line under it, raw files).
SHOTS = [
    ('01-home', 'Every trip in one app', 'Flights, hotels, buses, cabs, holidays and more', ['00-home.png']),
    ('02-flights', 'Flights', 'Fares sorted your way', ['01-flight-b-results.png']),
    ('03-hotels', 'Hotels', 'Stays for every budget', ['02-hotel-b-results.png']),
    ('04-buses', 'Buses', 'Pick your seat and go', ['03-bus-b-results.png']),
    ('05-cabs', 'Cabs', 'Airport, city and outstation rides', ['04-cab-b-results.png']),
    ('06-holidays', 'Holidays', 'Packages in India and abroad', ['05-holiday-c-details.png']),
    ('07-cruises-activities', 'Cruises and activities', 'Sailings, tours and things to do', ['06-cruise-b-results.png', '07-activity-b-results.png']),
    ('08-insurance-visas', 'Insurance and visas', 'Cover and visa fees in a few taps', ['08-insurance-b-results.png', '09-visa-b-results.png']),
]


def font(name, size):
    return ImageFont.truetype(str(FONT_DIR / name), size)


def rounded(im, r):
    mask = Image.new('L', im.size, 0)
    ImageDraw.Draw(mask).rounded_rectangle((0, 0, im.width - 1, im.height - 1), r, fill=255)
    out = Image.new('RGBA', im.size)
    out.paste(im, (0, 0), mask)
    return out


def wrap(draw, text, f, width):
    words, lines, cur = text.split(), [], ''
    for w in words:
        t = (cur + ' ' + w).strip()
        if draw.textlength(t, font=f) <= width:
            cur = t
        else:
            lines.append(cur)
            cur = w
    return lines + [cur]


def frame(raws, title: str, sub: str) -> Image.Image:
    bg = Image.new('RGB', (W, H), NAVY)
    d = ImageDraw.Draw(bg)
    # a soft lighter band behind the phone
    d.polygon([(0, 1180), (W, 860), (W, H), (0, H)], fill=(40, 38, 122))
    ft, fs = font('InterDisplay-ExtraBold.otf', 92), font('Inter-Medium.otf', 44)
    y = 120
    tw = d.textlength(title, font=ft)
    d.text(((W - tw) / 2, y), title, font=ft, fill=WHITE)
    y += 120
    d.rounded_rectangle(((W - 90) / 2, y, (W + 90) / 2, y + 10), 5, fill=PINK)
    y += 44
    for line in wrap(d, sub, fs, 860):
        lw = d.textlength(line, font=fs)
        d.text(((W - lw) / 2, y), line, font=fs, fill=SOFT)
        y += 60

    top = max(y + 50, 470)
    out = bg.convert('RGBA')
    n = len(raws)
    gap = -10
    for i, raw in enumerate(raws):
        screen = Image.open(raw).convert('RGB')
        bez = 22 if n == 1 else 16
        if n == 1:
            ph = H - top + 60                 # one phone runs off the bottom edge
            sh = ph - 2 * bez
            sw = round(screen.width * sh / screen.height)
        else:
            pw_max = 545
            sw = pw_max - 2 * bez
            sh = round(screen.height * sw / screen.width)
            ph = sh + 2 * bez
        screen = screen.resize((sw, sh), Image.LANCZOS)
        pw = sw + 2 * bez
        r_out, r_in = (70, 52) if n == 1 else (52, 38)
        phone = Image.new('RGBA', (pw, ph), (0, 0, 0, 0))
        ImageDraw.Draw(phone).rounded_rectangle((0, 0, pw - 1, ph - 1), r_out, fill=(12, 12, 24))
        rs = rounded(screen, r_in)
        phone.paste(rs, (bez, bez), rs)
        if n == 1:
            x, py = (W - pw) // 2, top
        else:
            x = (W - (2 * pw + gap)) // 2 + i * (pw + gap)
            py = top + 10 + i * 110             # second phone a little lower
        shadow = Image.new('RGBA', (W, H), (0, 0, 0, 0))
        ImageDraw.Draw(shadow).rounded_rectangle((x + 10, py + 24, x + pw + 10, py + ph + 24), r_out, fill=(0, 0, 0, 110))
        out.alpha_composite(shadow.filter(ImageFilter.GaussianBlur(26)))
        out.alpha_composite(phone, (x, py))
    return out.convert('RGB')


def main():
    raw_dir, out_dir = Path(sys.argv[1]), Path(sys.argv[2])
    out_dir.mkdir(parents=True, exist_ok=True)
    for name, title, sub, files in SHOTS:
        srcs = [raw_dir / f for f in files]
        missing = [f.name for f in srcs if not f.exists()]
        if missing:
            print('missing', ', '.join(missing), 'for', name)
            continue
        frame(srcs, title, sub).save(out_dir / f'{name}.png', optimize=True)
        print('saved', name + '.png')


if __name__ == '__main__':
    main()
