#!/usr/bin/env python3
"""Loyalty points for the compiled portal (frontend/).

Run by tools/build_portal.sh after mobile-apps. Adds loyalty.src.js (points
box at checkout, programme editor, admin overview, customer points card,
partner page); puts the points box above "How would you like to pay?" on the
review step of flight, bus, hotel, cab, insurance, cruise and activity
bookings; adds /loyalty-programme for white-label partner admins.
Usage: python3 tools/loyalty/patch_loyalty.py <frontend_dir>
"""
import hashlib
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = pathlib.Path(sys.argv[1])
TOTAL = "(0,U.jsxs)(`div`,{className:`flex items-center justify-between border-t border-slate-200 pt-1 font-semibold`,children:[(0,U.jsx)(`span`,{className:`text-slate-600`,children:`Total payable`})"
PAY = "(0,U.jsxs)(`div`,{className:`border-t border-slate-100 pt-4`,children:[(0,U.jsx)(`h3`,{className:`mb-2 text-sm font-semibold text-brand-navy`,children:`How would you like to pay?`})"


def sub_once(s, old, new):
    assert s.count(old) == 1, old[:80]
    return s.replace(old, new, 1)


def add_points_box(s):
    """Each review step: `<step>===`review`&&<booking>&&`; the setter is the booking's useState pair."""
    out, pos, n = [], 0, 0
    for m in re.finditer(r'(\w+)===`review`&&(\w+)&&', s):
        if m.start() < pos:
            continue
        bk = m.group(2)
        back = s[max(0, m.start() - 40000):m.start()]
        st = list(re.finditer(r'\[%s,(\w+)\]=\(0,x\.useState\)\(null\)' % re.escape(bk), back))
        assert st, f'no booking state for {m.group(0)}'
        setter = st[-1].group(1)
        i = s.find(PAY, m.end())
        assert 0 < i < m.end() + 12000, f'no pay block after {m.group(0)}'
        out.append(s[pos:i])
        out.append(f'(0,U.jsx)(FmtPointsBox,{{booking:{bk},onBooking:{setter}}}),')
        pos = i
        n += 1
        # Wallet / gateway split above the pay button: a "Points used" line before its total
        # (flight has its total in the side panel instead, patched in main()).
        t = s.find(TOTAL, i)
        if 0 < t < i + 4000:
            out.append(s[pos:t])
            out.append(f'fmtLyRow({bk}),')
            pos = t
    out.append(s[pos:])
    assert n == 7, f'expected 7 review steps, found {n}'
    return ''.join(out)


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')

    s = add_points_box(s)
    assert s.count('fmtLyRow(') == 6, s.count('fmtLyRow(')
    # Flight side panel and the booking details panel: a "Points used" line under the coupon.
    s = sub_once(s, "o>0&&(0,U.jsx)(S7,{label:`Coupon (${n?.coupon_code})`,value:-o,tone:`green`})",
                 "o>0&&(0,U.jsx)(S7,{label:`Coupon (${n?.coupon_code})`,value:-o,tone:`green`}),n&&parseFloat(n.loyalty_discount)>0&&(0,U.jsx)(S7,{label:`Points used (${Number(n.loyalty_points_used).toLocaleString(`en-IN`)})`,value:-parseFloat(n.loyalty_discount),tone:`green`})")
    s = sub_once(s, "parseFloat(e.discount_amount)>0&&(0,U.jsx)(P9,{label:`Discount${e.coupon_code?` (${e.coupon_code})`:``}`,value:`-${j9(e.discount_amount,e.currency)}`}),",
                 "parseFloat(e.discount_amount)>0&&(0,U.jsx)(P9,{label:`Discount${e.coupon_code?` (${e.coupon_code})`:``}`,value:`-${j9(e.discount_amount,e.currency)}`}),parseFloat(e.loyalty_discount)>0&&(0,U.jsx)(P9,{label:`Points used (${Number(e.loyalty_points_used).toLocaleString(`en-IN`)})`,value:`-${j9(e.loyalty_discount,e.currency)}`}),")
    s = sub_once(s, 'function Use(){', (HERE / 'loyalty.src.js').read_text(encoding='utf-8').strip() + '\nfunction Use(){')
    s = sub_once(s, "(0,U.jsx)(H,{path:`/reviews-moderation`,element:(0,U.jsx)(FmtReviewsAdminPage,{})})",
                 "(0,U.jsx)(H,{path:`/reviews-moderation`,element:(0,U.jsx)(FmtReviewsAdminPage,{})}),(0,U.jsx)(H,{path:`/loyalty-programme`,element:(0,U.jsx)(FmtLyPartnerPage,{})})")
    s = sub_once(s, "{to:`/reviews-moderation`,label:`Reviews`,icon:`★`,roles:[`super_admin`,`staff`,`partner_admin`]}",
                 "{to:`/reviews-moderation`,label:`Reviews`,icon:`★`,roles:[`super_admin`,`staff`,`partner_admin`]},{to:`/loyalty-programme`,label:`Loyalty points`,icon:`🎁`,roles:[`partner_admin`]}")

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
    print('loyalty patch applied:', new_main)


if __name__ == '__main__':
    main()
