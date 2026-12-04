#!/usr/bin/env python3
"""Draws our own city landmark artwork (SVG, no photos, no third-party art)
for the popular flight route cards and the hotel destination tiles.
    python3 tools/home-polish/make_landmarks.py
writes tools/home-polish/landmarks/<city>.svg (copied to /img/landmarks/)."""
from pathlib import Path

OUT = Path(__file__).resolve().parent / 'landmarks'
W, H = 400, 260
SKIES = {  # top, bottom, sun
    'dawn': ('#ffb88c', '#ffe7c2', '#fff4d6'),
    'day': ('#7cc4f2', '#dff1fb', '#fff7d1'),
    'dusk': ('#6a5acd', '#ff9a8b', '#ffd27a'),
    'gold': ('#f6a04d', '#fde3b0', '#fff3c4'),
    'night': ('#1e2a5a', '#53609a', '#f3f0d7'),
    'teal': ('#2bb3a3', '#c9f1e9', '#fff6cf'),
}
INK = '#1f2a4d'


def frame(sky, body, sun=(300, 70, 26), water=False):
    t, b, s = SKIES[sky]
    ground = ('<rect y="214" width="400" height="46" fill="#2b6f8f" opacity=".85"/>'
              '<path d="M0 226h400M30 238h120M220 244h150" stroke="#fff" stroke-opacity=".35" stroke-width="3"/>') if water else \
        '<path d="M0 214q100-14 200 0t200 0v46H0z" fill="#3c4a77"/>'
    return (f'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {W} {H}" preserveAspectRatio="xMidYMid slice">'
            f'<defs><linearGradient id="s" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="{t}"/><stop offset="1" stop-color="{b}"/></linearGradient></defs>'
            f'<rect width="400" height="260" fill="url(#s)"/>'
            f'<circle cx="{sun[0]}" cy="{sun[1]}" r="{sun[2] + 14}" fill="{s}" opacity=".35"/><circle cx="{sun[0]}" cy="{sun[1]}" r="{sun[2]}" fill="{s}"/>'
            f'<path d="M20 60q30-12 60 0M60 40q22-9 44 0" stroke="#fff" stroke-opacity=".6" stroke-width="5" fill="none" stroke-linecap="round"/>'
            f'<g fill="{INK}">{body}</g>{ground}</svg>')


def windows(x0, y0, cols, rows, dx, dy, w=4, h=6, fill='#ffe9a8'):
    return ''.join(f'<rect x="{x0 + c * dx}" y="{y0 + r * dy}" width="{w}" height="{h}" fill="{fill}" opacity=".8"/>' for c in range(cols) for r in range(rows))


def skyline(x, n=6, base=214):
    hs = [40, 64, 30, 52, 76, 44, 58, 36]
    return ''.join(f'<rect x="{x + i * 22}" y="{base - hs[i % 8]}" width="18" height="{hs[i % 8]}" opacity=".55"/>' for i in range(n))


