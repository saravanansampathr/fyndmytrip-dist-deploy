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

# (raw file, title, line under it). Play shows up to 8 phone screenshots.
SHOTS = [
    ('01-flight-b-results.png', 'Flights', 'Domestic and international fares, sorted your way'),
    ('02-hotel-b-results.png', 'Hotels', 'Stays for every budget, with clear prices'),
    ('03-bus-c-details.png', 'Buses', 'Pick your seat and board with your e-ticket'),
    ('04-cab-b-results.png', 'Cabs', 'Airport, city and outstation rides'),
    ('05-holiday-b-results.png', 'Holidays', 'Ready-made packages in India and abroad'),
    ('06-cruise-b-results.png', 'Cruises', 'Sailings by month, cabin and port'),
    ('07-activity-b-results.png', 'Activities', 'Tours, tickets and things to do'),
    ('08-insurance-b-results.png', 'Travel insurance', 'Compare plans before you fly'),
    ('09-visa-b-results.png', 'Visas', 'Fees and documents for your destination'),
    ('00-home.png', 'Every trip in one app', 'Flights, hotels, buses, cabs, holidays and more'),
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


def frame(raw: Path, title: str, sub: str) -> Image.Image:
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

    screen = Image.open(raw).convert('RGB')
    top = max(y + 50, 470)
    ph = H - top + 60                       # phone runs off the bottom edge
    sh = ph - 2 * 22
    sw = round(screen.width * sh / screen.height)
    screen = screen.resize((sw, sh), Image.LANCZOS)
    pw = sw + 2 * 22
    phone = Image.new('RGBA', (pw, ph), (0, 0, 0, 0))
    pd = ImageDraw.Draw(phone)
    pd.rounded_rectangle((0, 0, pw - 1, ph - 1), 70, fill=(12, 12, 24))
    phone.paste(rounded(screen, 52), (22, 22), rounded(screen, 52))
    x = (W - pw) // 2
    shadow = Image.new('RGBA', (W, H), (0, 0, 0, 0))
    ImageDraw.Draw(shadow).rounded_rectangle((x + 10, top + 24, x + pw + 10, top + ph + 24), 70, fill=(0, 0, 0, 110))
    shadow = shadow.filter(ImageFilter.GaussianBlur(26))
    out = bg.convert('RGBA')
    out.alpha_composite(shadow)
    out.alpha_composite(phone, (x, top))
    return out.convert('RGB')


def main():
    raw_dir, out_dir = Path(sys.argv[1]), Path(sys.argv[2])
    out_dir.mkdir(parents=True, exist_ok=True)
    n = 0
    for name, title, sub in SHOTS:
        src = raw_dir / name
        if not src.exists():
            print('missing', name)
            continue
        n += 1
        dest = out_dir / f'{n:02d}-{name.split("-")[1]}.png'
        frame(src, title, sub).save(dest, optimize=True)
        print('saved', dest.name)


if __name__ == '__main__':
    main()
