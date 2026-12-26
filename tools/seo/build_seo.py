#!/usr/bin/env python3
"""Search-engine set-up of the website (frontend/): seo.php, its page data,
the HTML shell it fills, .htaccess, and fallback robots.txt / sitemap.xml.

The portal is a single-page app, so every URL used to answer with the same
empty index.html. Now .htaccess sends every page URL to seo.php, which
answers with the app's HTML carrying that page's own title, description,
canonical link, robots rule, Open Graph / Twitter tags, schema.org JSON-LD
and the page's headline, text and links, for the site being visited (the
main site or a white-label partner's own domain, with its own name and
address). Pages from the database (holiday packages, destination pages,
visa countries, policy pages) and admin overrides come from the API
(GET /api/seo/page, /api/seo/sitemap); fixed pages (home, services,
flight / bus / hotel routes, the B2B page) come from seo/pages.json, built
here from tools/seo/seo_data.py. /sitemap.xml and /robots.txt are answered
by seo.php per site too; the files written here are only the fallback when
PHP is not available (and what tools/domains/retarget.py reads).

Usage: python3 tools/seo/build_seo.py <frontend_dir> [https://site.url]
(default site: https://demo.fyndmytrip.com). Run after the bundle patches.
"""
import html
import json
import pathlib
import re
import shutil
import sys
from datetime import date

HERE = pathlib.Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import seo_data as D  # noqa: E402

ROOT = pathlib.Path(sys.argv[1] if len(sys.argv) > 1 else HERE.parents[1] / 'frontend')
SITE = (sys.argv[2] if len(sys.argv) > 2 else 'https://demo.fyndmytrip.com').rstrip('/')
E = html.escape

SECTION = {'flight': ('/flights', 'Flights'), 'bus': ('/buses', 'Bus tickets'), 'hotel': ('/hotels', 'Hotels')}
# Header links of the pre-rendered text: [path, label, service it needs].
NAV = [['/flights', 'Flights', 'flight'], ['/hotels', 'Hotels', 'hotel'], ['/buses', 'Bus tickets', 'bus'], ['/cabs', 'Cabs', 'cab'],
       ['/packages', 'Holiday packages', 'holiday'], ['/cruises', 'Cruises', 'cruise'], ['/activities', 'Activities', 'activity'],
       ['/insurance', 'Travel insurance', 'insurance'], ['/visa', 'Visa', 'visa'], ['/partners', 'For travel agents (B2B)', None]]
FOOTER = ('<a href="/about-us">About us</a> · <a href="/contact-us">Contact us</a> · <a href="/partners">Partner with us</a> · '
          '<a href="/privacy-policy">Privacy policy</a> · <a href="/terms-and-conditions">Terms of use</a> · '
          '<a href="/cancellation-policy">Cancellation policy</a> · <a href="/refund-policy">Refund policy</a> · '
          '<a href="/cookie-policy">Cookie policy</a> · <a href="/grievance-redressal">Grievance redressal</a>')
# Public routes of the app; every other route is an account / back-office page.
PUBLIC_ROUTES = {'/', '/flights', '/hotels', '/buses', '/cabs', '/insurance', '/cruises', '/activities', '/visa', '/packages',
                 '/about-us', '/contact-us', '/privacy-policy', '/terms-and-conditions', '/refund-policy', '/cancellation-policy',
                 '/disclaimer', '/cookie-policy', '/grievance-redressal', '/agent-signup', '/register', '/login', '/forgot-password', '/partners',
                 '/flights/:fmtSlug', '/buses/:fmtSlug', '/hotels/:fmtSlug', '/packages/:slug', '/holidays/:fmtSlug', '/visa/:fmtSlug'}
# Shown to people but not worth a search result: crawled, links followed, not indexed.
NOINDEX_FOLLOW = ['/login', '/register', '/forgot-password']
# Pages the database fills (seo.php asks the API); listed so the fallback has a title.
DB_PAGES = {'/about-us': 'About Us', '/contact-us': 'Contact Us', '/privacy-policy': 'Privacy Policy',
            '/terms-and-conditions': 'Terms & Conditions', '/refund-policy': 'Refund Policy',
            '/cancellation-policy': 'Cancellation Policy', '/disclaimer': 'Disclaimer',
            '/cookie-policy': 'Cookie Policy', '/grievance-redressal': 'Grievance Redressal Policy'}


