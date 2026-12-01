#!/usr/bin/env python3
"""Makes fake passport data pages (invented people, specimen-style) for the
passport reader tests: clean scans, phone photos, rotated, PDF, other countries.

python3 e2e/passport/make_specimens.py <out_dir>   -> writes images + expected.json
"""
import datetime as dt
import json
import random
import sys
from pathlib import Path

from PIL import Image, ImageDraw, ImageFilter, ImageFont

OUT = Path(sys.argv[1] if len(sys.argv) > 1 else 'e2e/passport/specimens')
OUT.mkdir(parents=True, exist_ok=True)
MONO = '/usr/share/fonts/truetype/dejavu/DejaVuSansMono.ttf'
SANS = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf'
BOLD = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf'


def cd(v):
    w = [7, 3, 1]
    s = 0
    for i, c in enumerate(v):
        n = int(c) if c.isdigit() else (ord(c) - 55 if c.isalpha() else 0)
        s += n * w[i % 3]
    return str(s % 10)


def mrz(p):
    l1 = ('P<' + p['issuer'].ljust(3, '<') + p['surname'].replace(' ', '<') + '<<' + p['given'].replace(' ', '<')).ljust(44, '<')[:44]
    num = p['number'].ljust(9, '<')
    dob = p['dob'].strftime('%y%m%d')
    exp = p['exp'].strftime('%y%m%d')
    pers = p.get('personal', '').ljust(14, '<')
    pc = cd(pers) if p.get('personal') else '<'
    l2 = num + cd(num) + p['nat'].ljust(3, '<') + dob + cd(dob) + p['sex'] + exp + cd(exp) + pers + pc
    l2 += cd(l2[0:10] + l2[13:20] + l2[21:43])
    return l1, l2


def fmt(d, style):
    if style == 'dmy':
        return d.strftime('%d/%m/%Y')
    if style == 'dot':
        return d.strftime('%d.%m.%Y')
    if style == 'bi':  # bilingual "12 JUN /JUIN 2015"
        fr = ['JANV', 'FEVR', 'MARS', 'AVR', 'MAI', 'JUIN', 'JUIL', 'AOUT', 'SEPT', 'OCT', 'NOV', 'DEC'][d.month - 1]
        return d.strftime('%d %b').upper() + ' /' + fr + ' ' + d.strftime('%Y')
    return d.strftime('%d %b %Y').upper()


def page(p):
    W, H = 1250, 880
    im = Image.new('RGB', (W, H), (232, 240, 236))
    d = ImageDraw.Draw(im)
    for y in range(0, H, 14):  # guilloche-ish background lines
        d.line([(0, y), (W, y + 40)], fill=(220, 232, 226), width=1)
    f = ImageFont.truetype(SANS, 22)
    fl = ImageFont.truetype(SANS, 15)
    fb = ImageFont.truetype(BOLD, 26)
    d.text((40, 30), p['country_title'], font=fb, fill=(30, 50, 90))
    d.text((40, 66), 'PASSPORT / PASSEPORT', font=f, fill=(30, 50, 90))
    d.rectangle([40, 120, 330, 500], fill=(200, 205, 210), outline=(150, 150, 150))
    d.ellipse([120, 180, 250, 320], fill=(170, 175, 180))
    d.rectangle([100, 330, 270, 480], fill=(170, 175, 180))
    rows = [
        ('Type / Type', 'P'), ('Country code / Code du pays', p['issuer']), ('Passport No. / No du passeport', p['number']),
        ('Surname / Nom', p['surname']), ('Given names / Prénoms', p['given']), ('Nationality / Nationalité', p['nat_name']),
        ('Date of birth / Date de naissance', fmt(p['dob'], p['style'])), ('Sex / Sexe', p['sex']),
        ('Place of birth / Lieu de naissance', p.get('pob', 'CAPITAL CITY')),
        ('Date of issue / Date de délivrance', fmt(p['issue'], p['style'])), ('Date of expiry / Date d\'expiration', fmt(p['exp'], p['style'])),
        ('Authority / Autorité', p.get('authority', 'MINISTRY OF FOREIGN AFFAIRS')),
    ]
    x, y = 370, 120
    for i, (label, val) in enumerate(rows):
        col = 0 if i < 6 else 1
        yy = y + (i % 6) * 62
        xx = x + col * 430
        d.text((xx, yy), label, font=fl, fill=(70, 90, 110))
        d.text((xx, yy + 20), val, font=f, fill=(10, 10, 10))
    fm = ImageFont.truetype(MONO, 31)
    l1, l2 = mrz(p)
    d.rectangle([0, 700, W, H], fill=(245, 248, 246))
    d.text((32, 730), l1, font=fm, fill=(0, 0, 0))
    d.text((32, 790), l2, font=fm, fill=(0, 0, 0))
    return im


