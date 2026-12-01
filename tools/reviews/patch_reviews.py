#!/usr/bin/env python3
"""Reviews and wishlist for the compiled portal (frontend/).

Run by tools/build_portal.sh after quotes (reuses fmtTtPill/fmtTtDate and the
admin settings / phase 2 helpers). Adds reviews.src.js; wraps the package page
(route /packages/:slug) with a Save/rating strip and the traveller reviews
block; adds /my-reviews, /wishlist and the admin page /reviews-moderation,
with menu entries.
Usage: python3 tools/reviews/patch_reviews.py <frontend_dir>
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

    s = sub_once(s, 'function Use(){', (HERE / 'reviews.src.js').read_text(encoding='utf-8').strip() + '\nfunction Use(){')
    # Package page traveller rows: the name box and occupancy select overflowed a 390px phone (min-width auto).
    s = sub_once(s, "(0,U.jsx)(`input`,{placeholder:`Full name`,value:e.name,onChange:e=>ne(t,{name:e.target.value}),className:`flex-1 rounded-md border border-slate-300 px-2 py-1 text-sm`})",
                 "(0,U.jsx)(`input`,{placeholder:`Full name`,value:e.name,onChange:e=>ne(t,{name:e.target.value}),className:`flex-1 rounded-md border border-slate-300 px-2 py-1 text-sm`,style:{minWidth:0}})")
    s = sub_once(s, "(0,U.jsx)(`select`,{value:e.occupancy_type,onChange:e=>ne(t,{occupancy_type:e.target.value}),className:`rounded-md border border-slate-300 px-1 py-1 text-xs`,",
                 "(0,U.jsx)(`select`,{value:e.occupancy_type,onChange:e=>ne(t,{occupancy_type:e.target.value}),className:`rounded-md border border-slate-300 px-1 py-1 text-xs`,style:{maxWidth:`48%`},")
    s = sub_once(s, "(0,U.jsx)(H,{path:`/packages/:slug`,element:(0,U.jsx)(Use,{})})",
                 "(0,U.jsx)(H,{path:`/packages/:slug`,element:(0,U.jsx)(FmtPackagePage,{})})")
    s = sub_once(s, "(0,U.jsx)(H,{path:`/my-travellers`,element:(0,U.jsx)(FmtTravellersPage,{})})",
                 "(0,U.jsx)(H,{path:`/my-travellers`,element:(0,U.jsx)(FmtTravellersPage,{})}),(0,U.jsx)(H,{path:`/my-reviews`,element:(0,U.jsx)(FmtMyReviewsPage,{})}),(0,U.jsx)(H,{path:`/wishlist`,element:(0,U.jsx)(FmtWishlistPage,{})}),(0,U.jsx)(H,{path:`/reviews-moderation`,element:(0,U.jsx)(FmtReviewsAdminPage,{})})")
    s = sub_once(s, "{to:`/my-travellers`,label:`Saved travellers`,icon:`👥`}",
                 "{to:`/my-travellers`,label:`Saved travellers`,icon:`👥`},{to:`/wishlist`,label:`Wishlist`,icon:`♡`},{to:`/my-reviews`,label:`My reviews`,icon:`★`}")
    s = sub_once(s, ",{to:`/quotes`,label:`Quotations`,icon:`📝`,roles:[`super_admin`,`staff`,`partner_admin`,`agent`,`sub_agent`,`staff_user`]}",
                 ",{to:`/quotes`,label:`Quotations`,icon:`📝`,roles:[`super_admin`,`staff`,`partner_admin`,`agent`,`sub_agent`,`staff_user`]},{to:`/reviews-moderation`,label:`Reviews`,icon:`★`,roles:[`super_admin`,`staff`,`partner_admin`]}")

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
    print('reviews patch applied:', new_main)


if __name__ == '__main__':
    main()
