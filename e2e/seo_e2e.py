#!/usr/bin/env python3
"""Checks every public URL of the website as a search engine sees it (no
JavaScript): status, unique title and description, canonical, robots,
Open Graph / Twitter tags, valid JSON-LD, headline and text in the HTML;
per site (main site and a white-label partner's host).

Needs the API and the website (seo.php) running:
  WEB_URL=http://127.0.0.1:8040 python3 e2e/seo_e2e.py
Hosts are sent in the Host header: MAIN_HOST (demo.fyndmytrip.com) and
PARTNER_HOST (acmetravel.fyndmytrip.com, the seeded white-label partner).
"""
import json
import os
import re
import sys
import urllib.error
import urllib.request
from html.parser import HTMLParser

WEB = os.environ.get('WEB_URL', 'http://127.0.0.1:8040').rstrip('/')
MAIN = os.environ.get('MAIN_HOST', 'demo.fyndmytrip.com')
PARTNER = os.environ.get('PARTNER_HOST', 'acmetravel.fyndmytrip.com')
PARTNER_NAME = os.environ.get('PARTNER_NAME', 'Acme Travel (White-Label demo)')
fails, passes = [], 0


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None


OPENER = urllib.request.build_opener(NoRedirect)


def get(path, host):
    req = urllib.request.Request(WEB + path, headers={'Host': host, 'User-Agent': 'Googlebot/2.1 (seo check)'})
    try:
        r = OPENER.open(req, timeout=30)
        return r.status, dict(r.headers), r.read().decode('utf-8')
    except urllib.error.HTTPError as e:
        return e.code, dict(e.headers), e.read().decode('utf-8', 'replace')


class Head(HTMLParser):
    def __init__(self):
        super().__init__()
        self.meta, self.links, self.title, self.ld, self._t, self._ld, self.h1, self._h1, self.text = {}, {}, None, [], False, False, [], False, []

    def handle_starttag(self, tag, a):
        a = dict(a)
        if tag == 'title':
            self._t = True
        elif tag == 'meta' and ('name' in a or 'property' in a):
            self.meta.setdefault(a.get('name') or a.get('property'), []).append(a.get('content'))
        elif tag == 'link' and a.get('rel'):
            self.links.setdefault(a['rel'], []).append(a.get('href'))
        elif tag == 'script' and a.get('type') == 'application/ld+json':
            self._ld = True
            self.ld.append('')
        elif tag == 'h1':
            self._h1 = True
            self.h1.append('')

    def handle_endtag(self, tag):
        if tag == 'title':
            self._t = False
        elif tag == 'script':
            self._ld = False
        elif tag == 'h1':
            self._h1 = False

    def handle_data(self, d):
        if self._t:
            self.title = (self.title or '') + d
        if self._ld:
            self.ld[-1] += d
        if self._h1:
            self.h1[-1] += d
        self.text.append(d)


def check(cond, msg):
    global passes
    if cond:
        passes += 1
    else:
        fails.append(msg)


def page(path, host, *, status=200, indexable=True, brand='FyndMyTrip', origin=None):
    code, headers, body = get(path, host)
    check(code == status, f'{host}{path}: status {code}, expected {status}')
    h = Head()
    h.feed(body)
    one = lambda k: (h.meta.get(k) or [None])[0]
    check(h.title and len(h.title.strip()) > 5, f'{host}{path}: no title')
    check(list(h.meta).count('description') == 1 and len(h.meta['description']) == 1, f'{host}{path}: description tags {h.meta.get("description")}')
    check(len(h.ld) <= 1, f'{host}{path}: {len(h.ld)} JSON-LD blocks')
    robots = one('robots') or ''
    if status != 200:
        check('noindex' in robots, f'{host}{path}: {status} page must be noindex ({robots})')
        return h, body
    desc = one('description') or ''
    check(40 <= len(desc) <= 160, f'{host}{path}: description length {len(desc)}: {desc!r}')
    check(len(h.title) <= 80 + max(0, len(brand) - 10), f'{host}{path}: title length {len(h.title)}')
    if indexable:
        check(robots.startswith('index'), f'{host}{path}: robots {robots!r}')
        canon = (h.links.get('canonical') or [None])[0]
        exp = (origin or f'https://{host}') + path
        check(canon == exp, f'{host}{path}: canonical {canon} expected {exp}')
        check(one('og:url') == exp, f'{host}{path}: og:url {one("og:url")}')
        check(one('og:title') == h.title, f'{host}{path}: og:title differs from title')
        check(one('og:description') == desc, f'{host}{path}: og:description differs')
        check(one('twitter:title') == h.title, f'{host}{path}: twitter:title differs')
        check(one('og:site_name') == brand, f'{host}{path}: og:site_name {one("og:site_name")}')
        check(h.title.endswith(brand) or brand in h.title, f'{host}{path}: brand {brand!r} not in title {h.title!r}')
        check(len(h.ld) == 1, f'{host}{path}: no JSON-LD')
        if h.ld:
            try:
                g = json.loads(h.ld[0])['@graph']
                types = [n.get('@type') for n in g]
                check('TravelAgency' in types and 'WebPage' in types, f'{host}{path}: graph types {types}')
                if path not in ('/', '/store/'):
                    check('BreadcrumbList' in types, f'{host}{path}: no BreadcrumbList')
                for n in g:
                    if n.get('@type') == 'TravelAgency':
                        check(n['name'] == brand, f'{host}{path}: org name {n["name"]}')
            except Exception as e:  # noqa: BLE001
                check(False, f'{host}{path}: JSON-LD invalid {e}')
        check(len([x for x in h.h1 if x.strip()]) == 1, f'{host}{path}: h1 count {h.h1}')
        check(len(''.join(h.text)) > 200, f'{host}{path}: too little text for crawlers')
    if brand != 'FyndMyTrip':
        check('FyndMyTrip' not in (h.title + desc + ''.join(h.ld)), f'{host}{path}: FyndMyTrip shown on partner site')
    return h, body


