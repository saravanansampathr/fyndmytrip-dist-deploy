#!/usr/bin/env python3
"""Writes the original destination/service artwork (SVG scenes) used when a
package or hotel has no photo of its own, and by the service landing pages.
Output: tools/service-pages/art/*.svg (committed). build_portal.sh copies them
to frontend/img/art/, and backend/public/img/destinations/ holds the same files
so the API can hand out a working cover image (see HolidayPackage).
Run: python3 tools/service-pages/make_art.py
"""
import math
import random
from pathlib import Path

OUT = Path(__file__).resolve().parent / 'art'
W, H = 900, 500


def sky(a, b, c=None):
    stops = f'<stop offset="0" stop-color="{a}"/><stop offset="{0.6 if c else 1}" stop-color="{b}"/>'
    if c:
        stops += f'<stop offset="1" stop-color="{c}"/>'
    return f'<defs><linearGradient id="s" x1="0" y1="0" x2="0" y2="1">{stops}</linearGradient></defs><rect width="{W}" height="{H}" fill="url(#s)"/>'


def sun(x, y, r, col, op=1):
    return f'<circle cx="{x}" cy="{y}" r="{r*1.8}" fill="{col}" opacity="{op*0.18}"/><circle cx="{x}" cy="{y}" r="{r}" fill="{col}" opacity="{op}"/>'


def ridge(rnd, base, amp, col, n=7, op=1):
    pts = [(0, H)]
    for i in range(n + 1):
        x = i * W / n
        pts.append((x, base - rnd.uniform(0.3, 1) * amp))
    pts.append((W, H))
    d = 'M' + ' L'.join(f'{x:.0f},{y:.0f}' for x, y in pts) + 'Z'
    return f'<path d="{d}" fill="{col}" opacity="{op}"/>'


def peaks(rnd, base, col, snow=None, n=4):
    out = ''
    for i in range(n):
        cx = rnd.uniform(0, W)
        h = rnd.uniform(150, 260)
        w = rnd.uniform(160, 300)
        out += f'<path d="M{cx-w:.0f},{base} L{cx:.0f},{base-h:.0f} L{cx+w:.0f},{base}Z" fill="{col}"/>'
        if snow:
            out += f'<path d="M{cx-w*0.22:.0f},{base-h*0.78:.0f} L{cx:.0f},{base-h:.0f} L{cx+w*0.22:.0f},{base-h*0.78:.0f} L{cx+w*0.08:.0f},{base-h*0.72:.0f} L{cx-w*0.06:.0f},{base-h*0.8:.0f}Z" fill="{snow}"/>'
    return out


def sea(y, a, b):
    lines = ''.join(f'<path d="M{x},{y+18+k*22} q20,-6 40,0" stroke="#fff" stroke-opacity=".35" stroke-width="2" fill="none"/>'
                    for k in range(4) for x in range(30 + k * 37 % 80, W, 170))
    return (f'<defs><linearGradient id="w" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="{a}"/><stop offset="1" stop-color="{b}"/></linearGradient></defs>'
            f'<rect y="{y}" width="{W}" height="{H-y}" fill="url(#w)"/>{lines}')


def palm(x, y, s, col):
    trunk = f'<path d="M{x},{y} q{8*s},{-60*s} {-6*s},{-120*s}" stroke="{col}" stroke-width="{7*s}" fill="none" stroke-linecap="round"/>'
    tx, ty = x - 6 * s, y - 120 * s
    leaves = ''.join(f'<path d="M{tx},{ty} q{math.cos(a)*40*s},{math.sin(a)*40*s - 20*s} {math.cos(a)*80*s},{math.sin(a)*60*s}" stroke="{col}" stroke-width="{6*s}" fill="none" stroke-linecap="round"/>'
                     for a in (-2.8, -2.2, -1.6, -0.9, -0.3, 0.2))
    return trunk + leaves


