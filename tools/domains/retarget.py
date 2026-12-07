#!/usr/bin/env python3
"""Point a built website/portal (and the storefront) at another domain.

The compiled portal has its API address and its public site address baked
in (the API base in the main bundle; canonical links, sitemap and robots.txt
in the pre-rendered pages). This rewrites them in place for one deployment,
so the same build can go to the demo or to the live site:

  python3 tools/domains/retarget.py --profile live  out/portal [--storefront out/store]
  python3 tools/domains/retarget.py --profile demo  out/portal [--storefront out/store]
  python3 tools/domains/retarget.py --site https://x.example --api https://api.x.example/api out/portal

Profiles (docs/deploy/DOMAINS.md):
  live: https://fyndmytrip.com        + https://api.fyndmytrip.com/api
  demo: https://demo.fyndmytrip.com   + https://api-demo.fyndmytrip.com/api

Email addresses @fyndmytrip.in always become @fyndmytrip.com (the company's
mail is on fyndmytrip.com). When the target is not on fyndmytrip.in, the
run fails if any "fyndmytrip.in" is left anywhere in the output, so nothing
shipped can depend on that domain.

Runs on Python 3.6+ (the cPanel server has 3.6).

Note: browsers cache the bundle file forever by its name, so only retarget a
build for a host that has never served a differently-targeted copy of it, or
rebuild with tools/build_portal.sh (a new bundle name).
"""
import argparse
import re
import sys
from pathlib import Path

PROFILES = {
    'live': ('https://fyndmytrip.com', 'https://api.fyndmytrip.com/api'),
    'demo': ('https://demo.fyndmytrip.com', 'https://api-demo.fyndmytrip.com/api'),
}
TEXT = {'.js', '.mjs', '.html', '.htm', '.xml', '.txt', '.json', '.css', '.webmanifest', '.htaccess', ''}
URL_RE = re.compile(r'^https://[a-z0-9.-]+(:\d+)?$')


def text_files(root):
    for p in sorted(root.rglob('*')):
        if p.is_file() and (p.suffix.lower() in TEXT or p.name == '.htaccess'):
            yield p


def current_apis(portal):
    """Every API base baked into the bundle (a build can hold more than one client)."""
    found = []
    for js in sorted((portal / 'assets').glob('index-*.js')):
        for m in re.finditer(r'baseURL:`(https://[^`]+?)`', js.read_text(encoding='utf-8', errors='replace')):
            if m.group(1) not in found:
                found.append(m.group(1))
    return found


def current_sites(portal):
    """The site from robots.txt and from the sitemap (they can disagree after a merge)."""
    found = []
    robots = portal / 'robots.txt'
    if robots.exists():
        m = re.search(r'^Sitemap:\s*(https://[^/\s]+)/sitemap\.xml', robots.read_text(encoding='utf-8'), re.M)
        if m:
            found.append(m.group(1))
    sitemap = portal / 'sitemap.xml'
    if sitemap.exists():
        for m in re.finditer(r'<loc>(https://[^/<\s]+)', sitemap.read_text(encoding='utf-8', errors='replace')):
            if m.group(1) not in found:
                found.append(m.group(1))
    return found


def host_of(url):
    return url.split('//', 1)[1].split('/', 1)[0]


