#!/usr/bin/env python3
"""Analytics & operations hub layer for the compiled portal: Analytics
(overall + per service), Bookings desk, Group desk (every group request,
every service) and global search (Ctrl+K). Holiday & group pricing and
AI & automation have their own layers (tools/holiday-pricing, tools/ai-automation).

Runs after tools/admin-studio/patch_admin_studio.py (uses fmtH, the Theme
studio route/menu entries and the app shell as anchors).
Called by tools/build_portal.sh:
    python3 tools/analytics-hub/patch_analytics_hub.py <built frontend dir>
Every anchor is asserted, so a changed bundle fails loudly.
"""
import hashlib
import re
import shutil
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip analytics & operations hub layer'

SELLERS = '[`super_admin`,`staff`,`partner_admin`,`agent`]'
DESKS = '[`super_admin`,`staff`,`partner_admin`,`agent`,`sub_agent`]'
PAGES = [
    ('/analytics', 'FaAnalyticsPage', 'Analytics', '📊', SELLERS),
    ('/bookings-desk', 'FaBookingsDesk', 'Bookings desk', '🗂️', DESKS),
    ('/group-desk', 'FaGroupDesk', 'Group desk', '👥', DESKS),
]


def sub_once(s, old, new, label=None):
    n = s.count(old)
    assert n == 1, f'{label or old[:70]!r}: expected 1, found {n}'
    return s.replace(old, new)


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    if MARK in s:
        print('analytics hub patch already applied')
        return
    assert 'function FmtStudioPicker(' in s, 'run tools/admin-studio first'

    # World map shapes (generated from Natural Earth via world-atlas; see
    # world.json) are fetched only when the map is shown.
    world = (HERE / 'world.json').read_bytes()
    world_name = f'fmt-world-{hashlib.sha256(world).hexdigest()[:8]}.json'
    shutil.copyfile(HERE / 'world.json', assets / world_name)

    src = '\n'.join(p.read_text(encoding='utf-8').strip() for p in sorted((HERE / 'src').glob('*.js')))
    src = f'var FA_WORLD_URL=`/assets/{world_name}`;\n' + src
    assert src.startswith('var FA_WORLD_URL') and MARK in src
    s = sub_once(s, 'function Use(){', src + '\nfunction Use(){')

    # Routes + menu entries, after the Theme studio's.
    route = "(0,U.jsx)(H,{path:`/theme-studio`,element:(0,U.jsx)(FmtThemeStudioPage,{})})"
    s = sub_once(s, route, route + ''.join(
        f",(0,U.jsx)(H,{{path:`{p}`,element:(0,U.jsx)({c},{{}})}})" for p, c, *_ in PAGES))
    menu = "{to:`/theme-studio`,label:`Theme studio`,icon:`🎨`,roles:[`super_admin`,`staff`,`partner_admin`]}"
    s = sub_once(s, menu, ''.join(
        f"{{to:`{p}`,label:`{l}`,icon:`{i}`,roles:{r}}}," for p, _, l, i, r in PAGES) + menu)

    # Group desk rows link to /group-bookings?open=ID (and the hotel page):
    # those list pages open the request's detail modal from ?open=.
    for key in ('group-bookings', 'hotel-group-bookings'):
        anchor = f"[o,s]=(0,x.useState)(null),c=zi({{queryKey:[`{key}`,n]"
        s = sub_once(s, anchor, f"[o,s]=(0,x.useState)(()=>{{let e=Number(new URLSearchParams(window.location.search).get(`open`));return e>0?e:null}}),c=zi({{queryKey:[`{key}`,n]", key)

    # Global search button + Ctrl+K palette in the signed-in shell.
    shell = "children:[(0,U.jsx)(FmtAppBar,{}),(0,U.jsxs)(`aside`,{id:`fmt-side`"
    s = sub_once(s, shell, "children:[(0,U.jsx)(FmtAppBar,{}),(0,U.jsx)(FaGlobalSearch,{}),(0,U.jsxs)(`aside`,{id:`fmt-side`")

    # --- write ---------------------------------------------------------------
    css = (HERE / 'analytics_hub.css').read_text(encoding='utf-8')
    css_name = f'fmt-hub-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
    (assets / css_name).write_text(css, encoding='utf-8')
    new_main = f'index-{hashlib.sha256(s.encode()).hexdigest()[:8]}.js'
    for chunk in sorted(assets.glob('*.js')):
        if chunk.name == main_name:
            continue
        c = chunk.read_text(encoding='utf-8')
        if main_name in c:
            c = c.replace(main_name, new_main)
            base = chunk.name.rsplit('-', 1)[0]
            nn = f'{base}-{hashlib.sha256(c.encode()).hexdigest()[:8]}.js'
            (assets / nn).write_text(c, encoding='utf-8')
            chunk.unlink()
            s = s.replace(chunk.name, nn)
    (assets / main_name).unlink()
    (assets / new_main).write_text(s, encoding='utf-8')
    html = html.replace(main_name, new_main)
    html = html.replace('</head>', f'  <link rel="stylesheet" href="/assets/{css_name}">\n  </head>', 1)
    html_p.write_text(html, encoding='utf-8')
    print(f'analytics hub patch applied: {new_main} {css_name} {world_name}')


if __name__ == '__main__':
    main()
