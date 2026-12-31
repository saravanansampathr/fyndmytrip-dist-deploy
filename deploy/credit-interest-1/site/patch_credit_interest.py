#!/usr/bin/env python3
"""Interest on overdue partner credit, for the compiled portal (frontend/ or a server site folder).

  - Credit page (staff): the Next due date cell also shows interest built up, with
    Charge and Waive (FmtCreditDueCell, credit_interest.src.js)
  - My wallet (partners): a line with the interest so far (FmtMyCreditInterest)
Run by tools/build_portal.sh after the traveller-cancellations patch, or on the server
by the credit-interest release before site/name_bundle.py.
Usage: python3 patch_credit_interest.py <site_dir> [--check]
"""
import pathlib
import re
import sys

HERE = pathlib.Path(__file__).resolve().parent
ROOT = pathlib.Path(sys.argv[1])
CHECK = '--check' in sys.argv

STAFF_CELL = "(0,U.jsx)(`td`,{className:`pr-3`,children:e.credit_next_due_at?new Date(e.credit_next_due_at).toLocaleDateString():`—`})"
MY_DUE = ("s.data?.credit_next_due_at&&(0,U.jsxs)(`p`,{className:`mt-3 text-xs text-slate-500`,children:[`Next due date: `,"
          "new Date(s.data.credit_next_due_at).toLocaleDateString()]})")


def main():
    html = (ROOT / 'index.html').read_text(encoding='utf-8')
    name = re.search(r'/assets/(index-[A-Za-z0-9_-]+\.js)', html).group(1)
    p = ROOT / 'assets' / name
    s = p.read_text(encoding='utf-8')
    if 'function FmtCreditDueCell(' in s:
        print('credit interest: already in', name)
        return
    qc = re.search(r'let n=([A-Za-z_$][\w$]*)\(\),r=[A-Za-z_$][\w$]*\(\{queryKey:\[`credit-account`,e\]', s)
    problems = [label for label, ok in (('staff due-date cell', s.count(STAFF_CELL) == 1), ('my wallet due line', s.count(MY_DUE) == 1),
                                         ('query client hook', bool(qc)), ('Use() anchor', s.count('function Use(){') == 1)) if not ok]
    if problems:
        sys.exit('credit interest: not found in ' + name + ': ' + ', '.join(problems))
    if CHECK:
        print('credit interest: anchors found in', name)
        return
    comp = (HERE / 'credit_interest.src.js').read_text(encoding='utf-8').replace('__QC__', qc.group(1)).strip() + '\n'
    s = s.replace('function Use(){', comp + 'function Use(){', 1)
    s = s.replace(STAFF_CELL, "(0,U.jsx)(`td`,{className:`pr-3`,children:(0,U.jsx)(FmtCreditDueCell,{w:e})})", 1)
    s = s.replace(MY_DUE, MY_DUE + ",(0,U.jsx)(FmtMyCreditInterest,{w:s.data})", 1)
    p.write_text(s, encoding='utf-8')
    print('credit interest: added to', name, '(rename the bundle next)')


if __name__ == '__main__':
    main()
