#!/usr/bin/env python3
"""Booking list on one row with icon actions (Dec 26 2026).

    python3 tools/booking-list/patch_booking_list.py <site folder> [check]

Patches the main bundle named in <site>/index.html in place, so it works on a
fresh build (tools/build_portal.sh) and on the bundle already on a server
(every other layer stays). It
  - gives the My bookings table the class fmt-bk-table (one line per cell),
  - shortens the "Travel date / duration" heading to "Travel date",
  - marks the Details cell so long text ends in "..." with the full text on hover,
  - shows the travel date on one line (FmtBkTrv) and keeps the action icons
    in view at the right edge when the table scrolls sideways,
  - replaces the Pay now / Cancel / Manage / Invoice / Download text buttons
    with FmtBkActs (booking_list.src.js): icon buttons with tooltips.
The booking details window and the Manage trip page keep their labelled buttons.
Run tools/release/name_bundle.py afterwards so browsers fetch the new file.
Running it twice changes nothing ("already this version"); on a bundle with an\nearlier copy of the layer it puts the new copy in its place.
"""
import re
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent
MARK = '/* fyndmytrip booking list layer'

site = Path(sys.argv[1])
check = len(sys.argv) > 2 and sys.argv[2] == 'check'
html = (site / 'index.html').read_text(encoding='utf-8')
main = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
p = site / 'assets' / main
s = p.read_text(encoding='utf-8')
layer = (HERE / 'booking_list.src.js').read_text(encoding='utf-8').strip() + '\n'
anchor = 'function J({variant:e=`primary`'
if s.count(anchor) != 1:
    sys.exit(f'STOP: Button component not found once in {main}')
upgrade = MARK in s
if upgrade:
    # An earlier copy of this layer is in the bundle: take it out, the steps below put the new one in.
    a = s.index(MARK)
    old_layer = s[a:s.index(anchor)]
    if old_layer == layer:
        print(f'booking list layer: already this version ({main})')
        sys.exit(0)
    s = s[:a] + s[a + len(old_layer):]