ART = {
    # India Gate
    'delhi': frame('dawn', skyline(10, 4) + '<path d="M150 214V96h100v118h-30v-62a20 20 0 0 0-40 0v62z"/><rect x="140" y="84" width="120" height="14"/><rect x="160" y="70" width="80" height="16"/><path d="M178 70q22-22 44 0z"/>' + skyline(300, 4)),
    # Gateway of India
    'mumbai': frame('gold', '<path d="M110 214V110h180v104h-62v-56a28 28 0 0 0-56 0v56z"/><rect x="102" y="100" width="196" height="12"/>' + ''.join(f'<rect x="{x}" y="72" width="16" height="30"/><path d="M{x} 72q8-14 16 0z"/>' for x in (110, 150, 234, 274)) + '<path d="M180 100q20-34 40 0z"/>' + skyline(320, 3), water=True),
    # Vidhana Soudha
    'bengaluru': frame('day', '<rect x="70" y="140" width="260" height="74"/><rect x="60" y="132" width="280" height="10"/><rect x="160" y="104" width="80" height="30"/><path d="M168 104a32 32 0 0 1 64 0z"/><rect x="197" y="58" width="6" height="16"/>' + windows(80, 150, 22, 3, 11, 20, 5, 12)),
    # Temple gopuram
    'chennai': frame('gold', '<path d="M140 214l14-40h92l14 40z"/><path d="M154 174l10-30h72l10 30z"/><path d="M164 144l9-28h54l9 28z"/><path d="M173 116l8-24h38l8 24z"/><path d="M181 92l7-20h24l7 20z"/><rect x="186" y="60" width="28" height="12" rx="6"/><path d="M188 214v-26a12 12 0 0 1 24 0v26z" fill="#ffe9a8" opacity=".5"/>' + skyline(10, 3) + skyline(300, 4)),
    # Charminar
    'hyderabad': frame('dusk', '<rect x="140" y="120" width="120" height="94"/><path d="M168 214v-50a32 32 0 0 1 64 0v50z" fill="#ff9a8b" opacity=".55"/>' + ''.join(f'<rect x="{x}" y="70" width="14" height="144"/><path d="M{x - 2} 70a9 9 0 0 1 18 0z"/><rect x="{x - 3}" y="110" width="20" height="5"/><rect x="{x - 3}" y="88" width="20" height="5"/>' for x in (132, 254)) + '<rect x="134" y="114" width="132" height="8"/>' + skyline(10, 3)),
    # Howrah Bridge
    'kolkata': frame('dawn', '<g fill="none" stroke="#1f2a4d" stroke-width="6"><path d="M40 196h320"/><path d="M90 196V96M310 196V96M90 96L200 150 310 96M90 120L60 196M310 120l30 76M90 96l-50 100M310 96l50 100"/><path d="M110 196l20-90M150 196l20-60M250 196l-20-60M290 196l-20-90"/></g>', water=True),
    # Goa: beach, palms and an old church
    'goa': frame('teal', '<path d="M250 214v-70l40-30 40 30v70z"/><rect x="282" y="90" width="16" height="30"/><path d="M284 90l6-12 6 12z"/><path d="M280 214v-30a10 10 0 0 1 20 0v30z" fill="#ffe9a8" opacity=".6"/>' + ''.join(f'<path d="M{x} 214q6-50-4-96" stroke="#1f2a4d" stroke-width="6" fill="none"/><path d="M{x - 4} 118q-30-6-46 14q26-14 46-10zm0 0q30-8 48 10q-26-12-48-6zm0 0q-12-22-34-24q20 10 34 28z"/>' for x in (70, 150)), water=True),
    # Burj Khalifa
    'dubai': frame('gold', skyline(20, 5) + '<path d="M196 214V60l4-36 4 36v154z"/><path d="M186 214V100h28v114z"/><path d="M176 214v-70h48v70z"/>' + skyline(250, 6)),
    # Marina Bay Sands
    'singapore': frame('night', '<rect x="120" y="96" width="34" height="118"/><rect x="183" y="96" width="34" height="118"/><rect x="246" y="96" width="34" height="118"/><path d="M104 84h196q6 8-6 12H110q-12-4-6-12z"/>' + windows(126, 106, 3, 9, 10, 11, 5, 5) + windows(189, 106, 3, 9, 10, 11, 5, 5) + windows(252, 106, 3, 9, 10, 11, 5, 5) + skyline(10, 4), sun=(70, 60, 16), water=True),
    # Clock tower by the river
    'london': frame('day', '<rect x="180" y="80" width="40" height="134"/><circle cx="200" cy="100" r="14" fill="#fff7d1"/><path d="M176 80l24-46 24 46z"/><rect x="198" y="20" width="4" height="16"/><rect x="230" y="150" width="140" height="64"/>' + ''.join(f'<path d="M{x} 150l7-16 7 16z"/>' for x in range(232, 370, 22)) + skyline(20, 6), water=True),
    # Hawa Mahal
    'jaipur': frame('dusk', '<path d="M100 214v-60h40v-30h30v-26h60v26h30v30h40v60z" fill="#b5475b"/>' + ''.join(f'<path d="M{x} {y}a5 5 0 0 1 10 0v8h-10z" fill="#ffe0b8" opacity=".85"/>' for x in range(108, 292, 16) for y in (168, 188) ) + ''.join(f'<path d="M{x} {y}a5 5 0 0 1 10 0v8h-10z" fill="#ffe0b8" opacity=".85"/>' for x in range(146, 254, 16) for y in (136,)) + ''.join(f'<path d="M{x} 112a5 5 0 0 1 10 0v8h-10z" fill="#ffe0b8" opacity=".85"/>' for x in range(176, 226, 16)) + ''.join(f'<path d="M{x} 98q7-14 14 0z" fill="#b5475b"/>' for x in range(170, 230, 15))),
    # Chinese fishing nets
    'kochi': frame('teal', '<g fill="none" stroke="#1f2a4d" stroke-width="4"><path d="M60 214L150 110M150 110l90 40M150 110L120 60M120 60l-40 70M240 150q-30 20-60 0"/><path d="M220 214l90-110M310 104l60 40M310 104l-24-50M286 54l-36 70"/></g><path d="M180 150q30 30 60 0z" opacity=".35"/><path d="M340 144q-30 28-60 0z" opacity=".35"/>', water=True),
    # Temple spires
    'bangkok': frame('gold', '<path d="M190 214l4-120 6-60 6 60 4 120z"/><path d="M150 214l3-70 7-30 7 30 3 70z"/><path d="M230 214l3-70 7-30 7 30 3 70z"/><rect x="130" y="190" width="140" height="24"/>' + skyline(300, 4), water=True),
    # Hill fort gate
    'pune': frame('gold', '<rect x="80" y="140" width="240" height="74"/>' + ''.join(f'<rect x="{x}" y="130" width="12" height="12"/>' for x in range(80, 320, 24)) + '<rect x="160" y="110" width="80" height="104"/><path d="M182 214v-40a18 18 0 0 1 36 0v40z" fill="#ffe0b8" opacity=".55"/><circle cx="120" cy="150" r="30"/><circle cx="280" cy="150" r="30"/>'),
    # Twin minarets
    'ahmedabad': frame('dawn', '<rect x="140" y="140" width="120" height="74"/><path d="M178 214v-40a22 22 0 0 1 44 0v40z" fill="#ffe0b8" opacity=".55"/>' + ''.join(f'<rect x="{x}" y="70" width="16" height="144"/><path d="M{x - 2} 70q10-20 20 0z"/><rect x="{x - 3}" y="100" width="22" height="5"/><rect x="{x - 3}" y="128" width="22" height="5"/>' for x in (122, 262)) + skyline(10, 3)),
    'city': frame('day', skyline(10, 17)),
}


def main():
    OUT.mkdir(exist_ok=True)
    for name, svg in ART.items():
        (OUT / f'{name}.svg').write_text(svg, encoding='utf-8')
    print(f'wrote {len(ART)} landmark drawings to {OUT}')


if __name__ == '__main__':
    main()