def rewrite(path, hosts):
    """Swaps whole host names only (not "api.x" inside "x", not "@x" emails)."""
    raw = path.read_text(encoding='utf-8', errors='surrogateescape')
    new, n = raw, 0
    for old, repl in hosts:
        if old and old != repl:
            # Addresses (https://host…) always; a bare host name only when it
            # is on fyndmytrip.in (comments), so labels like the "fyndmytrip.com"
            # brand-domain fallback in the bundle are never touched.
            pre = r'(?<=https://)' if not old.endswith('fyndmytrip.in') else r'(?<![A-Za-z0-9.@-])'
            new, k = re.subn(pre + re.escape(old) + r'(?![A-Za-z0-9-]|\.[A-Za-z0-9])', repl, new)
            n += k
    new, k = re.subn(r'([A-Za-z0-9._%+-]+)@fyndmytrip\.in\b', r'\1@fyndmytrip.com', new)
    n += k
    if new != raw:
        path.write_text(new, encoding='utf-8', errors='surrogateescape')
    return n


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('portal', type=Path, help='built portal/website folder (has assets/index-*.js)')
    ap.add_argument('--storefront', type=Path, help='storefront folder (has config.js)')
    ap.add_argument('--profile', choices=sorted(PROFILES))
    ap.add_argument('--site', help='public site URL, e.g. https://fyndmytrip.com')
    ap.add_argument('--api', help='API base, e.g. https://api.fyndmytrip.com/api')
    a = ap.parse_args()

    site, api = PROFILES[a.profile] if a.profile else (None, None)
    site = (a.site or site or '').rstrip('/')
    api = (a.api or api or '').rstrip('/')
    if not site or not api:
        ap.error('give --profile, or both --site and --api')
    if not URL_RE.match(site) or not URL_RE.match(api[:-4] if api.endswith('/api') else api) or not api.endswith('/api'):
        ap.error('--site must be https://host and --api must be https://host/api')

    old_apis, old_sites = current_apis(a.portal), current_sites(a.portal)
    if not old_apis:
        print(f'error: no API base found in {a.portal}/assets/index-*.js', file=sys.stderr)
        return 1
    old_api = ', '.join(old_apis)
    old_site = ', '.join(old_sites) or None
    # API hosts first: the old demo API host contains the old site host.
    pairs = []
    for u in old_apis:
        if host_of(u) != host_of(api) and (host_of(u), host_of(api)) not in pairs:
            pairs.append((host_of(u), host_of(api)))
    for u in old_sites:
        if host_of(u) != host_of(site) and (host_of(u), host_of(site)) not in pairs:
            pairs.append((host_of(u), host_of(site)))
    # The original import's index.html names demo.fyndmytrip.in in a comment;
    # a build whose sitemap is already on the target site would leave it.
    if not host_of(site).endswith('fyndmytrip.in') and not any(o == 'demo.fyndmytrip.in' for o, _ in pairs):
        pairs.append(('demo.fyndmytrip.in', host_of(site)))

    # The original build's comments name the old demo host in plain text
    # ("demo.fyndmytrip.in today"); move it even when the site URL already
    # points elsewhere (build_seo.py ran with the .com site).
    if host_of(site) != 'demo.fyndmytrip.in' and ('demo.fyndmytrip.in', host_of(site)) not in pairs:
        pairs.append(('demo.fyndmytrip.in', host_of(site)))

    total = 0
    for p in text_files(a.portal):
        total += rewrite(p, pairs)
    print(f'portal: API {old_api} -> {api}; site {old_site} -> {site}; {total} replacement(s)')

    if a.storefront:
        cfg = a.storefront / 'config.js'
        s = cfg.read_text(encoding='utf-8')
        s2, k = re.subn(r"apiBase:\s*'[^']*'", f"apiBase: '{api}'", s)
        if k != 1:
            print(f'error: apiBase not found once in {cfg}', file=sys.stderr)
            return 1
        cfg.write_text(s2, encoding='utf-8')
        n = sum(rewrite(p, pairs[:1]) for p in text_files(a.storefront))
        print(f'storefront: apiBase -> {api}; {n} other replacement(s)')

    if not host_of(site).endswith('fyndmytrip.in') and not host_of(api).endswith('fyndmytrip.in'):
        left = []
        for root in [a.portal] + ([a.storefront] if a.storefront else []):
            for p in text_files(root):
                if 'fyndmytrip.in' in p.read_text(encoding='utf-8', errors='replace'):
                    left.append(str(p))
        if left:
            print('error: fyndmytrip.in is still in:\n  ' + '\n  '.join(left), file=sys.stderr)
            return 1
        print('check: no fyndmytrip.in left')
    return 0


if __name__ == '__main__':
    sys.exit(main())
