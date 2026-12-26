#!/usr/bin/env python3
"""Booking list on one row with icon actions (Dec 26 2026).

    python3 tools/booking-list/patch_booking_list.py <site folder> [check]

Patches the main bundle named in <site>/index.html in place, so it works on a
fresh build (tools/build_portal.sh) and on the bundle already on a server
(every other layer stays). It
  - gives the My bookings table the class fmt-bk-table (one line per cell),
  - shortens the "Travel date / duration" heading to "Travel date",
  - marks the Details cell so long text ends in "..." with the full text on hover,
  - replaces the Pay now / Cancel / Manage / Invoice / Download text buttons
    with FmtBkActs (booking_list.src.js): icon buttons with tooltips.
The booking details window and the Manage trip page keep their labelled buttons.
Run tools/release/name_bundle.py afterwards so browsers fetch the new file.
Running it twice changes nothing ("already applied").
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
if MARK in s:
    print(f'booking list layer: already applied ({main})')
    sys.exit(0)

EDITS = [
    ('table class',
     '(0,U.jsxs)(`table`,{className:`w-full text-sm`,children:[(0,U.jsx)(`thead`,{children:(0,U.jsxs)(`tr`,{className:`border-b border-slate-200 text-left text-slate-500`,children:[(0,U.jsx)(`th`,{className:`py-2 pr-2`,children:`#`}),(0,U.jsx)(`th`,{children:`Booking`}),(0,U.jsx)(`th`,{children:`Product`}),(0,U.jsx)(`th`,{children:`Source`})',
     '(0,U.jsxs)(`table`,{className:`w-full text-sm fmt-bk-table`,children:[(0,U.jsx)(`thead`,{children:(0,U.jsxs)(`tr`,{className:`border-b border-slate-200 text-left text-slate-500`,children:[(0,U.jsx)(`th`,{className:`py-2 pr-2`,children:`#`}),(0,U.jsx)(`th`,{children:`Booking`}),(0,U.jsx)(`th`,{children:`Product`}),(0,U.jsx)(`th`,{children:`Source`})'),
    ('travel heading',
     '(0,U.jsx)(`th`,{children:`Travel date / duration`}),(0,U.jsx)(`th`,{children:`Status`}),(0,U.jsx)(`th`,{children:`Amount`}),(0,U.jsx)(`th`,{})',
     '(0,U.jsx)(`th`,{children:`Travel date`}),(0,U.jsx)(`th`,{children:`Status`}),(0,U.jsx)(`th`,{children:`Amount`}),(0,U.jsx)(`th`,{className:`sr-only`,children:`Actions`})'),
    ('details cell',
     '(0,U.jsx)(`td`,{className:`max-w-[200px] truncate`,children:e.summary}),(0,U.jsxs)(`td`,{className:`text-slate-500`,children:[(0,U.jsx)(`div`,{children:J9(e.booking_date)})',
     '(0,U.jsx)(`td`,{className:`fmt-bk-det`,title:e.summary,children:e.summary}),(0,U.jsxs)(`td`,{className:`text-slate-500`,children:[(0,U.jsx)(`div`,{children:J9(e.booking_date)})'),
]
for name, old, new in EDITS:
    n = s.count(old)
    if n != 1:
        sys.exit(f'STOP: {name}: expected once, found {n} in {main}')
    s = s.replace(old, new, 1)

# Action cell: from its <td> to the end of the Download button.
start = '(0,U.jsxs)(`td`,{className:`text-right whitespace-nowrap`,children:[e.pay_path?(0,U.jsx)(J,{onClick:()=>_(e.id),children:`Pay now`})'
end = 'children:m===e.id?`Opening…`:`⬇ Download`})]})'
i = s.find(start)
if i < 0 or s.count(start) != 1:
    sys.exit(f'STOP: action cell start not found once in {main}')
j = s.find(end, i)
if j < 0 or j - i > 1500:
    sys.exit(f'STOP: action cell end not found in {main}')
cell = s[i:j + len(end)]
for need in ['manage-trip-link', 'e.invoice_url', 'e.pdf_url', 'e.can_cancel']:
    if need not in cell:
        sys.exit(f'STOP: action cell has no {need}: the page changed, check by hand')
s = s[:i] + '(0,U.jsx)(`td`,{className:`fmt-bk-acts-td`,children:(0,U.jsx)(FmtBkActs,{e,open:_,dl:b,busy:m===e.id})})' + s[j + len(end):]

anchor = 'function J({variant:e=`primary`'
if s.count(anchor) != 1:
    sys.exit(f'STOP: Button component not found once in {main}')
layer = (HERE / 'booking_list.src.js').read_text(encoding='utf-8').strip() + '\n'
s = s.replace(anchor, layer + anchor, 1)

if check:
    print(f'booking list layer: can apply to {main}')
    sys.exit(0)
p.write_text(s, encoding='utf-8')
print(f'booking list layer applied to {main} (run tools/release/name_bundle.py next)')
