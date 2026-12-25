#!/usr/bin/env python3
"""Web security layer for the built website/portal (security pass 2, Dec 2026).

    python3 tools/security-hardening/patch_web_security.py <built frontend dir>

Runs in tools/build_portal.sh after the SEO and domain steps (it reads the API
address from seo/pages.json). Safe to run twice. It:

1. Sign-in / sign-up "?redirect=": only a path on this site ("/trips"), never
   "//evil.com" or "/\\evil.com" (both used to pass the old startsWith('/')).
2. Payment windows only open the API's own hosted-payment page or Stripe
   Checkout (never another address an answer might carry).
3. .htaccess: no folder listings, no PHP other than seo.php, frames from this
   site only, no plugins, no <base> tricks, a fuller Permissions-Policy, and a
   full Content-Security-Policy in report-only mode: browsers report what it
   would block to the API (/api/security/csp-report) without blocking, so the
   list can be checked before it is switched to enforce.
"""
import json
import re
import sys
from pathlib import Path

out = Path(sys.argv[1])
changed = []

# 1 + 2: the main bundle.
for js in sorted((out / 'assets').glob('index-*.js')):
    s = js.read_text(encoding='utf-8')
    before = s
    s = re.sub(r'([A-Za-z_$][\w$]*)&&\1\.startsWith\(`/`\)\?\1:',
               lambda m: f'({m.group(1)}&&/^\\/(?![\\/\\\\])/.test({m.group(1)}))?{m.group(1)}:', s)
    guard = ('if(!/^https:\\/\\/(checkout\\.stripe\\.com|([a-z0-9-]+\\.)*fyndmytrip\\.com)\\//.test(String(c.checkout_url)))'
             'throw Error(`This payment page address is not allowed. Please try again.`);')
    s = s.replace('let w=window.open(c.checkout_url,', guard + 'let w=window.open(c.checkout_url,')
    s = s.replace(guard + guard, guard)
    if s != before:
        js.write_text(s, encoding='utf-8')
        changed.append(js.name)

# 3: .htaccess
pages = out / 'seo' / 'pages.json'
api = 'https://api.fyndmytrip.com/api'
if pages.exists():
    try:
        api = json.loads(pages.read_text(encoding='utf-8')).get('api') or api
    except ValueError:
        pass
api_origin = re.match(r'https?://[^/]+', api).group(0)

ht = out / '.htaccess'
if ht.exists():
    h = ht.read_text(encoding='utf-8')
    before = h
    if not re.search(r'^Options .*-Indexes', h, re.M):
        h = re.sub(r'^Options -MultiViews$', 'Options -MultiViews -Indexes', h, count=1, flags=re.M)
    php_rule = ('# No PHP file runs here except seo.php (a stray upload or helper script stays dead).\n'
                'RewriteRule ^(?!seo\\.php$).*\\.(php\\d?|phtml|phar|py|pl|cgi)$ - [F,NC]\n')
    if 'No PHP file runs here' not in h:
        h = h.replace('# Per-site robots.txt', php_rule + '# Per-site robots.txt', 1)
    csp = ("frame-ancestors 'self'; object-src 'none'; base-uri 'self'")
    h = re.sub(r'Header always set Content-Security-Policy "[^"]*"', f'Header always set Content-Security-Policy "{csp}"', h)
    h = h.replace('# Only our own sites may show these pages in a frame (stops click-jacking on\n# the portal\'s admin, wallet and payment pages).',
                  '# Only this site may show these pages in a frame (stops click-jacking on the\n# portal\'s admin, wallet and payment pages); no plugins; no <base> tricks.')
    report = ("default-src 'self'; "
              "script-src 'self' 'unsafe-inline' https://checkout.razorpay.com https://js.stripe.com https://challenges.cloudflare.com "
              "https://www.google.com https://www.gstatic.com https://js.hcaptcha.com https://www.googletagmanager.com https://connect.facebook.net; "
              f"connect-src 'self' {api_origin} https://*.razorpay.com https://api.stripe.com https://www.google-analytics.com "
              "https://*.google-analytics.com https://www.googletagmanager.com https://www.facebook.com; "
              "img-src 'self' data: blob: https:; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; "
              "font-src 'self' data: https://fonts.gstatic.com; "
              "frame-src 'self' https://*.razorpay.com https://js.stripe.com https://*.stripe.com https://challenges.cloudflare.com "
              "https://www.google.com https://*.hcaptcha.com https://www.youtube.com https://www.youtube-nocookie.com https://player.vimeo.com; "
              f"worker-src 'self' blob:; form-action 'self' https:; report-uri {api_origin}/api/security/csp-report")
    line = f'Header always set Content-Security-Policy-Report-Only "{report}"'
    if 'Content-Security-Policy-Report-Only' in h:
        h = re.sub(r'Header always set Content-Security-Policy-Report-Only "[^"]*"', line, h)
    else:
        h = h.replace('Header always set Permissions-Policy', '# Full policy, report-only for now: browsers report what it would block.\n' + line + '\nHeader always set Permissions-Policy', 1)
    h = re.sub(r'^Header always set Permissions-Policy .*$',
               lambda m: 'Header always set Permissions-Policy "microphone=(self), usb=(), geolocation=(self), camera=(self), payment=(self \\"https://checkout.razorpay.com\\" \\"https://js.stripe.com\\")"', h, flags=re.M)
    if 'Cross-Origin-Opener-Policy' not in h:
        h = re.sub(r'^Header always set Permissions-Policy .*$', lambda m: m.group(0) + '\n# Pages we open (payment windows) keep a link back; other sites cannot reach this window.\nHeader always set Cross-Origin-Opener-Policy "same-origin-allow-popups"', h, count=1, flags=re.M)
    if h != before:
        ht.write_text(h, encoding='utf-8')
        changed.append('.htaccess')

print('web security layer:', ', '.join(changed) or 'already applied')
