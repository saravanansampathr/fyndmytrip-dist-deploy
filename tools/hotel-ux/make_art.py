#!/usr/bin/env python3
"""Flat illustrations for hotel photo slots (exterior, lobby, pool, rooms,
restaurant, bathroom, gym, spa, garden). Shown only when a hotel has no
photo for a slot, so a page never shows a broken image. Writes art/hx-*.svg."""
from pathlib import Path
OUT = Path(__file__).resolve().parent / 'art'
W, H = 800, 500

def svg(body, sky=('#dbeafe', '#f8fafc')):
    return (f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {W} {H}" preserveAspectRatio="xMidYMid slice">'
            f'<defs><linearGradient id="s" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="{sky[0]}"/><stop offset="1" stop-color="{sky[1]}"/></linearGradient>'
            '<linearGradient id="w" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#38bdf8"/><stop offset="1" stop-color="#0369a1"/></linearGradient>'
            '<linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#fde68a"/><stop offset="1" stop-color="#f59e0b"/></linearGradient></defs>'
            f'<rect width="{W}" height="{H}" fill="url(#s)"/>{body}</svg>')

def palm(x, y, s=1.0):
    return (f'<g transform="translate({x} {y}) scale({s})"><path d="M0 0 C 6 -60 2 -120 10 -170" stroke="#7c4a1e" stroke-width="9" fill="none" stroke-linecap="round"/>'
            '<g fill="#15803d"><path d="M10 -170 q-60 -10 -90 30 q50 -30 90 -30z"/><path d="M10 -170 q60 -15 90 25 q-50 -25 -90 -25z"/>'
            '<path d="M10 -170 q-30 -45 -80 -45 q45 10 80 45z"/><path d="M10 -170 q35 -45 85 -40 q-48 8 -85 40z"/></g></g>')

def windows(x0, y0, cols, rows, w=34, h=26, gx=14, gy=16, lit='#fde68a', off='#bfdbfe'):
    out = []
    for r in range(rows):
        for c in range(cols):
            col = lit if (r * 7 + c * 3) % 5 == 0 else off
            out.append(f'<rect x="{x0 + c * (w + gx)}" y="{y0 + r * (h + gy)}" width="{w}" height="{h}" rx="3" fill="{col}"/>')
    return ''.join(out)