def brandify(v):
    """Brand and site address as placeholders, so one build serves every partner's site."""
    if isinstance(v, str):
        return v.replace(SITE, '{origin}').replace(D.BRAND, '{brand}')
    if isinstance(v, list):
        return [brandify(x) for x in v]
    if isinstance(v, dict):
        return {k: brandify(x) for k, x in v.items()}
    return v


def all_pages():
    pages = []
    for path, p in D.SERVICE_PAGES.items():
        pages.append(dict(p, path=path, kind=None))
    by = {}
    for p in D.landing_pages():
        by.setdefault(p['kind'], []).append(p)
    for kind, lst in by.items():
        for p in lst:
            p['related'] = [q for q in lst if q is not p][:12]
            pages.append(p)
    for p in pages:
        if p['path'] in ('/flights', '/buses', '/hotels'):
            kind = {'/flights': 'flight', '/buses': 'bus', '/hotels': 'hotel'}[p['path']]
            p['related'] = by.get(kind, [])
    return pages


def nodes(page):
    graph = []
    if page.get('faqs'):
        graph.append({'@type': 'FAQPage', 'mainEntity': [
            {'@type': 'Question', 'name': q, 'acceptedAnswer': {'@type': 'Answer', 'text': a}} for q, a in page['faqs']]})
    if page['path'] == '/partners':
        graph.append({'@type': 'Service', 'name': 'B2B travel portal', 'serviceType': 'B2B travel booking platform',
                      'provider': {'@id': SITE + '/#org'}, 'areaServed': 'Worldwide',
                      'audience': {'@type': 'BusinessAudience', 'audienceType': 'Travel agents, tour operators, corporates and online resellers'},
                      'url': SITE + '/partners'})
    if page['path'] in D.MODULE_OF and page['path'] != '/':
        graph.append({'@type': 'Service', 'name': page['h1'], 'serviceType': page['h1'], 'provider': {'@id': SITE + '/#org'},
                      'areaServed': 'Worldwide', 'url': SITE + page['path'], 'description': page['description']})
    return graph


def crumbs(page):
    c = [['/', 'Home']]
    if page.get('kind') in SECTION:
        c.append(list(SECTION[page['kind']]))
    if page['path'] != '/':
        c.append([page['path'], page['h1']])
    return c if len(c) > 1 else None


def body(page):
    out = [f'<h1>{E(page["h1"])}</h1>']
    out += [f'<p>{E(t)}</p>' for t in page.get('intro', [])]
    if page['path'] == '/partners':
        out.append('<p><a href="/agent-signup">Apply for a B2B account</a> · <a href="/login">Partner log in</a></p>')
    if page.get('faqs'):
        out.append('<section><h2>Frequently asked questions</h2>')
        for q, a in page['faqs']:
            out.append(f'<h3>{E(q)}</h3><p>{E(a)}</p>')
        out.append('</section>')
    rel = page.get('related') or []
    if rel:
        title = 'Hotels by city' if rel[0]['kind'] == 'hotel' else 'Popular routes'
        out.append(f'<section><h2>{title}</h2><ul>' + ''.join(f'<li><a href="{q["path"]}">{E(q["h1"])}</a></li>' for q in rel) + '</ul></section>')
    if page['path'] == '/':
        out.append('<section><h2>Popular flight routes</h2><ul>' + ''.join(
            f'<li><a href="{D.flight_path(o, d)}">{E(D.AIRPORTS[o][0])} to {E(D.AIRPORTS[d][0])} flights</a></li>' for o, d in D.FLIGHT_ROUTES[:12]) + '</ul></section>')
        out.append('<section><h2>Hotels in popular cities</h2><ul>' + ''.join(
            f'<li><a href="{D.hotel_path(c)}">Hotels in {E(c)}</a></li>' for c in D.HOTEL_CITIES[:10]) + '</ul></section>')
    return '\n'.join(out)