def main():
    cfg_code, _, robots = get('/robots.txt', MAIN)
    check(cfg_code == 200 and f'Sitemap: https://{MAIN}/sitemap.xml' in robots, f'robots.txt {cfg_code}: {robots[:200]}')
    check('Disallow: /dashboard' in robots and 'Disallow: /*/checkout' in robots, 'robots.txt private rules')
    check('Disallow: /packages' not in robots and 'Disallow: /visa\n' not in robots, 'robots.txt blocks a public page')
    _, _, probots = get('/robots.txt', PARTNER)
    check(f'Sitemap: https://{PARTNER}/sitemap.xml' in probots, f'partner robots: {probots[-120:]}')

    code, _, sm = get('/sitemap.xml', MAIN)
    locs = re.findall(r'<loc>([^<]+)</loc>', sm)
    check(code == 200 and len(locs) > 60, f'sitemap {code} with {len(locs)} urls')
    check(all(u.startswith(f'https://{MAIN}/') for u in locs), 'sitemap has another host')
    check(len(locs) == len(set(locs)), 'sitemap has duplicates')
    for must in ('/packages/', '/holidays/', '/visa/', '/flights/', '/about-us', '/contact-us'):
        check(any(must in u for u in locs), f'sitemap lacks {must}')
    check(not any(x in sm for x in ('/dashboard', '/login', '/checkout')), 'sitemap lists a private page')

    titles, descs = {}, {}
    paths = [u.replace(f'https://{MAIN}', '') or '/' for u in locs]
    for path in paths:
        h, _ = page(path, MAIN)
        t = (h.title or '').strip()
        d = ((h.meta.get('description') or [''])[0] or '').strip()
        check(t not in titles, f'duplicate title {t!r}: {path} and {titles.get(t)}')
        check(d not in descs, f'duplicate description: {path} and {descs.get(d)}')
        titles[t], descs[d] = path, path

    # Database pages carry their own data.
    pkg = next(p for p in paths if p.startswith('/packages/'))
    h, body = page(pkg, MAIN)
    g = json.loads(h.ld[0])['@graph']
    trip = next((n for n in g if isinstance(n.get('@type'), list) and 'TouristTrip' in n['@type']), None)
    check(trip and trip['offers']['price'] and trip['offers']['priceCurrency'], f'{pkg}: no TouristTrip offer')
    check('Day-wise itinerary' in body or 'From ' in body, f'{pkg}: no package text')
    check((h.meta.get('og:type') or [''])[0] == 'product', f'{pkg}: og:type')
    check('"params"' in body, 'FMT_SEO_PAGE missing')
    dest = next(p for p in paths if p.startswith('/holidays/'))
    _, body = page(dest, MAIN)
    check('"params":{"booking_scope"' in body, f'{dest}: landing filters missing')
    visa = next(p for p in paths if p.startswith('/visa/'))
    h, _ = page(visa, MAIN)
    check('FAQPage' in h.ld[0], f'{visa}: no FAQ')

    # Not found, private and sign-in pages.
    page('/packages/no-such-package', MAIN, status=404)
    page('/holidays/atlantis-tour-packages', MAIN, status=404)
    page('/visa/narnia-visa', MAIN, status=404)
    page('/no-such-page', MAIN, status=404)
    h, _ = page('/dashboard', MAIN, indexable=False)
    check('noindex, nofollow' in ((h.meta.get('robots') or [''])[0]), '/dashboard must be noindex, nofollow')
    check(not h.links.get('canonical'), '/dashboard has a canonical')
    h, _ = page('/login', MAIN, indexable=False)
    check((h.meta.get('robots') or [''])[0] == 'noindex, follow', '/login robots')
    h, _ = page('/manage-trip/AbC123', MAIN, indexable=False)
    check('nofollow' in (h.meta.get('robots') or [''])[0], 'manage-trip must be private')

    # One address per page.
    for raw, to in (('/flights/', '/flights'), ('/Packages', '/packages'), ('/FLIGHTS/Delhi-To-Mumbai-Flights', '/flights/delhi-to-mumbai-flights'), ('/holidays', '/packages')):
        code, hd, _ = get(raw, MAIN)
        check(code == 301 and hd.get('Location') == to, f'{raw}: {code} -> {hd.get("Location")}')
    code, hd, _ = get('/quote/AbCdEf', MAIN)
    check(code == 200, f'/quote token path changed: {code} {hd.get("Location")}')

    # Partner site: own name, own address, no FyndMyTrip.
    for path in ['/', '/flights', '/flights/delhi-to-mumbai-flights', '/packages', pkg, dest, visa, '/partners', '/about-us', '/contact-us']:
        page(path, PARTNER, brand=PARTNER_NAME)
    code, _, psm = get('/sitemap.xml', PARTNER)
    check(code == 200 and f'<loc>https://{PARTNER}/</loc>' in psm and f'https://{MAIN}' not in psm, 'partner sitemap host')

    # Storefront home.
    h, _ = page('/store/', MAIN, origin=f'https://{MAIN}')
    h, _ = page('/store/', PARTNER, brand=PARTNER_NAME)

    print(f'SEO checks: {passes} passed, {len(fails)} failed ({len(paths)} sitemap pages on {MAIN})')
    for f in fails[:80]:
        print('  FAIL', f)
    sys.exit(1 if fails else 0)


if __name__ == '__main__':
    main()
