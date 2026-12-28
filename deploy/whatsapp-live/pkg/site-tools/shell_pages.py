#!/usr/bin/env python3
"""After patch_whatsapp_inbox.py: the same fmt-whatsapp.js tag in seo/shell.html
(app pages are served from it) and /whatsapp as a private route in seo/pages.json.
Run again: says ALREADY.   python3 shell_pages.py <site dir>"""
import json, re, sys
from pathlib import Path
site = Path(sys.argv[1])
tag = re.search(r'<script src="/fmt-whatsapp\.js\?v=[0-9a-f]+" defer></script>', (site / 'index.html').read_text(encoding='utf-8')).group(0)
shell_p = site / 'seo' / 'shell.html'
shell = shell_p.read_text(encoding='utf-8')
if 'fmt-whatsapp.js' in shell:
    print('shell ALREADY')
else:
    m = re.search(r'\n(\s*)<script src="/fmt-money-approvals\.js\?v=[0-9a-f]+" defer></script>', shell)
    assert m, 'money-approvals tag not found in seo/shell.html'
    shell = shell[:m.end()] + '\n' + m.group(1) + tag + shell[m.end():]
    shell_p.write_text(shell, encoding='utf-8')
    print('shell EDITED')
pages_p = site / 'seo' / 'pages.json'
pages = json.loads(pages_p.read_text(encoding='utf-8'))
changed = False
for key in ('routes', 'private'):
    if '/whatsapp' not in pages.get(key, []):
        pages[key] = sorted(pages.get(key, []) + ['/whatsapp'])
        changed = True
if changed:
    pages_p.write_text(json.dumps(pages, indent=1, ensure_ascii=False) + '\n', encoding='utf-8')
print('pages', 'EDITED' if changed else 'ALREADY')
