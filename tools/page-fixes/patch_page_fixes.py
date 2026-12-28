#!/usr/bin/env python3
"""Page fixes found in the page-by-page audit (Dec 2026):

1. Delete buttons that removed a record on one click now ask first
   (markup, commission, cashback, cancellation, payment routes, supplier and
   gateway settings, holiday and visa products, report schedules).
2. The "Boost your brand" marketing kit button is for agents and partners,
   not customers.
3. Amounts shown as raw numbers ("₹500000.00") read "₹5,00,000.00".
4. Wallet "Top up (demo)": the instant top-up only works on test servers. Where the
   server says it is off (wallet.instant_topup false), agents get "Add money by bank
   transfer or UPI" (the Offline payments request) and travellers a line saying refunds
   and cashback land here; the header wallet panel does the same.
5. Offline payments: only FyndMyTrip staff approve or reject (the API refuses anyone
   else), so agents and partner admins see the "tell us about a payment" wording and no
   Approve / Reject column.
6. Tenant users page: the role picker only listed the roles staff can give on that tenant, so a
   login with any other role (customers on the master tenant) showed as the first choice,
   "Super Admin". The login's own role is now always one of the choices (Dec 23 2026).

Runs in tools/build_portal.sh just before the list kit:
    python3 tools/page-fixes/patch_page_fixes.py <built frontend dir>
Every anchor is counted, so a changed bundle fails loudly.
"""
import hashlib
import re
import sys
from pathlib import Path

ROOT = Path(sys.argv[1])
MARK = '/* fyndmytrip page fixes */'

FMT = (MARK + 'function fmtRs(v){if(v==null||v===``)return v??``;let n=Number(v);'
       'return Number.isNaN(n)?String(v):n.toLocaleString(`en-IN`,{minimumFractionDigits:2,maximumFractionDigits:2})}')


# Add money when the server has no instant top-up: agents send an offline payment
# (bank transfer / UPI, checked by staff); travellers only receive refunds and cashback here.
WALLET_ADD = ('function FmtWalletAddOffline({role:role,small:small,onGo:onGo}){'
              'if(role===`customer`)return(0,U.jsx)(`p`,{className:`text-sm text-slate-600`,"data-testid":`wallet-add-info`,children:`Refunds and cashback are added to this wallet. You can use the balance when you pay for a booking.`});'
              'return(0,U.jsxs)(`div`,{className:small?`space-y-2`:`space-y-3`,"data-testid":`wallet-add-offline`,children:['
              '(0,U.jsx)(`p`,{className:`text-sm text-slate-600`,children:`Pay by bank transfer or UPI and send us the reference. We add the money to your wallet once our team checks it.`}),'
              '(0,U.jsx)(Mn,{to:`/offline-payments`,onClick:onGo,className:`inline-flex w-full items-center justify-center rounded-md bg-brand-teal px-4 py-2 text-sm font-semibold text-white hover:bg-brand-teal-dark`,"data-testid":`wallet-add-offline-go`,children:`Add money by bank transfer or UPI`})]})}')


