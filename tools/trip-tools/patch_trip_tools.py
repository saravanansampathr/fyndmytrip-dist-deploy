#!/usr/bin/env python3
"""Saved travellers + Manage trip for the compiled portal (frontend/).

Run by tools/build_portal.sh after supplier-routing (uses helpers from the
admin settings / phase 2 patches). Adds trip_tools.src.js, the routes
/my-travellers and /manage-trip/:fmtTripId, a "Saved travellers" menu entry
under My Trips, a "Manage" button on every My Trips row and the saved
traveller picker on every checkout's traveller step.
Usage: python3 tools/trip-tools/patch_trip_tools.py <frontend_dir>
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

    s = sub_once(s, 'function Use(){', (HERE / 'trip_tools.src.js').read_text(encoding='utf-8').strip() + '\nfunction Use(){')
    s = sub_once(s, "(0,U.jsx)(H,{path:`/my-bookings`,element:(0,U.jsx)(wce,{})})",
                 "(0,U.jsx)(H,{path:`/my-bookings`,element:(0,U.jsx)(wce,{})}),(0,U.jsx)(H,{path:`/my-travellers`,element:(0,U.jsx)(FmtTravellersPage,{})}),(0,U.jsx)(H,{path:`/manage-trip/:fmtTripId`,element:(0,U.jsx)(FmtManageTripPage,{})})")
    s = sub_once(s, "{to:`/my-bookings`,label:`My Trips`,icon:`▤`}",
                 "{to:`/my-bookings`,label:`My Trips`,icon:`▤`},{to:`/my-travellers`,label:`Saved travellers`,icon:`👥`}")
    s = sub_once(s, "e.can_cancel&&(0,U.jsx)(J,{variant:`secondary`,onClick:()=>_(e.id),children:`Cancel`}),` `,",
                 "e.can_cancel&&(0,U.jsx)(J,{variant:`secondary`,onClick:()=>_(e.id),children:`Cancel`}),` `,(0,U.jsx)(Mn,{to:`/manage-trip/${e.id}`,className:`fmt-manage inline-flex items-center rounded-md border border-brand-teal px-2.5 py-1.5 text-xs font-semibold text-brand-teal-dark hover:bg-teal-50`,\"data-testid\":`manage-trip-link`,children:`Manage`}),` `,")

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
    print('trip tools patch applied:', new_main)


if __name__ == '__main__':
    main()
