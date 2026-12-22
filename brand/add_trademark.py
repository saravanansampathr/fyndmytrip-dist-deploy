#!/usr/bin/env python3
"""Draw the ™ into the FyndMyTrip logo files, so the mark is part of the
logo and keeps one size relative to it everywhere it appears: website header
and footer on desktop and phone, admin and partner pages, the app, PDFs and
emails (Saravanan, Dec 22: one logo, TM the same size everywhere).

    python3 brand/add_trademark.py

Reads brand/source/<name>-no-tm.png (the wordmark without the mark) and
writes brand/<name>.png. Then copy the results to the app and PDF folders:
    cp brand/fyndmytrip-logo.png mobile/assets/logo-color.png backend/resources/images/logo.png
    cp brand/fyndmytrip-logo-ondark.png mobile/assets/logo-ondark.png
    cp brand/fyndmytrip-logo-white.png mobile/assets/logo-white.png backend/resources/images/logo-white.png
and check them with: python3 tools/brand/check_brand.py
"""
from pathlib import Path

from PIL import Image, ImageDraw, ImageFont

HERE = Path(__file__).resolve().parent
FONT = '/usr/share/fonts/opentype/inter/Inter-SemiBold.otf'
TM_HEIGHT = 0.13   # height of the ™ glyph, as a share of the wordmark's height (Dec 22: was 0.22, read too big)
GAP = 0.025       # space between the wordmark and the ™, same unit
# ™ colour per file: the navy of the wordmark on the colour logo, white on the others.
COLOURS = {'fyndmytrip-logo': (30, 28, 102, 255), 'fyndmytrip-logo-white': (255, 255, 255, 255),
           'fyndmytrip-logo-ondark': (255, 255, 255, 255)}


def add_tm(src, colour):
    word = Image.open(src).convert('RGBA')
    h = word.height
    S = 4  # draw large, then scale down for clean edges
    font = ImageFont.truetype(FONT, 200)
    l, t, r, b = font.getbbox('™')
    glyph = Image.new('RGBA', (r - l, b - t), (0, 0, 0, 0))
    ImageDraw.Draw(glyph).text((-l, -t), '™', font=font, fill=colour)
    glyph = glyph.crop(glyph.getchannel('A').getbbox())  # the ink only, not the font's box
    gh = round(h * TM_HEIGHT * S)
    glyph = glyph.resize((round(glyph.width * gh / glyph.height), gh), Image.LANCZOS)
    big = word.resize((word.width * S, h * S), Image.LANCZOS)
    gap = round(h * GAP * S)
    out = Image.new('RGBA', (big.width + gap + glyph.width, big.height), (0, 0, 0, 0))
    out.paste(big, (0, 0))
    out.alpha_composite(glyph, (big.width + gap, 0))
    return out.resize((round(out.width / S), h), Image.LANCZOS)


def main():
    for name, colour in COLOURS.items():
        im = add_tm(HERE / 'source' / f'{name}-no-tm.png', colour)
        im.save(HERE / f'{name}.png', optimize=True)
        print(name, im.size)


if __name__ == '__main__':
    main()