def module_of(page):
    return D.MODULE_OF.get(page['path']) or D.KIND_MODULE.get(page.get('kind'))


def shell(index_html):
    """index.html without its own title/description/share tags, with slots for seo.php."""
    h = index_html
    h = re.sub(r'\s*<title>.*?</title>', '', h, flags=re.S)
    h = re.sub(r'\s*<meta\s+name="(description|keywords|robots)"\s+content="[^"]*"\s*/?>', '', h, flags=re.S)
    h = re.sub(r'\s*<meta\s+(property="og:[^"]+"|name="twitter:[^"]+")\s+content="[^"]*"\s*/?>', '', h, flags=re.S)
    h = re.sub(r'\s*<link rel="canonical"[^>]*>', '', h)
    # The inline script that built Organization/WebSite JSON-LD in the browser.
    h = re.sub(r'\s*<script>(?:(?!</script>).)*application/ld\+json(?:(?!</script>).)*</script>', '', h, flags=re.S)
    h = re.sub(r'\s*<!--\s*Site-wide fallback SEO tags.*?-->', '', h, flags=re.S)
    h, n = re.subn(r'(<meta name="viewport"[^>]*>)', r'\1<!--FMT_SEO_HEAD-->', h, count=1)
    assert n == 1, 'viewport meta not found'
    h, n = re.subn(r'<div id="root">\s*</div>', '<div id="root"><!--FMT_SEO_BODY--></div>', h, count=1)
    assert n == 1, 'root div not found'
    for bad in ('<title>', 'name="description"', 'og:title', 'application/ld+json'):
        assert bad not in h, f'shell still has {bad}'
    return h


ASSETS_HTACCESS = """# Hashed bundle files: safe to cache for a year.
<IfModule mod_headers.c>
Header set Cache-Control "public, max-age=31536000, immutable"
</IfModule>
"""

HTACCESS = r"""# FyndMyTrip website (generated by tools/seo/build_seo.py). Merge with any
# host-specific rules (for example forcing https) already on the server.
Options -MultiViews
DirectoryIndex seo.php index.html
<IfModule mod_rewrite.c>
RewriteEngine On
RewriteBase /
# Never serve hidden files (.env, .git), archives, database dumps, logs or
# scripts, even if a deploy leaves one in this folder by mistake.
RewriteRule (^|/)\.(?!well-known/) - [F]
RewriteRule \.(zip|tgz|tar|gz|7z|rar|sql|bak|old|orig|log|sh|env|ini|sha256)$ - [F,NC]
# Per-site robots.txt and sitemap.xml, and the storefront's home page.
RewriteRule ^robots\.txt$ seo.php?fmt_seo=robots [L,QSA]
RewriteRule ^sitemap\.xml$ seo.php?fmt_seo=sitemap [L,QSA]
RewriteRule ^store/?$ seo.php?fmt_seo=store [L,QSA]
RewriteRule ^store/index\.html$ seo.php?fmt_seo=store [L,QSA]
# Page data used by seo.php is not a page.
RewriteRule ^seo/ - [F]
# Every page of the app: seo.php writes its tags, then the app takes over.
RewriteRule ^$ seo.php [L,QSA]
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^ seo.php [L,QSA]
</IfModule>
<IfModule mod_deflate.c>
AddOutputFilterByType DEFLATE text/html text/css application/javascript application/json image/svg+xml text/xml application/xml text/plain
</IfModule>
<IfModule mod_headers.c>
<FilesMatch "\.html$">
Header set Cache-Control "no-cache"
</FilesMatch>
Header always set X-Content-Type-Options "nosniff"
Header always set Referrer-Policy "strict-origin-when-cross-origin"
# Only our own sites may show these pages in a frame (stops click-jacking on
# the portal's admin, wallet and payment pages).
Header always set Content-Security-Policy "frame-ancestors 'self' https://fyndmytrip.com https://*.fyndmytrip.com"
Header always set Permissions-Policy "microphone=(), usb=()"
# Browsers ignore this header on plain http, so it is safe to send always.
Header always set Strict-Transport-Security "max-age=31536000"
</IfModule>
"""


