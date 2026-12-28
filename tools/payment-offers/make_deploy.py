#!/usr/bin/env python3
"""Builds deploy/payment-offers-1/ from this branch (Dec 28 2026).

  api/       new files, copied whole (migration, models, services, controllers)
  edits.json anchored edits for shared files, made from `git diff <base> HEAD`,
             so changes other releases made to the same files on the server stay
  site/      patch_payment_offers.py + fmt-pay-offers.src.js (patch the bundle on the server)
Usage: python3 tools/payment-offers/make_deploy.py [base]   (base: the live booking accounts branch)
"""
import hashlib
import json
import pathlib
import re
import shutil
import subprocess
import sys

ROOT = pathlib.Path(__file__).resolve().parents[2]
BASE = sys.argv[1] if len(sys.argv) > 1 else 'origin/claude/project-thread-mdxu1e'
OUT = ROOT / 'deploy' / 'payment-offers-1'
NEW = [
    'database/migrations/2024_02_01_000200_create_payment_charges_and_offers.php',
    'app/Domains/PaymentOffers/Models/PaymentOffer.php',
    'app/Domains/PaymentOffers/Models/PaymentOfferClaim.php',
    'app/Domains/PaymentOffers/Services/AfterPaymentService.php',
    'app/Domains/PaymentOffers/Services/PaymentOfferService.php',
    'app/Domains/Payments/Models/PaymentChargeRule.php',
    'app/Domains/Payments/Services/PaymentChargeService.php',
    'app/Http/Controllers/Api/PaymentChargeAdminController.php',
    'app/Http/Controllers/Api/PaymentOfferAdminController.php',
    'app/Http/Controllers/Api/PaymentOffersController.php',
]
SHARED = [
    'app/Domains/Booking/Models/Booking.php',
    'app/Domains/Cashback/Services/CashbackService.php',
    'app/Domains/Coupons/Models/Coupon.php',
    'app/Domains/Coupons/Services/CouponService.php',
    'app/Domains/Payments/Services/CardFeeService.php',
    'app/Domains/Payments/Services/GatewayClient.php',
    'app/Domains/Payments/Services/Hosted/Cashfree.php',
    'app/Domains/Payments/Services/PaymentGatewayService.php',
    'app/Domains/Settings/Services/TaxService.php',
    'app/Http/Middleware/RestrictCustomerSessions.php',
    'app/Http/Middleware/RestrictGuestCheckoutSessions.php',
    'app/Support/CustomerFare.php',
    'routes/api.php',
]


_BASE = {}


def base_text(f):
    if f not in _BASE:
        _BASE[f] = subprocess.run(['git', 'show', f'{BASE}:backend/{f}'], cwd=ROOT, capture_output=True, text=True, check=True).stdout
    return _BASE[f]


def edits_for(f):
    diff = subprocess.run(['git', 'diff', '-U4', BASE, 'HEAD', '--', 'backend/' + f], cwd=ROOT, capture_output=True, text=True, check=True).stdout
    out = []
    for hunk in re.split(r'^@@[^\n]*\n', diff, flags=re.M)[1:]:
        old, new, added = [], [], []
        for line in hunk.split('\n'):
            if line.startswith('\\'):
                continue
            tag, body = (line[:1], line[1:]) if line else (' ', '')
            if tag in (' ', ''):
                old.append(body); new.append(body)
            elif tag == '-':
                old.append(body)
            elif tag == '+':
                new.append(body); added.append(body)
        while old and new and old[-1] == '' and new[-1] == '':
            old.pop(); new.pop()
        base = '\n'.join(old)
        cands = sorted({a.strip() for a in added if len(a.strip()) > 12 and a.strip() not in base_text(f)}, key=len, reverse=True)
        assert cands, f'{f}: a hunk with no new line to mark it'
        out.append({'file': f, 'marker': cands[0], 'anchor': '\n'.join(old) + '\n', 'how': 'replace', 'text': '\n'.join(new) + '\n'})
    return out


def main():
    if OUT.exists():
        shutil.rmtree(OUT)
    (OUT / 'site').mkdir(parents=True)
    for f in NEW:
        dst = OUT / 'api' / f
        dst.parent.mkdir(parents=True, exist_ok=True)
        shutil.copy2(ROOT / 'backend' / f, dst)
    edits = [e for f in SHARED for e in edits_for(f)]
    # Each marker must be new to its file at the base, and each anchor unique there.
    for e in edits:
        base = subprocess.run(['git', 'show', f'{BASE}:backend/{e["file"]}'], cwd=ROOT, capture_output=True, text=True, check=True).stdout
        assert e['marker'] not in base, (e['file'], e['marker'])
        assert base.count(e['anchor']) == 1, (e['file'], e['anchor'][:120])
    (OUT / 'edits.json').write_text(json.dumps(edits, indent=1, ensure_ascii=False) + '\n', encoding='utf-8')
    for f in ('patch_payment_offers.py', 'fmt-pay-offers.src.js'):
        shutil.copy2(ROOT / 'tools' / 'payment-offers' / f, OUT / 'site' / f)
    for f in ('name_bundle.py',):
        shutil.copy2(ROOT / 'tools' / 'release' / f, OUT / 'site' / f)
    shutil.copy2(ROOT / 'deploy' / 'profile-1' / 'apply_edits.php', OUT / 'apply_edits.php')
    shutil.copy2(ROOT / 'tools' / 'payment-offers' / 'deploy-po1.sh', OUT / 'deploy-po1.sh')
    files = sorted(p for p in OUT.rglob('*') if p.is_file() and p.name != 'SHA256SUMS-po1')
    (OUT / 'SHA256SUMS-po1').write_text(''.join(f'{hashlib.sha256(p.read_bytes()).hexdigest()}  {p.relative_to(OUT)}\n' for p in files))
    print(f'deploy/payment-offers-1: {len(NEW)} new api files, {len(edits)} anchored edits in {len(SHARED)} files, site patch')


if __name__ == '__main__':
    main()
