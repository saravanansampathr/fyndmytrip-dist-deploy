#!/usr/bin/env python3
"""Give the logo files a version in every address the portal uses, so a
browser that cached an older logo (the server sends logo.png with a 7-day
cache) fetches the new one at once:
    python3 tools/brand/version_logo.py <built frontend dir>
/logo.png -> /logo.png?v=<first 8 hex of the file's sha256>, same for
/logo-light.png. Only quoted paths inside the built .js/.css/.html are
changed; full https:// addresses (SEO og:image, emails) are left alone.
Run it after every layer that adds a logo reference (last UI step).
"""
import hashlib
import re
import sys
from pathlib import Path

out = Path(sys.argv[1])
names = ('logo.png', 'logo-light.png')
ver = {n: hashlib.sha256((out / n).read_bytes()).hexdigest()[:8] for n in names}
pat = re.compile(r'(?<=[`\'"(])/(logo(?:-light)?\.png)(?:\?v=[0-9a-f]{8})?(?=[`\'")])')
changed = 0
for f in list(out.glob('*.html')) + list(out.glob('*.js')) + list(out.glob('assets/*.js')) + list(out.glob('assets/*.css')):
    s = f.read_text(encoding='utf-8')
    t = pat.sub(lambda m: '/%s?v=%s' % (m.group(1), ver[m.group(1)]), s)
    if t != s:
        f.write_text(t, encoding='utf-8')
        changed += 1
print('logo versions: %s in %d files' % (', '.join('%s?v=%s' % kv for kv in ver.items()), changed))
