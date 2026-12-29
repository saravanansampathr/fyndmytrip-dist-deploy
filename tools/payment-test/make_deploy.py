#!/usr/bin/env python3
"""Builds deploy/payment-test-1/ (Dec 29 2026): test payments on demo.

On top of payment-offers-1 (already on demo and live):
  api/        new PaymentAttemptRecorder.php; PaymentOffersController.php replaced
              whole (it came with payment-offers-1 and only that release changes it)
  edits.json  anchored edits for shared files, from `git diff <base> HEAD`
  site/       payment-offers layer (fmt-pay-offers.js) with the test-mode help
  diag.php    read-only look at the gateway setup (no keys printed)
  routes.php  demo only: card, UPI and net banking through Razorpay, wallet through Cashfree
Usage: python3 tools/payment-test/make_deploy.py [base]
"""
import hashlib
import json
import pathlib
import re
import shutil
import subprocess
import sys

ROOT = pathlib.Path(__file__).resolve().parents[2]
BASE = sys.argv[1] if len(sys.argv) > 1 else '43971d8d'
OUT = ROOT / 'deploy' / 'payment-test-1'
NEW = ['app/Domains/Payments/Services/PaymentAttemptRecorder.php']
WHOLE = ['app/Http/Controllers/Api/PaymentOffersController.php']
SHARED = [
    'app/Domains/Payments/Services/PaymentGatewayService.php',
    'app/Http/Controllers/Api/HostedPaymentController.php',
    'app/Http/Controllers/Api/PaymentCheckoutController.php',
    'app/Http/Controllers/Api/PaymentGatewayConfigController.php',
    'app/Http/Middleware/RestrictCustomerSessions.php',
    'app/Http/Middleware/RestrictGuestCheckoutSessions.php',
    'routes/api.php',
]
_BASE = {}


def base_text(f):
    if f not in _BASE:
        _BASE[f] = subprocess.run(['git', 'show', f'{BASE}:backend/{f}'], cwd=ROOT, capture_output=True, text=True, check=True).stdout
    return _BASE[f]


def edits_for(f):
    diff = subprocess.run(['git', 'diff', '-U3', BASE, '--', 'backend/' + f], cwd=ROOT, capture_output=True, text=True, check=True).stdout
    out = []
    for hunk in re.split(r'^@@[^\n]*\n', diff, flags=re.M)[1:]:
        old, new, added = [], [], []
        for line in hunk.split('\n'):
            if line.startswith('\\'):
                continue
            tag, body = (line[:1], line[1:]) if line else (' ', '')
            if tag == ' ':
                old.append(body); new.append(body)
            elif tag == '-':
                old.append(body)
            elif tag == '+':
                new.append(body); added.append(body)
        while old and new and old[-1] == '' and new[-1] == '':
            old.pop(); new.pop()
        cands = sorted({a.strip() for a in added if len(a.strip()) > 12 and a.strip() not in base_text(f)}, key=len, reverse=True)
        assert cands, f'{f}: a hunk with no new line to mark it'
        out.append({'file': f, 'marker': cands[0], 'anchor': '\n'.join(old) + '\n', 'how': 'replace', 'text': '\n'.join(new) + '\n'})
    return out


def main():
    if OUT.exists():
        shutil.rmtree(OUT)
    (OUT / 'site').mkdir(parents=True)
    for f in NEW + WHOLE:
        dst = OUT / 'api' / f
        dst.parent.mkdir(parents=True, exist_ok=True)
        shutil.copy2(ROOT / 'backend' / f, dst)
    # What payment-offers-1 put on the server for the whole-file replacements (check: only replace that).
    (OUT / 'was').mkdir()
    for f in WHOLE:
        (OUT / 'was' / pathlib.Path(f).name).write_text(base_text(f), encoding='utf-8')
    edits = [e for f in SHARED for e in edits_for(f)]
    for e in edits:
        assert e['marker'] not in base_text(e['file']), (e['file'], e['marker'])
        assert base_text(e['file']).count(e['anchor']) == 1, (e['file'], e['anchor'][:120])
    (OUT / 'edits.json').write_text(json.dumps(edits, indent=1, ensure_ascii=False) + '\n', encoding='utf-8')
    for f in ('patch_payment_offers.py', 'fmt-pay-offers.src.js'):
        shutil.copy2(ROOT / 'tools' / 'payment-offers' / f, OUT / 'site' / f)
    for f in ('diag.php', 'routes.php', 'deploy-pt1.sh'):
        shutil.copy2(ROOT / 'tools' / 'payment-test' / f, OUT / f)
    shutil.copy2(ROOT / 'deploy' / 'profile-1' / 'apply_edits.php', OUT / 'apply_edits.php')
    files = sorted(p for p in OUT.rglob('*') if p.is_file() and p.name != 'SHA256SUMS-pt1')
    (OUT / 'SHA256SUMS-pt1').write_text(''.join(f'{hashlib.sha256(p.read_bytes()).hexdigest()}  {p.relative_to(OUT)}\n' for p in files))
    print(f'deploy/payment-test-1: {len(NEW)} new, {len(WHOLE)} replaced, {len(edits)} anchored edits in {len(SHARED)} files, site layer')


if __name__ == '__main__':
    main()
