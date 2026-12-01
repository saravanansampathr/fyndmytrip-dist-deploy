#!/usr/bin/env python3
"""International card markup for the compiled portal (frontend/).

Run by tools/build_portal.sh after service-pages. Adds card_fees.src.js:
- before an international card payment opens Stripe, a dialog shows the
  international card fee, the new total and the amount in the customer's
  currency (GET /payments/quote), so nothing is charged unseen;
- Admin -> International card markup (/card-fees): rules per service and
  currency, with a "Try it" calculator.
Usage: python3 tools/card-fees/patch_card_fees.py <frontend_dir>
"""
import hashlib
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = pathlib.Path(sys.argv[1])


def sub_once(s, old, new):
    assert s.count(old) == 1, old[:80]
    return s.replace(old, new, 1)


def main():
    assets = ROOT / 'assets'
    html_p = ROOT / 'index.html'
    html = html_p.read_text(encoding='utf-8')
    main_name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    s = (assets / main_name).read_text(encoding='utf-8')

    s = sub_once(s, 'function Use(){', (HERE / 'card_fees.src.js').read_text(encoding='utf-8').strip() + '\nfunction Use(){')
    # Show the fee before opening the gateway for an international card.
    s = sub_once(s, "let id=m[1]||m[2],{data:r}=await K.post(`/payments/checkout`,",
                 "let id=m[1]||m[2];if(body.method===`international_card`)await fmtCardFeeConfirm(id,body.currency);let{data:r}=await K.post(`/payments/checkout`,")
    # Booking details (staff / partner margin view): the card markup on its own line.
    s = sub_once(s, "parseFloat(e.loyalty_discount)>0&&(0,U.jsx)(P9,{label:`Points used (${Number(e.loyalty_points_used).toLocaleString(`en-IN`)})`,value:`-${j9(e.loyalty_discount,e.currency)}`}),",
                 "parseFloat(e.loyalty_discount)>0&&(0,U.jsx)(P9,{label:`Points used (${Number(e.loyalty_points_used).toLocaleString(`en-IN`)})`,value:`-${j9(e.loyalty_discount,e.currency)}`}),parseFloat(e.card_fee)>0&&(0,U.jsx)(P9,{label:`International card fee`,value:j9(e.card_fee,e.currency)}),")
    s = sub_once(s, "(0,U.jsx)(H,{path:`/reviews-moderation`,element:(0,U.jsx)(FmtReviewsAdminPage,{})})",
                 "(0,U.jsx)(H,{path:`/reviews-moderation`,element:(0,U.jsx)(FmtReviewsAdminPage,{})}),(0,U.jsx)(H,{path:`/card-fees`,element:(0,U.jsx)(FmtCardFeesPage,{})})")
    s = sub_once(s, "{to:`/markup-rules`,label:`Margin rules`,icon:`⇧`,roles:[`super_admin`,`staff`,`partner_admin`,`agent`,`sub_agent`,`api_user`]}",
                 "{to:`/markup-rules`,label:`Margin rules`,icon:`⇧`,roles:[`super_admin`,`staff`,`partner_admin`,`agent`,`sub_agent`,`api_user`]},{to:`/card-fees`,label:`International card markup`,icon:`🌐`,roles:[`super_admin`,`staff`]}")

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
    print('card fees patch applied:', new_main)


if __name__ == '__main__':
    main()