def photo(im, angle=2.0, blur=0.8, quality=72):
    bg = Image.new('RGB', (1900, 1450), (92, 64, 44))
    d = ImageDraw.Draw(bg)
    for x in range(0, 1900, 9):
        d.line([(x, 0), (x + 30, 1450)], fill=(100 + (x % 17), 70, 48), width=3)
    rot = im.rotate(angle, expand=True, fillcolor=(92, 64, 44))
    bg.paste(rot, (300, 260))
    bg = bg.filter(ImageFilter.GaussianBlur(blur))
    return bg, quality


today = dt.date.today()
people = [
    dict(id='india-clean', country_title='REPUBLIC OF INDIA', issuer='IND', nat='IND', nat_name='INDIAN', surname='SHARMA', given='PRIYA ANIL', number='Z8812345',
         sex='F', dob=dt.date(1990, 4, 12), issue=dt.date(today.year - 3, 6, 12), style='dmy', exp=None),
    dict(id='uk-photo', country_title='UNITED KINGDOM OF GREAT BRITAIN AND NORTHERN IRELAND', issuer='GBR', nat='GBR', nat_name='BRITISH CITIZEN', surname='OCONNOR', given='LIAM JAMES',
         number='533401827', sex='M', dob=dt.date(1984, 11, 3), issue=dt.date(today.year - 2, 2, 19), style='en', exp=None),
    dict(id='canada-upside', country_title='CANADA', issuer='CAN', nat='CAN', nat_name='CANADIAN/CANADIENNE', surname='TREMBLAY', given='MARIE CLAIRE', number='HP842391',
         sex='F', dob=dt.date(1979, 1, 27), issue=dt.date(today.year - 4, 9, 8), style='bi', exp=None),
    dict(id='germany-sideways', country_title='BUNDESREPUBLIK DEUTSCHLAND', issuer='D', nat='D', nat_name='DEUTSCH', surname='MUELLER', given='JONAS', number='C01X00T47',
         sex='M', dob=dt.date(1995, 7, 1), issue=dt.date(today.year - 1, 3, 15), style='dot', exp=None),
    dict(id='uae-pdf', country_title='UNITED ARAB EMIRATES', issuer='ARE', nat='ARE', nat_name='UNITED ARAB EMIRATES', surname='AL MANSOORI', given='FATIMA', number='P7731902',
         sex='F', dob=dt.date(2001, 12, 30), issue=dt.date(today.year - 2, 5, 4), style='en', exp=None, years=5),
    dict(id='long-name', country_title='REPUBLIC OF THE PHILIPPINES', issuer='PHL', nat='PHL', nat_name='FILIPINO', surname='DELA CRUZ SANTOS', given='MARIA ISABELLA ROSARIO CONCEPCION',
         number='P1234567A', sex='F', dob=dt.date(1988, 2, 29), issue=dt.date(today.year - 1, 1, 10), style='en', exp=None),
]
expected = {}
for p in people:
    yrs = p.get('years', 10)
    p['exp'] = p['issue'].replace(year=p['issue'].year + yrs) - dt.timedelta(days=1)
    im = page(p)
    if p['id'] == 'india-clean':
        im.save(OUT / 'india-clean.png')
        files = ['india-clean.png']
    elif p['id'] == 'uk-photo':
        ph, q = photo(im)
        ph.save(OUT / 'uk-photo.jpg', quality=q)
        files = ['uk-photo.jpg']
    elif p['id'] == 'canada-upside':
        ph, q = photo(im, angle=181.5)
        ph.save(OUT / 'canada-upside.jpg', quality=q)
        files = ['canada-upside.jpg']
    elif p['id'] == 'germany-sideways':
        ph, q = photo(im, angle=90.5, blur=0.6)
        ph.save(OUT / 'germany-sideways.jpg', quality=q)
        files = ['germany-sideways.jpg']
    elif p['id'] == 'uae-pdf':
        a4 = Image.new('RGB', (1654, 2339), 'white')  # A4 at 200 dpi, passport scanned at the top
        a4.paste(im, (200, 160))
        a4.save(OUT / 'uae-scan.pdf', 'PDF', resolution=200)
        files = ['uae-scan.pdf']
    else:
        im.save(OUT / 'long-name.jpg', quality=85)
        files = ['long-name.jpg']
    l1, l2 = mrz(p)
    parts = l1[5:].split('<<', 1)
    expected[files[0]] = {
        'last_name': parts[0].replace('<', ' ').strip(),
        'first_name': parts[1].replace('<', ' ').strip() if len(parts) > 1 else '',
        'passport_number': p['number'], 'dob': p['dob'].isoformat(), 'passport_expiry_date': p['exp'].isoformat(),
        'passport_issue_date': p['issue'].isoformat(), 'gender': 'male' if p['sex'] == 'M' else 'female',
        'mrz': [l1, l2],
    }
(OUT / 'expected.json').write_text(json.dumps(expected, indent=1))
print('wrote', len(expected), 'specimens to', OUT)
