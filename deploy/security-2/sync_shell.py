#!/usr/bin/env python3
"""Makes seo/shell.html load the same portal bundle and Money approvals
script as index.html. The site's .htaccess sends every page through seo.php,
which builds the page from seo/shell.html, so both must match.
Usage: python3 sync_shell.py <site dir>   (safe to run twice)"""
import pathlib
import re
import sys

site = pathlib.Path(sys.argv[1])
index = (site / 'index.html').read_text(encoding='utf-8')
shell_p = site / 'seo' / 'shell.html'
shell = shell_p.read_text(encoding='utf-8')

main = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', index).group(1)
tag = re.search(r'<script src="/fmt-money-approvals\.js\?v=[0-9a-f]+" defer></script>', index).group(0)
old = re.search(r'<script type="module" crossorigin src="/assets/(index-[A-Za-z0-9_-]+\.js)"></script>', shell)
assert old, 'portal bundle tag not found in seo/shell.html'
shell = shell.replace(old.group(1), main)
shell = re.sub(r'\s*<script src="/fmt-money-approvals\.js\?v=[0-9a-f]+" defer></script>', '', shell)
shell = shell.replace(old.group(0).replace(old.group(1), main), tag + '\n    ' + old.group(0).replace(old.group(1), main), 1)
assert shell.count('fmt-money-approvals.js') == 1 and main in shell
shell_p.write_text(shell, encoding='utf-8')
print('seo/shell.html now loads', main, 'and the Money approvals script (was', old.group(1) + ')')
