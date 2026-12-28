#!/usr/bin/env python3
"""WhatsApp as a paid add-on per tenant (Dec 28, 2026). From Saravanan: "While creating the Tenant we
need a option to choose the WhatsApp, As its a additional services like paid to our tenants so we need
a option to choose and use their numbers to config".

  - Create sub-tenant form: the platform super admin ticks "WhatsApp add-on" and types its monthly price;
    both go to POST /tenants (whatsapp_addon, whatsapp_monthly_fee).
  - Tenants list (FmtTenantTable from tools/tenant-list): a WhatsApp column, On (price, number) or Off,
    which the super admin changes in place (PUT /tenants/{id}/whatsapp-addon).
  - A tenant's Users page and White-label settings page: a WhatsApp add-on card to switch it on or off later
    (super admin), or to see where it stands (the tenant's own admins).

Works on any built portal that already has the tenant-list layer and window.FMTApi, so it can run in
tools/build_portal.sh after tools/tenant-list, or on a server copy of the site:
    python3 tools/whatsapp-addon/patch_whatsapp_addon.py <built frontend dir>
Running it again brings in a newer version of the layer and changes nothing else.
"""
import hashlib
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip whatsapp addon */'

EDITS = [
    # Create sub-tenant: send the add-on with the name, clear it after a tenant is made.
    ('u.mutate({type:e,name:n})', 'u.mutate({type:e,name:n,...fmtWaAddonPayload()})'),
    ('onSuccess:()=>{a(null),r(``),s.invalidateQueries({queryKey:[`tenants`]})}',
     'onSuccess:()=>{a(null),r(``),fmtWaAddonReset(),s.invalidateQueries({queryKey:[`tenants`]})}'),
    # Tenants list: a WhatsApp column after Status.
    ('th(`status`, `Status`, `tl-md`),', 'th(`status`, `Status`, `tl-md`), fmtH(`th`, {className: `tl-wa-h`}, `WhatsApp`),'),
    ('fmtH(`td`, {className: `tl-md`}, fmtH(`span`, {className: `tl-st tl-st-${e.status}`}, e.status)),',
     'fmtH(`td`, {className: `tl-md`}, fmtH(`span`, {className: `tl-st tl-st-${e.status}`}, e.status)), fmtH(`td`, {className: `tl-wa`}, fmtH(FmtWaAddonCell, {tenant: e})),'),
    # A tenant's Users page and White-label settings page: switch it on or off there too (super admin).
    ("share it with the person directly.`})]}),",
     "share it with the person directly.`})]}),(0,U.jsx)(FmtWaAddonCard,{tenantId:t}),"),
    ("`'s own agents, partners, API and B2C customers.`]})]}),(0,U.jsx)(Jp,{message:r}),",
     "`'s own agents, partners, API and B2C customers.`]})]}),(0,U.jsx)(Jp,{message:r}),(0,U.jsx)(FmtWaAddonCard,{tenantId:t}),"),
]
# The checkbox row goes after the Create button, across the whole form, for the super admin only.
FORM_END = '(0,U.jsx)(J,{type:`submit`,disabled:u.isPending,children:u.isPending?`Creating…`:`Create`})'


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    assert 'window.FMTApi=K' in s, 'run tools/data-transfer/patch_data_transfer.py first'
    assert '/* fyndmytrip tenant list */' in s, 'run tools/tenant-list/patch_tenant_list.py first'
    for old, new in EDITS:
        if new in s:
            continue  # applied by an earlier run
        assert s.count(old) == 1, f'anchor found {s.count(old)} times: {old[:60]}'
        s = s.replace(old, new)
    field = FORM_END + ',o?.role===`super_admin`&&(0,U.jsx)(FmtWaAddonField,{})'
    if field not in s:
        assert s.count(FORM_END) == 1, 'create form button'
        s = s.replace(FORM_END, field)
    src = MARK + '\n' + (HERE / 'whatsapp_addon.src.js').read_text(encoding='utf-8') + '\nfunction Use(){'
    assert s.count('function Use(){') == 1
    if MARK in s:
        # A newer version of the layer replaces the one an earlier run put in.
        a = s.index(MARK)
        b = s.index('function Use(){', a) + len('function Use(){')
        s = s[:a] + src + s[b:]
    else:
        s = s.replace('function Use(){', src)

    css = (HERE / 'whatsapp_addon.css').read_text(encoding='utf-8')
    css_name = f'fmt-wa-addon-{hashlib.sha256(css.encode()).hexdigest()[:8]}.css'
    for old in assets.glob('fmt-wa-addon-*.css'):
        old.unlink()
    (assets / css_name).write_text(css, encoding='utf-8')
    (assets / main_name).write_text(s, encoding='utf-8')
    # index.html and the page shell that seo.php serves for app pages both load the stylesheet.
    for page in [html_p, ROOT / 'seo' / 'shell.html']:
        if not page.exists():
            continue
        t = html if page == html_p else page.read_text(encoding='utf-8')
        t = re.sub(r'\s*<link rel="stylesheet" href="/assets/fmt-wa-addon-[0-9a-f]+\.css">', '', t)
        t = t.replace('</head>', f'    <link rel="stylesheet" href="/assets/{css_name}">\n  </head>', 1)
        page.write_text(t, encoding='utf-8')
    print(f'whatsapp add-on patch applied: {css_name}')


if __name__ == '__main__':
    main()