def main():
    index = (ROOT / 'index.html').read_text(encoding='utf-8')
    bundle = sorted((ROOT / 'assets').glob('index-*.js'))
    js = bundle[0].read_text(encoding='utf-8') if bundle else ''
    api = re.search(r'baseURL:`(https://[^`]+)`', js)
    api = api.group(1) if api else SITE.replace('://', '://api-') + '/api'
    routes = sorted(set(re.findall(r'path:`(/[^`$]*)`', js)) | {'/holidays/:fmtSlug', '/visa/:fmtSlug'})
    private = sorted({(r.split(':', 1)[0].rstrip('/') or r) for r in routes if r not in PUBLIC_ROUTES and r != '*'} - {'/'})
    # A private prefix must never hide a public page under it.
    private = [p for p in private if not any(pub == p or pub.startswith(p + '/') for pub in PUBLIC_ROUTES if ':' not in pub)]

    seo_dir = ROOT / 'seo'
    if seo_dir.exists():
        shutil.rmtree(seo_dir)
    seo_dir.mkdir(parents=True)

    pages = {}
    for page in all_pages():
        prio = '1.0' if page['path'] == '/' else '0.9' if page['path'] in D.SERVICE_PAGES else '0.7'
        pages[page['path']] = brandify({
            'module': module_of(page), 'title': page['title'], 'description': page['description'], 'h1': page['h1'],
            'body': body(page), 'jsonld': nodes(page), 'breadcrumbs': crumbs(page), 'priority': prio,
        })
    for path, name in DB_PAGES.items():
        pages.setdefault(path, {'module': None, 'title': f'{name} | {{brand}}', 'description': '', 'h1': name,
                                'body': f'<h1>{E(name)}</h1>', 'jsonld': [], 'breadcrumbs': [['/', 'Home'], [path, name]],
                                'priority': '0.5' if path in ('/about-us', '/contact-us') else '0.3'})
    for path in NOINDEX_FOLLOW:
        pages.pop(path, None)

    cfg = {
        'api': api, 'site': SITE, 'host': SITE.split('//', 1)[1], 'brand': D.BRAND, 'indexable': True,
        'modules': ['flight', 'hotel', 'bus', 'cab', 'holiday', 'insurance', 'visa', 'cruise', 'activity'],
        'built': date.today().isoformat(), 'routes': routes, 'private': private, 'noindex_follow': NOINDEX_FOLLOW,
        'nav': NAV, 'footer': FOOTER, 'pages': pages,
    }
    (seo_dir / 'pages.json').write_text(json.dumps(cfg, ensure_ascii=False, indent=1), encoding='utf-8')
    (seo_dir / 'shell.html').write_text(shell(index), encoding='utf-8')
    shutil.copyfile(HERE / 'seo.php', ROOT / 'seo.php')

    # Fallbacks (seo.php answers these per site).
    today = date.today().isoformat()
    sm = ['<?xml version="1.0" encoding="UTF-8"?>', '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">']
    for path, p in pages.items():
        sm.append(f'  <url><loc>{SITE}{path}</loc><lastmod>{today}</lastmod><priority>{p["priority"]}</priority></url>')
    sm.append('</urlset>')
    (ROOT / 'sitemap.xml').write_text('\n'.join(sm) + '\n', encoding='utf-8')
    robots = ['User-agent: *', 'Allow: /'] + [f'Disallow: {p}' for p in private] + ['Disallow: /*/checkout', 'Disallow: /seo/', '', f'Sitemap: {SITE}/sitemap.xml', '']
    (ROOT / 'robots.txt').write_text('\n'.join(robots), encoding='utf-8')
    (ROOT / '.htaccess').write_text(HTACCESS, encoding='utf-8')
    (ROOT / 'assets' / '.htaccess').write_text(ASSETS_HTACCESS, encoding='utf-8')
    print(f'SEO: {len(pages)} fixed pages, {len(routes)} app routes ({len(private)} private), seo.php + shell, api {api} ({SITE})')


if __name__ == '__main__':
    main()
