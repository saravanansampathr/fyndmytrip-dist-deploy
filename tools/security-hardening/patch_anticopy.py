#!/usr/bin/env python3
"""Copy and clone deterrents for a FyndMyTrip website folder (portal + /store/).

Usage: python3 patch_anticopy.py <site folder>

Safe to run again: every change is checked first. It does not touch the app
bundle, so it works on any build already on a server.

1. fmt-guard.js on every page (index.html, seo/shell.html, store/index.html):
   pictures can't be dragged off or right-click saved; the console shows a
   copyright and anti-scam notice. Text stays selectable for travellers.
2. .htaccess:
   - AI training crawlers and scraping tools get 403 (AI search agents may read it);
   - source maps (*.map) are never served;
   - X-Robots-Tag noai/noimageai and the W3C TDM reservation header
     (text and data mining not allowed) on every response.
3. /.well-known/tdmrep.json: the same TDM reservation in machine-readable form.
"""
import hashlib
import json
import re
import sys
from pathlib import Path

if len(sys.argv) != 2:
    sys.exit(__doc__)
site = Path(sys.argv[1])
changed = []

# AI training crawlers and data collectors, plus common scraping tools.
# Not on this list (Dec 25, the owner chose to allow AI search): search engines
# (Googlebot, Bingbot), AI search and answer agents (OAI-SearchBot,
# ChatGPT-User, Claude-SearchBot, Claude-User, PerplexityBot, Perplexity-User,
# DuckAssistBot, MistralAI-User, YouBot, meta-externalfetcher), and link
# previews (WhatsApp, Facebook, X, LinkedIn).
AI_AGENTS = [
    'GPTBot', 'ClaudeBot', 'Claude-Web',
    'anthropic-ai', 'CCBot', 'Bytespider', 'Amazonbot', 'meta-externalagent',
    'FacebookBot', 'Diffbot', 'cohere-ai', 'cohere-training-data-crawler',
    'AI2Bot', 'Ai2Bot-Dolma', 'ImagesiftBot', 'Timpibot', 'omgili',
    'PanguBot', 'Kangaroo Bot', 'Webzio-Extended', 'img2dataset', 'Novellum', 'GoogleOther',
]
SCRAPERS = ['python-requests', 'python-urllib', 'aiohttp', 'Scrapy', 'HeadlessChrome', 'PhantomJS', 'Go-http-client',
            'node-fetch', 'HTTrack', 'SiteSucker', 'WebCopier', 'Offline Explorer', 'WebZIP', 'Teleport Pro']

# 1. fmt-guard.js on every page
guard = site / 'fmt-guard.js'
if guard.exists():
    v = hashlib.sha256(guard.read_bytes()).hexdigest()[:8]
    tag = f'<script src="/fmt-guard.js?v={v}" defer></script>'
    for rel in ['index.html', 'seo/shell.html', 'store/index.html']:
        p = site / rel
        if not p.exists():
            continue
        s = p.read_text(encoding='utf-8')
        if 'fmt-guard.js' in s:
            n = re.sub(r'<script src="/fmt-guard\.js(\?v=[0-9a-f]+)?" defer></script>', tag, s)
        else:
            n = s.replace('</body>', tag + '\n</body>', 1) if '</body>' in s else s + '\n' + tag + '\n'
        if n != s:
            p.write_text(n, encoding='utf-8')
            changed.append(rel)

# 2. .htaccess
ht = site / '.htaccess'
if ht.exists():
    h = ht.read_text(encoding='utf-8')
    before = h
    ua = '|'.join(a.replace('.', '\\.').replace(' ', '\\s') for a in AI_AGENTS + SCRAPERS)
    rw = ('# BEGIN fmt-anticopy (patch_anticopy.py)\n'
          '# AI training crawlers and scraping tools may not copy this site; robots.txt says the same. AI search may read it.\n'
          f'RewriteCond %{{HTTP_USER_AGENT}} ({ua}) [NC]\n'
          'RewriteRule ^(?!robots\\.txt$) - [F]\n'
          '# Source maps are never served.\n'
          'RewriteRule \\.map$ - [F,NC]\n'
          '# END fmt-anticopy\n')
    if '# BEGIN fmt-anticopy' in h:
        h = re.sub(r'# BEGIN fmt-anticopy \(patch_anticopy\.py\)\n.*?# END fmt-anticopy\n', lambda m: rw, h, count=1, flags=re.S)
    elif re.search(r'^RewriteBase /\s*$', h, re.M):
        h = re.sub(r'^(RewriteBase /\s*\n)', lambda m: m.group(1) + rw, h, count=1, flags=re.M)
    hd = ('# BEGIN fmt-anticopy-headers (patch_anticopy.py)\n'
          '<IfModule mod_headers.c>\n'
          '# No AI training on text or pictures; text and data mining reserved (W3C TDMRep).\n'
          'Header always set X-Robots-Tag "noai, noimageai"\n'
          'Header always set tdm-reservation "1"\n'
          '</IfModule>\n'
          '# END fmt-anticopy-headers\n')
    if '# BEGIN fmt-anticopy-headers' in h:
        h = re.sub(r'# BEGIN fmt-anticopy-headers \(patch_anticopy\.py\)\n.*?# END fmt-anticopy-headers\n', lambda m: hd, h, count=1, flags=re.S)
    else:
        h = h.rstrip('\n') + '\n' + hd
    if h != before:
        ht.write_text(h, encoding='utf-8')
        changed.append('.htaccess')

# 3. TDM reservation file
wk = site / '.well-known'
tdm = wk / 'tdmrep.json'
body = json.dumps([{'location': '/', 'tdm-reservation': 1}], indent=2) + '\n'
if not tdm.exists() or tdm.read_text(encoding='utf-8') != body:
    wk.mkdir(exist_ok=True)
    tdm.write_text(body, encoding='utf-8')
    changed.append('.well-known/tdmrep.json')

print('anti-copy layer:', ', '.join(changed) or 'already applied')