def sub_once(s, old, new, label=None):
    n = s.count(old)
    assert n == 1, f'{label or old[:80]!r}: expected 1, found {n}'
    return s.replace(old, new)


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')
    if MARK in s:
        print('page fixes already applied')
        return

    # 1. Ask before deleting.
    s, n = re.subn(r'onClick:\(\)=>([A-Za-z_$][\w$]*)\.mutate\(e\.id\),children:`Delete`',
                   r'onClick:()=>{window.confirm(`Delete this record? This cannot be undone.`)&&\1.mutate(e.id)},children:`Delete`', s)
    assert n >= 7, f'delete buttons: expected at least 7, found {n}'
    s = sub_once(s, 'async function B(t){R(t.id),ne(null);try{await zoe(t.id)',
                 'async function B(t){if(!window.confirm(`Remove this report schedule?`))return;R(t.id),ne(null);try{await zoe(t.id)',
                 'report schedule remove')

    # 2. Marketing kit button: not for customers.
    s = sub_once(s, 'function em(){return(0,U.jsxs)(Nn,{to:`/marketing-kit`',
                 FMT + 'function em(){let fmtR=Xs(e=>e.auth.user)?.role;if(fmtR===`customer`)return null;return(0,U.jsxs)(Nn,{to:`/marketing-kit`',
                 'marketing kit button')

    # 3. Raw amounts -> Indian grouping, 2 decimals.
    s, a = re.subn(r'`₹`,([A-Za-z_$][\w$]*(?:\??\.[A-Za-z_$][\w$]*)+)\]', r'`₹`,fmtRs(\1)]', s)
    s, b = re.subn(r'₹\$\{([A-Za-z_$][\w$]*(?:\??\.[A-Za-z_$][\w$]*)+(?:\?\?`[\d.]*`)?)\}', r'₹${fmtRs(\1)}', s)
    assert a >= 15 and b >= 8, f'amounts: {a} jsx, {b} template'

    # 4. Wallet add money: instant top-up only where the server allows it.
    s = sub_once(s, 'function t5(){', WALLET_ADD + 'function t5(){', 'wallet page')
    s = sub_once(s, '(0,U.jsx)(`h2`,{className:`mb-3 text-sm font-semibold text-slate-700`,children:`Top up (demo)`}),(0,U.jsxs)(`form`,{onSubmit:f,',
                 '(0,U.jsx)(`h2`,{className:`mb-3 text-sm font-semibold text-slate-700`,children:`Add money`}),s.data&&s.data.instant_topup===!1?(0,U.jsx)(FmtWalletAddOffline,{role:a?.role}):(0,U.jsxs)(`form`,{onSubmit:f,',
                 'wallet add money')
    s = sub_once(s, "className:`w-full`,children:d.isPending?`Processing…`:`Top up`})", "className:`w-full`,children:d.isPending?`Processing…`:`Add money`})", 'wallet add button')
    s = sub_once(s, '(0,U.jsxs)(`form`,{onSubmit:u,className:`space-y-2`,children:[(0,U.jsxs)(`div`,{className:`flex items-end gap-2`,children:[(0,U.jsx)(`div`,{className:`flex-1`,children:(0,U.jsx)(Y,{id:`header-topup-amount`',
                 'd&&d.instant_topup===!1?(0,U.jsx)(FmtWalletAddOffline,{small:!0,onGo:()=>t(!1)}):(0,U.jsxs)(`form`,{onSubmit:u,className:`space-y-2`,children:[(0,U.jsxs)(`div`,{className:`flex items-end gap-2`,children:[(0,U.jsx)(`div`,{className:`flex-1`,children:(0,U.jsx)(Y,{id:`header-topup-amount`',
                 'header wallet add money')

    # 5. Offline payments: reviewers are platform staff only, as in the API.
    s = sub_once(s, 'function Zoe(){let e=Xs(e=>e.auth.user),t=e?.role===`super_admin`||e?.role===`staff`||e?.role===`partner_admin`||e?.role===`agent`,',
                 'function Zoe(){let e=Xs(e=>e.auth.user),t=e?.role===`super_admin`||e?.role===`staff`,', 'offline payment reviewers')

    # 6. Users page role picker: always include the login's own role.
    s = sub_once(s, "value:e.role,onChange:t=>S.mutate({user:e,newRole:t.target.value}),className:`rounded-md border border-slate-300 px-2 py-1 text-xs shadow-sm focus:border-brand-teal focus:outline-none focus:ring-1 focus:ring-brand-teal`,children:l.map(e=>(0,U.jsx)(`option`,{value:e,children:f5[e]??e},e))",
                 "value:e.role,onChange:t=>S.mutate({user:e,newRole:t.target.value}),className:`rounded-md border border-slate-300 px-2 py-1 text-xs shadow-sm focus:border-brand-teal focus:outline-none focus:ring-1 focus:ring-brand-teal`,children:(l.includes(e.role)?l:[e.role,...l]).map(e=>(0,U.jsx)(`option`,{value:e,children:f5[e]??e},e))",
                 'users page role picker')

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
    print(f'page fixes applied: {new_main} ({n} delete confirms, {a + b} amounts)')


if __name__ == '__main__':
    main()