def bed(x, y, w, color='#1e3a8a', twin=False):
    if twin:
        return bed(x, y, w // 2 - 10, color) + bed(x + w // 2 + 10, y, w // 2 - 10, color)
    return (f'<rect x="{x}" y="{y - 70}" width="{w}" height="70" rx="10" fill="#7c2d12"/>'
            f'<rect x="{x}" y="{y}" width="{w}" height="60" rx="8" fill="#f8fafc"/>'
            f'<rect x="{x}" y="{y + 18}" width="{w}" height="42" rx="6" fill="{color}"/>'
            f'<rect x="{x + 14}" y="{y - 22}" width="{w // 2 - 22}" height="30" rx="12" fill="#fff" stroke="#e2e8f0"/>'
            f'<rect x="{x + w // 2 + 8}" y="{y - 22}" width="{w // 2 - 22}" height="30" rx="12" fill="#fff" stroke="#e2e8f0"/>'
            f'<rect x="{x + 6}" y="{y + 60}" width="10" height="22" fill="#78350f"/><rect x="{x + w - 16}" y="{y + 60}" width="10" height="22" fill="#78350f"/>')

def room(kind):
    wall = {'standard': ('#fef3c7', '#fde68a'), 'deluxe': ('#ede9fe', '#ddd6fe'), 'suite': ('#e0f2fe', '#bae6fd')}[kind]
    b = f'<rect width="{W}" height="330" fill="{wall[0]}"/><rect y="330" width="{W}" height="170" fill="#d6b48a"/>'
    b += '<rect x="520" y="60" width="220" height="170" rx="6" fill="#7dd3fc" stroke="#fff" stroke-width="10"/><circle cx="690" cy="105" r="22" fill="#fde68a"/>'
    b += '<path d="M520 200 q60 -40 110 -10 q50 -35 110 5 v35 h-220z" fill="#0ea5e9" opacity=".7"/>' if kind == 'suite' else '<path d="M520 230 l60 -55 l50 40 l40 -30 l70 45z" fill="#16a34a" opacity=".6"/>'
    b += '<rect x="80" y="80" width="140" height="100" rx="4" fill="#fff" stroke="#a16207" stroke-width="6"/><path d="M95 165 l40 -45 l30 30 l25 -20 l25 35z" fill="#f59e0b" opacity=".7"/>'
    b += bed(110, 320, 340, '#1e3a8a' if kind != 'deluxe' else '#7c3aed', twin=(kind == 'standard'))
    b += '<rect x="470" y="330" width="70" height="60" rx="4" fill="#92400e"/><rect x="490" y="290" width="10" height="40" fill="#64748b"/><path d="M480 290 h30 l-8 -26 h-14z" fill="#fef08a"/>'
    if kind == 'suite':
        b += '<rect x="580" y="330" width="170" height="70" rx="14" fill="#0f766e"/><rect x="590" y="300" width="150" height="40" rx="12" fill="#14b8a6"/>'
    return svg(b)

SCENES = {
    'exterior': svg('<circle cx="660" cy="90" r="40" fill="#fde68a"/><rect x="230" y="110" width="340" height="300" rx="6" fill="#1e3a8a"/>'
                    '<rect x="215" y="95" width="370" height="24" rx="4" fill="#172554"/>' + windows(255, 140, 6, 5)
                    + '<rect x="360" y="350" width="80" height="60" fill="#0f172a"/><rect x="330" y="335" width="140" height="14" rx="4" fill="#e11d48"/>'
                    '<rect y="410" width="800" height="90" fill="#86efac"/><rect y="440" width="800" height="60" fill="#cbd5e1"/>' + palm(150, 430) + palm(660, 430, 1.1)),
    'lobby': svg('<rect width="800" height="360" fill="#fef9c3"/><rect y="360" width="800" height="140" fill="#e7e5e4"/>'
                 '<path d="M0 360 L800 360" stroke="#a8a29e" stroke-width="4"/><g fill="#d6d3d1">' + ''.join(f'<rect x="{x}" y="0" width="34" height="360"/>' for x in (120, 646)) + '</g>'
                 '<circle cx="400" cy="70" r="46" fill="url(#g)"/><path d="M400 0 v24" stroke="#a16207" stroke-width="4"/>'
                 '<rect x="250" y="250" width="300" height="110" rx="10" fill="#78350f"/><rect x="250" y="240" width="300" height="18" rx="6" fill="#d97706"/>'
                 '<text x="400" y="315" font-family="Arial" font-size="26" font-weight="700" fill="#fde68a" text-anchor="middle">RECEPTION</text>'
                 '<rect x="40" y="380" width="160" height="60" rx="14" fill="#9f1239"/><rect x="600" y="380" width="160" height="60" rx="14" fill="#9f1239"/>'
                 '<g fill="#16a34a"><circle cx="80" cy="300" r="34"/><circle cx="720" cy="300" r="34"/></g><rect x="70" y="320" width="20" height="40" fill="#78350f"/><rect x="710" y="320" width="20" height="40" fill="#78350f"/>', ('#fef9c3', '#fef3c7')),
    'pool': svg('<circle cx="640" cy="90" r="42" fill="#fde68a"/><rect y="250" width="800" height="250" fill="#f5e6c8"/>'
                '<rect x="60" y="300" width="680" height="160" rx="30" fill="url(#w)"/><g stroke="#e0f2fe" stroke-width="4" fill="none" opacity=".7">'
                '<path d="M110 350 q30 -12 60 0 t60 0"/><path d="M330 400 q30 -12 60 0 t60 0"/><path d="M520 340 q30 -12 60 0 t60 0"/></g>'
                '<rect x="200" y="180" width="400" height="80" fill="#1e40af"/>' + windows(220, 195, 7, 1, w=40, h=30, gx=13)
                + '<g fill="#fff"><rect x="90" y="262" width="90" height="16" rx="6"/><rect x="620" y="262" width="90" height="16" rx="6"/></g>'
                '<path d="M135 262 v-60 M665 262 v-60" stroke="#475569" stroke-width="5"/><path d="M95 205 q40 -40 80 0z M625 205 q40 -40 80 0z" fill="#e11d48"/>' + palm(40, 300) + palm(760, 300, 1.05)),
    'restaurant': svg('<rect width="800" height="320" fill="#7c2d12"/><rect y="320" width="800" height="180" fill="#451a03"/>'
                      '<g fill="url(#g)">' + ''.join(f'<circle cx="{x}" cy="70" r="18"/>' for x in (160, 320, 480, 640)) + '</g>'
                      + ''.join(f'<path d="M{x} 0 v52" stroke="#fde68a" stroke-width="3"/>' for x in (160, 320, 480, 640))
                      + ''.join(f'<ellipse cx="{x}" cy="330" rx="95" ry="22" fill="#fff"/><rect x="{x - 8}" y="340" width="16" height="80" fill="#a16207"/>'
                                f'<circle cx="{x - 40}" cy="322" r="12" fill="#e2e8f0"/><circle cx="{x + 40}" cy="322" r="12" fill="#e2e8f0"/><path d="M{x} 300 v-26" stroke="#fde68a" stroke-width="4"/><circle cx="{x}" cy="270" r="6" fill="#f59e0b"/>'
                                for x in (180, 400, 620))
                      + '<g fill="#9a3412">' + ''.join(f'<rect x="{x}" y="360" width="40" height="70" rx="8"/>' for x in (80, 250, 300, 470, 520, 690)) + '</g>', ('#7c2d12', '#7c2d12')),
    'bathroom': svg('<rect width="800" height="500" fill="#f1f5f9"/>' + ''.join(f'<rect x="{x}" y="{y}" width="78" height="78" fill="none" stroke="#e2e8f0" stroke-width="2"/>' for x in range(0, 800, 80) for y in range(0, 300, 80))
                    + '<rect y="300" width="800" height="200" fill="#cbd5e1"/><rect x="80" y="270" width="380" height="130" rx="60" fill="#fff" stroke="#94a3b8" stroke-width="4"/>'
                    '<rect x="100" y="282" width="340" height="30" rx="14" fill="#bae6fd"/><path d="M430 270 v-70 h-40" stroke="#94a3b8" stroke-width="8" fill="none"/>'
                    '<rect x="540" y="230" width="180" height="20" rx="8" fill="#fff" stroke="#94a3b8" stroke-width="3"/><rect x="560" y="250" width="140" height="120" fill="#e2e8f0"/>'
                    '<ellipse cx="630" cy="225" rx="44" ry="12" fill="#e0f2fe"/><rect x="570" y="70" width="120" height="140" rx="60" fill="#bae6fd" stroke="#94a3b8" stroke-width="5"/>'
                    '<g fill="#fff" stroke="#cbd5e1"><rect x="120" y="120" width="70" height="110" rx="6"/><rect x="200" y="120" width="70" height="110" rx="6"/></g>', ('#f1f5f9', '#f1f5f9')),
    'gym': svg('<rect width="800" height="330" fill="#1e293b"/><rect y="330" width="800" height="170" fill="#334155"/>'
               '<rect x="60" y="60" width="680" height="200" rx="8" fill="#0ea5e9" opacity=".35"/>' + palm(150, 260, .8) + palm(650, 260, .8)
               + '<g fill="#0f172a"><rect x="110" y="330" width="200" height="40" rx="10"/><rect x="290" y="250" width="16" height="90"/><rect x="250" y="240" width="80" height="20" rx="6"/></g>'
               '<rect x="120" y="318" width="180" height="16" rx="8" fill="#e11d48"/><g fill="#94a3b8"><rect x="440" y="300" width="260" height="10" rx="5"/><rect x="430" y="270" width="26" height="70" rx="6"/><rect x="684" y="270" width="26" height="70" rx="6"/>'
               '<rect x="470" y="380" width="60" height="16" rx="6"/><rect x="560" y="380" width="60" height="16" rx="6"/></g><g fill="#e11d48"><circle cx="462" cy="388" r="16"/><circle cx="538" cy="388" r="16"/><circle cx="552" cy="388" r="16"/><circle cx="628" cy="388" r="16"/></g>', ('#1e293b', '#1e293b')),
    'spa': svg('<rect width="800" height="500" fill="#ecfccb"/><rect y="340" width="800" height="160" fill="#d9f99d"/>'
               '<rect x="160" y="270" width="480" height="60" rx="20" fill="#fff" stroke="#a3e635" stroke-width="4"/><rect x="180" y="330" width="20" height="60" fill="#65a30d"/><rect x="600" y="330" width="20" height="60" fill="#65a30d"/>'
               '<rect x="250" y="250" width="300" height="30" rx="14" fill="#f0fdf4"/><g fill="#fafaf9"><rect x="560" y="160" width="60" height="20" rx="6"/><rect x="565" y="140" width="50" height="20" rx="6"/></g>'
               '<g><ellipse cx="260" cy="160" rx="26" ry="14" fill="#a8a29e"/><ellipse cx="260" cy="140" rx="20" ry="11" fill="#78716c"/><ellipse cx="260" cy="124" rx="14" ry="8" fill="#57534e"/></g>'
               '<g fill="#f472b6"><circle cx="420" cy="150" r="10"/><circle cx="440" cy="158" r="10"/><circle cx="430" cy="140" r="10"/></g><path d="M430 168 v40" stroke="#16a34a" stroke-width="4"/>'
               '<g fill="#fde68a"><circle cx="120" cy="420" r="10"/><circle cx="680" cy="420" r="10"/></g>', ('#ecfccb', '#ecfccb')),
    'garden': svg('<circle cx="680" cy="80" r="40" fill="#fde68a"/><rect y="280" width="800" height="220" fill="#4ade80"/><path d="M0 300 q200 -60 400 0 t400 0 v200 h-800z" fill="#22c55e"/>'
                  '<path d="M360 500 q40 -110 40 -200 q0 90 40 200z" fill="#e7e5e4"/><g fill="#166534">' + ''.join(f'<circle cx="{x}" cy="{y}" r="{r}"/>' for x, y, r in ((90, 250, 60), (180, 230, 70), (620, 240, 70), (720, 260, 55))) + '</g>'
                  '<g fill="#f472b6">' + ''.join(f'<circle cx="{x}" cy="{y}" r="7"/>' for x, y in ((120, 360), (160, 380), (240, 350), (560, 370), (640, 350), (700, 390))) + '</g>'
                  '<rect x="470" y="330" width="120" height="14" rx="6" fill="#92400e"/><rect x="480" y="344" width="10" height="30" fill="#78350f"/><rect x="570" y="344" width="10" height="30" fill="#78350f"/>' + palm(300, 300, .8)),
    'room-standard': room('standard'),
    'room-deluxe': room('deluxe'),
    'room-suite': room('suite'),
}
SCENES['property'] = SCENES['exterior']

if __name__ == '__main__':
    OUT.mkdir(exist_ok=True)
    for k, v in SCENES.items():
        (OUT / f'hx-{k}.svg').write_text(v, encoding='utf-8')
    print(len(SCENES), 'scenes')