EDITS = [
    ('table class',
     '(0,U.jsxs)(`table`,{className:`w-full text-sm`,children:[(0,U.jsx)(`thead`,{children:(0,U.jsxs)(`tr`,{className:`border-b border-slate-200 text-left text-slate-500`,children:[(0,U.jsx)(`th`,{className:`py-2 pr-2`,children:`#`}),(0,U.jsx)(`th`,{children:`Booking`}),(0,U.jsx)(`th`,{children:`Product`}),(0,U.jsx)(`th`,{children:`Source`})',
     '(0,U.jsxs)(`table`,{className:`w-full text-sm fmt-bk-table`,children:[(0,U.jsx)(`thead`,{children:(0,U.jsxs)(`tr`,{className:`border-b border-slate-200 text-left text-slate-500`,children:[(0,U.jsx)(`th`,{className:`py-2 pr-2`,children:`#`}),(0,U.jsx)(`th`,{children:`Booking`}),(0,U.jsx)(`th`,{children:`Type`}),(0,U.jsx)(`th`,{children:`Source`})'),
    ('travel heading',
     '(0,U.jsx)(`th`,{children:`Travel date / duration`}),(0,U.jsx)(`th`,{children:`Status`}),(0,U.jsx)(`th`,{children:`Amount`}),(0,U.jsx)(`th`,{})',
     '(0,U.jsx)(`th`,{children:`Travel date`}),(0,U.jsx)(`th`,{children:`Status`}),(0,U.jsx)(`th`,{children:`Amount`}),(0,U.jsx)(`th`,{className:`fmt-bk-acts-th`,children:(0,U.jsx)(`span`,{className:`sr-only`,children:`Actions`})})'),
    ('product and source cells',
     '(0,U.jsx)(`td`,{children:(0,U.jsx)(Z,{tone:`neutral`,children:ef[e.module]??e.module})}),(0,U.jsx)(`td`,{className:`text-xs text-slate-500`,children:e.source??`—`})',
     '(0,U.jsx)(`td`,{children:(0,U.jsx)(FmtBkProd,{e,label:ef[e.module]})}),(0,U.jsx)(`td`,{className:`text-xs text-slate-500 fmt-bk-src`,children:e.source??`—`})'),
    ('booked-on cell',
     '(0,U.jsxs)(`td`,{className:`text-slate-500`,children:[(0,U.jsx)(`div`,{children:J9(e.booking_date)}),(0,U.jsx)(`div`,{className:`text-xs text-slate-400`,children:e.booking_time})]})',
     '(0,U.jsxs)(`td`,{className:`text-slate-500 fmt-bk-on`,title:e.booking_time?`${J9(e.booking_date)} at ${e.booking_time}`:void 0,children:[(0,U.jsx)(`div`,{children:J9(e.booking_date)}),(0,U.jsx)(`div`,{className:`text-xs text-slate-400`,children:e.booking_time})]})'),
    ('travel cell',
     '(0,U.jsx)(`td`,{className:`text-slate-500`,children:(0,U.jsx)(Y9,{summary:e.travel_summary})}),(0,U.jsx)(`td`,{children:(0,U.jsx)(Z,{tone:cf[e.status],children:e.status})})',
     '(0,U.jsx)(`td`,{className:`text-slate-500 fmt-bk-trv`,children:(0,U.jsx)(FmtBkTrv,{s:e.travel_summary})}),(0,U.jsx)(`td`,{children:(0,U.jsx)(Z,{tone:cf[e.status],children:e.status})})'),
    ('details cell',
     '(0,U.jsx)(`td`,{className:`max-w-[200px] truncate`,children:e.summary})',
     '(0,U.jsx)(`td`,{className:`fmt-bk-det`,title:e.summary,children:(0,U.jsx)(FmtBkDet,{e})})'),
]
# Forms an earlier copy of this layer wrote (Dec 26 first upload), moved to the current form.
EARLIER = {
    'table class': ['(0,U.jsxs)(`table`,{className:`w-full text-sm fmt-bk-table`,children:[(0,U.jsx)(`thead`,{children:(0,U.jsxs)(`tr`,{className:`border-b border-slate-200 text-left text-slate-500`,children:[(0,U.jsx)(`th`,{className:`py-2 pr-2`,children:`#`}),(0,U.jsx)(`th`,{children:`Booking`}),(0,U.jsx)(`th`,{children:`Product`}),(0,U.jsx)(`th`,{children:`Source`})'],
    'product and source cells': ['(0,U.jsx)(`td`,{title:e.source?`Supplier: ${e.source}`:void 0,children:(0,U.jsx)(Z,{tone:`neutral`,children:FMT_BK_SHORT[e.module]??ef[e.module]??e.module})}),(0,U.jsx)(`td`,{className:`text-xs text-slate-500 fmt-bk-src`,children:e.source??`—`})'],
    'travel cell': ['(0,U.jsx)(`td`,{className:`text-slate-500`,children:(0,U.jsx)(FmtBkTrv,{s:e.travel_summary})}),(0,U.jsx)(`td`,{children:(0,U.jsx)(Z,{tone:cf[e.status],children:e.status})})'],
    'details cell': ['(0,U.jsx)(`td`,{className:`fmt-bk-det`,title:e.summary,children:e.summary})'],
    'travel heading': ['(0,U.jsx)(`th`,{children:`Travel date`}),(0,U.jsx)(`th`,{children:`Status`}),(0,U.jsx)(`th`,{children:`Amount`}),(0,U.jsx)(`th`,{className:`sr-only`,children:`Actions`})'],
}
for name, old, new in EDITS:
    if s.count(new) == 1:
        continue
    for cand in [old] + EARLIER.get(name, []):
        if s.count(cand) == 1:
            s = s.replace(cand, new, 1)
            break
    else:
        sys.exit(f'STOP: {name}: expected once in {main}, the page changed: check by hand')

# Action cell: from its <td> to the end of the Download button.
start = '(0,U.jsxs)(`td`,{className:`text-right whitespace-nowrap`,children:[e.pay_path?(0,U.jsx)(J,{onClick:()=>_(e.id),children:`Pay now`})'
end = 'children:m===e.id?`Opening…`:`⬇ Download`})]})'
i = s.find(start)
if 'FmtBkActs,{e,open:_,dl:b,busy:m===e.id}' in s:
    i = -2   # action cell already replaced by an earlier copy of this layer
elif i < 0 or s.count(start) != 1:
    sys.exit(f'STOP: action cell start not found once in {main}')
if i != -2:
    j = s.find(end, i)
    if j < 0 or j - i > 1500:
        sys.exit(f'STOP: action cell end not found in {main}')
    cell = s[i:j + len(end)]
    for need in ['manage-trip-link', 'e.invoice_url', 'e.pdf_url', 'e.can_cancel']:
        if need not in cell:
            sys.exit(f'STOP: action cell has no {need}: the page changed, check by hand')
    s = s[:i] + '(0,U.jsx)(`td`,{className:`fmt-bk-acts-td`,children:(0,U.jsx)(FmtBkActs,{e,open:_,dl:b,busy:m===e.id})})' + s[j + len(end):]

s = s.replace(anchor, layer + anchor, 1)

if check:
    print(f'booking list layer: can apply to {main}')
    sys.exit(0)
p.write_text(s, encoding='utf-8')
print(f'booking list layer applied to {main} (run tools/release/name_bundle.py next)')