def skyline(rnd, base, col, tall=None, win=None):
    out, x = '', 0
    while x < W:
        w = rnd.uniform(30, 70)
        h = rnd.uniform(60, 190)
        out += f'<rect x="{x:.0f}" y="{base-h:.0f}" width="{w:.0f}" height="{h:.0f}" fill="{col}"/>'
        if win:
            for wy in range(int(base - h + 12), int(base - 10), 18):
                for wx in range(int(x + 6), int(x + w - 8), 12):
                    if rnd.random() < 0.35:
                        out += f'<rect x="{wx}" y="{wy}" width="5" height="7" fill="{win}" opacity=".8"/>'
        x += w + rnd.uniform(2, 10)
    if tall:
        tx = W * 0.62
        out += f'<path d="M{tx-26},{base} L{tx-14},{base-250} L{tx-6},{base-330} L{tx},{base-400} L{tx+6},{base-330} L{tx+14},{base-250} L{tx+26},{base}Z" fill="{tall}"/>'
    return out


def boat(x, y, col):
    return (f'<path d="M{x-70},{y} q70,26 140,0 l-14,-18 h-112z" fill="{col}"/>'
            f'<path d="M{x-46},{y-18} q46,-46 92,0" fill="{col}" opacity=".85"/>')


def scene(name, rnd):
    if name in ('goa', 'beach', 'phuket', 'phu-quoc'):
        palette = {'goa': ('#ffb36b', '#ff7a59', '#ffd9a8'), 'phuket': ('#7cc6ff', '#b7e3ff', '#fff1c9'),
                   'phu-quoc': ('#ff9a8b', '#ffc3a0', '#ffe9c7'), 'beach': ('#89d4ff', '#c9ecff', '#fff3d6')}[name]
        s = sky(*palette) + sun(W * 0.7, 190, 60, '#fff6d8')
        if name == 'phuket':
            s += f'<path d="M560,330 q40,-160 90,-170 q30,40 40,170z" fill="#2f6b5a"/><path d="M680,330 q20,-90 60,-100 q25,30 20,100z" fill="#3e8a6f"/>'
        s += sea(320, '#1fa3c7', '#0b6f9c')
        s += f'<path d="M0,{H-70} q{W/2},-60 {W},-10 V{H} H0Z" fill="#f6d9a4"/>'
        s += palm(110, H - 40, 1.4, '#1f4d3a') + palm(190, H - 30, 1.0, '#24583f')
        return s
    if name in ('kashmir', 'hills', 'manali', 'shimla'):
        s = sky('#8ec5ff', '#dceeff') + sun(W * 0.2, 120, 38, '#fffbe6')
        s += peaks(rnd, 380, '#6c7fa8', '#ffffff', 5) + ridge(rnd, 400, 80, '#3d6b4f') + ridge(rnd, 450, 50, '#2d553d')
        s += sea(450, '#4aa3c9', '#2d7fa8') + boat(W * 0.66, 470, '#7a4a2a')
        return s
    if name in ('kerala', 'backwaters'):
        s = sky('#ffd27f', '#ffe9b8', '#d7f0c8') + sun(W * 0.5, 210, 50, '#fff7e0')
        s += ridge(rnd, 300, 70, '#4b8f5a', op=.6) + sea(330, '#4bb3a0', '#2a7f73')
        s += palm(80, 340, 1.3, '#1e4e33') + palm(820, 340, 1.5, '#1e4e33') + palm(740, 345, 1.0, '#24583f')
        s += boat(W * 0.45, 410, '#6b3d1f')
        return s
    if name in ('bali', 'island'):
        s = sky('#ff9f7a', '#ffd3a1') + sun(W * 0.3, 200, 55, '#fff2d6')
        s += ridge(rnd, 330, 120, '#3c7a52', 6) + ridge(rnd, 380, 50, '#4f9a63', 9)
        for i in range(5):
            y = 400 + i * 22
            s += f'<path d="M0,{y} q{W/2},-18 {W},0 V{y+20} H0Z" fill="{["#7cc576","#69b866","#58a95a","#4c9b50","#3f8c45"][i]}"/>'
        s += f'<path d="M640,330 l24,-60 l24,60z M650,300 l14,-50 l14,50z" fill="#3a2a22"/>'
        return s
    if name in ('dubai', 'desert'):
        s = sky('#ffb56b', '#ffe0a8') + sun(W * 0.22, 160, 48, '#fff4dc')
        s += skyline(rnd, 360, '#6e4c5e', tall='#5a3c4e')
        s += f'<path d="M0,380 q220,-60 450,-10 q230,50 450,-20 V{H} H0Z" fill="#e8a85b"/><path d="M0,430 q300,-50 600,0 q150,25 300,0 V{H} H0Z" fill="#d48b42"/>'
        return s
    if name in ('singapore', 'city'):
        s = sky('#1d2b64', '#5b4b9a', '#f08b7a') + sun(W * 0.8, 120, 22, '#fffbe6', .9)
        s += skyline(rnd, 370, '#22264a', win='#ffd77a')
        s += f'<rect x="470" y="210" width="190" height="16" rx="8" fill="#2c3160"/>' + ''.join(f'<rect x="{480+i*60}" y="226" width="26" height="144" fill="#2c3160"/>' for i in range(3))
        s += sea(370, '#2b3a7a', '#151c45')
        return s
    if name == 'bus':
        s = sky('#ffe6b3', '#fff6e0') + ridge(rnd, 340, 60, '#9fd3a8', op=.8)
        s += f'<rect y="360" width="{W}" height="140" fill="#5b6475"/><rect y="420" width="{W}" height="6" fill="#fff" opacity=".0"/>' + ''.join(f'<rect x="{x}" y="425" width="50" height="6" fill="#fff" opacity=".8"/>' for x in range(20, W, 110))
        s += f'<g transform="translate(250,250)"><rect width="380" height="150" rx="26" fill="#e11d48"/><rect x="20" y="22" width="300" height="60" rx="10" fill="#cfe9ff"/>'
        s += ''.join(f'<rect x="{20+i*76}" y="22" width="4" height="60" fill="#e11d48"/>' for i in range(1, 4))
        s += '<rect x="330" y="22" width="34" height="80" rx="8" fill="#cfe9ff"/><circle cx="80" cy="150" r="26" fill="#1f2937"/><circle cx="300" cy="150" r="26" fill="#1f2937"/><circle cx="80" cy="150" r="10" fill="#9ca3af"/><circle cx="300" cy="150" r="10" fill="#9ca3af"/></g>'
        return s
    if name == 'hotel':
        s = sky('#c9e2ff', '#eef6ff') + sun(W * 0.82, 110, 34, '#fff7d6')
        s += f'<rect x="250" y="120" width="400" height="300" rx="8" fill="#334a7d"/><rect x="230" y="100" width="440" height="30" rx="6" fill="#263a66"/>'
        for r in range(6):
            for c in range(8):
                s += f'<rect x="{272+c*48}" y="{150+r*42}" width="30" height="26" rx="3" fill="{"#ffd77a" if rnd.random()<.45 else "#9fb7e6"}"/>'
        s += f'<rect x="410" y="360" width="80" height="60" fill="#1b2a4d"/><rect y="420" width="{W}" height="80" fill="#9ccc8a"/>'
        s += palm(190, 440, 1.2, '#2c5b3e') + palm(720, 440, 1.3, '#2c5b3e')
        return s
    if name == 'cruise':
        s = sky('#7fc8ff', '#d8f0ff') + sun(W * 0.25, 130, 40, '#fff7da') + sea(330, '#2a8fd0', '#145f99')
        s += '<g transform="translate(250,200)"><path d="M0,130 h420 l-50,60 h-330z" fill="#ffffff"/><rect x="60" y="70" width="300" height="60" fill="#f1f5f9"/><rect x="110" y="30" width="200" height="40" fill="#e2e8f0"/>'
        s += ''.join(f'<circle cx="{80+i*30}" cy="100" r="7" fill="#1e3a8a"/>' for i in range(10))
        s += '<rect x="250" y="0" width="34" height="34" fill="#e11d48"/><path d="M0,190 h420" stroke="#1e3a8a" stroke-width="6"/></g>'
        return s
    if name == 'cab':
        s = sky('#d9f2ff', '#f5fbff') + skyline(rnd, 360, '#c3d2e8')
        s += f'<rect y="360" width="{W}" height="140" fill="#4b5563"/>' + ''.join(f'<rect x="{x}" y="425" width="50" height="6" fill="#fff" opacity=".8"/>' for x in range(20, W, 110))
        s += '<g transform="translate(300,280)"><path d="M20,70 q10,-50 70,-60 h130 q50,8 80,60 h40 q20,4 20,30 v30 h-360 v-30 q0,-26 20,-30z" fill="#f5b301"/><path d="M110,20 h100 q30,8 50,50 h-170z" fill="#cfe9ff"/><circle cx="90" cy="130" r="26" fill="#1f2937"/><circle cx="290" cy="130" r="26" fill="#1f2937"/><rect x="150" y="0" width="60" height="16" rx="4" fill="#1f2937"/></g>'
        return s
    if name == 'activity':
        s = sky('#a6e3ff', '#e9f8ff') + peaks(rnd, 420, '#7aa0c4', '#fff', 3) + ridge(rnd, 440, 60, '#5b9a6b')
        s += '<g transform="translate(560,90)"><path d="M0,60 a70,70 0 0 1 140,0z" fill="#e11d48"/><path d="M0,60 l70,90 l70,-90" stroke="#374151" stroke-width="2" fill="none"/><rect x="58" y="150" width="24" height="20" rx="3" fill="#7c4a24"/></g>'
        return s
    if name == 'insurance':
        s = sky('#d8ecff', '#f3f9ff')
        s += '<g transform="translate(330,90)"><path d="M120,0 L240,40 V160 C240,250 180,300 120,330 C60,300 0,250 0,160 V40Z" fill="#16a34a"/><path d="M70,170 l40,40 l80,-90" stroke="#fff" stroke-width="22" fill="none" stroke-linecap="round" stroke-linejoin="round"/></g>'
        s += '<path d="M90,120 q40,-30 80,0 l-40,10z" fill="#94a3b8"/><path d="M720,180 q40,-30 80,0 l-40,10z" fill="#94a3b8"/>'
        return s
    if name == 'visa':
        s = sky('#efe7ff', '#fbf8ff')
        s += '<g transform="translate(320,70)"><rect width="260" height="360" rx="22" fill="#1e3a8a"/><circle cx="130" cy="150" r="60" stroke="#facc15" stroke-width="6" fill="none"/><path d="M70,150 h120 M130,90 v120 M85,115 q45,20 90,0 M85,185 q45,-20 90,0" stroke="#facc15" stroke-width="4" fill="none"/><rect x="60" y="260" width="140" height="14" rx="7" fill="#facc15"/></g>'
        s += '<g transform="translate(600,250) rotate(-12)"><rect width="150" height="100" rx="10" fill="#fff" stroke="#e11d48" stroke-width="6"/><text x="75" y="62" font-family="Arial" font-size="28" font-weight="700" fill="#e11d48" text-anchor="middle">VISA</text></g>'
        return s
    if name == 'flight':
        s = sky('#6aa8ff', '#cfe4ff', '#f4f9ff') + sun(W * 0.8, 110, 40, '#fff8de')
        for cx, cy, r in ((160, 340, 60), (260, 350, 80), (650, 380, 70), (760, 370, 55)):
            s += f'<circle cx="{cx}" cy="{cy}" r="{r}" fill="#fff" opacity=".9"/>'
        s += '<g transform="translate(270,140) rotate(-12)"><path d="M0,60 h300 q50,0 60,20 q-10,20 -60,20 h-300 q-20,-20 0,-40z" fill="#ffffff"/><path d="M140,62 l-60,-80 h40 l90,80z M140,98 l-60,80 h40 l90,-80z" fill="#e11d48"/><path d="M0,62 l-20,-46 h30 l40,46z" fill="#e11d48"/><circle cx="330" cy="80" r="6" fill="#1e3a8a"/></g>'
        return s
    raise KeyError(name)


NAMES = ['goa', 'beach', 'phuket', 'phu-quoc', 'kashmir', 'hills', 'kerala', 'bali', 'dubai', 'singapore', 'city',
         'bus', 'hotel', 'cruise', 'cab', 'activity', 'insurance', 'visa', 'flight']

if __name__ == '__main__':
    OUT.mkdir(exist_ok=True)
    for n in NAMES:
        body = scene(n, random.Random(n))
        (OUT / f'{n}.svg').write_text(f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {W} {H}" preserveAspectRatio="xMidYMid slice" role="img" aria-label="{n} illustration">{body}</svg>\n', encoding='utf-8')
    print(f'{len(NAMES)} scenes -> {OUT}')
