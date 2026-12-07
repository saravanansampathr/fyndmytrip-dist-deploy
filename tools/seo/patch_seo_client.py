#!/usr/bin/env python3
"""SEO inside the compiled portal (frontend/). Run by tools/build_portal.sh
after the bot-check patch and before build_seo.py.

  - kY (the page-title hook) uses the page's live title from the server
    (database pages and admin overrides) when there is one, puts the
    partner's own brand in fixed page titles, and keeps the Open Graph /
    Twitter title and description in step with the tab title;
  - on every page change, database pages (packages, destinations, visa
    countries, policy pages) get their title from GET /seo/page, a page the
    server called "not found" gets noindex, and on a site that must not be
    indexed (the demo) no page drops its noindex;
  - canonical links use the site's own address from the server;
  - new routes /holidays/<place>-tour-packages and /visa/<country>-visa
    show the package / visa list for that destination.
Then renames the bundle by content hash (browsers cache it forever).
Usage: python3 tools/seo/patch_seo_client.py <frontend_dir>
"""
import hashlib
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = pathlib.Path(sys.argv[1])
MARK = '/* ---------- SEO in the app (tools/seo) ----------'


def sub_once(s, old, new):
    assert s.count(old) == 1, (s.count(old), old[:100])
    return s.replace(old, new, 1)


def component(s, path):
    m = re.search(r'\(0,U\.jsx\)\(H,\{path:`' + re.escape(path) + r'`,element:\(0,U\.jsx\)\(([A-Za-z0-9_$]+),\{\}\)\}\),', s)
    assert m, f'route {path} not found'
    return m


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    if MARK in s:
        print('SEO client patch already applied')
        return

    s = sub_once(s, 'function Use(){', (HERE / 'seo_client.src.js').read_text(encoding='utf-8').strip() + '\nfunction Use(){')

    # Title hook.
    s = sub_once(s, 'fmtP&&(e=fmtP.title,t=fmtP.description);(0,x.useEffect)(()=>{let n=document.title;document.title=e;',
                 'fmtP&&(e=fmtSeoB(fmtP.title),t=fmtSeoB(fmtP.description));let fmtD=fmtSeoDyn[fmtSeoPath()];fmtD&&fmtD.title&&(e=fmtD.title,t=fmtD.description||t);'
                 '(0,x.useEffect)(()=>{let n=document.title;document.title=e;fmtSeoSet(e,t);')

    # Per-page tags on navigation (booking-ux fmtSeoTick).
    s = sub_once(s, 'lastSeo=p;let priv=', 'lastSeo=p;fmtSeoOnPath(p);let priv=')
    s = sub_once(s, 'url=location.origin+(p===`/`?`/`:p);', 'url=fmtSeoOrigin()+(p===`/`?`/`:p);')
    s = sub_once(s, 'meta(`meta[name="robots"]`,`name`,`robots`,priv?`noindex, nofollow`:null);',
                 'meta(`meta[name="robots"]`,`name`,`robots`,priv?`noindex, nofollow`:fmtSeoNoIdx()?`noindex, follow`:`index, follow, max-image-preview:large, max-snippet:-1`);')
    s = sub_once(s, 'if(pg){meta(`meta[property="og:title"]`,`property`,`og:title`,pg.title);meta(`meta[property="og:description"]`,`property`,`og:description`,pg.description)}',
                 'if(pg){meta(`meta[property="og:title"]`,`property`,`og:title`,fmtSeoB(pg.title));meta(`meta[property="og:description"]`,`property`,`og:description`,fmtSeoB(pg.description))}')

    # Destination landing routes.
    pk = component(s, '/packages')
    s = s.replace(pk.group(0), pk.group(0) + '(0,U.jsx)(H,{path:`/holidays/:fmtSlug`,element:(0,U.jsx)(FmtSeoLanding,{C:' + pk.group(1) + ',back:`/packages`})}),', 1)
    vi = component(s, '/visa')
    s = s.replace(vi.group(0), vi.group(0) + '(0,U.jsx)(H,{path:`/visa/:fmtSlug`,element:(0,U.jsx)(FmtSeoLanding,{C:' + vi.group(1) + ',back:`/visa`})}),', 1)

    # The package list reads the landing page's filters; the visa list its country.
    i = s.index('function ' + pk.group(1) + '(){')
    j = s.index('let[e]=Rn(),', i)
    assert j - i < 600, 'package list search params not found'
    s = s[:j] + 'let[e]=fmtSeoSP(Rn()),' + s[j + len('let[e]=Rn(),'):]
    i = s.index('function ' + vi.group(1) + '(){')
    old = '(0,x.useState)(()=>new URLSearchParams(location.search).get(`q`)||``)'
    j = s.index(old, i)
    assert j - i < 600, 'visa list query not found'
    s = s[:j] + '(0,x.useState)(()=>new URLSearchParams(location.search).get(`q`)||fmtSeoQ()||``)' + s[j + len(old):]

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
    html_p.write_text(html.replace(main_name, new_main), encoding='utf-8')
    print('SEO client patch applied:', new_main)


if __name__ == '__main__':
    main()
