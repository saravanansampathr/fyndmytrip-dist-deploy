#!/usr/bin/env python3
"""Checkout polish (Dec 26 2026, found in the demo booking test). Safe to re-run.

1. Moving to the Review & pay step opens the page at the top. Before, the page
   stayed scrolled to the footer after "Continue to review".
2. A guest's confirmation no longer offers "View wallet": a guest has no wallet,
   and the button sent them to the sign-in page.
3. A guest's confirmation no longer says cashback went to their wallet.

Needs fmtGuest() from tools/guest-checkout-patch (run after it).
Usage: python3 tools/checkout-polish/patch_checkout_polish.py <frontend_dir>
"""
import re
import sys
from pathlib import Path

ROOT = Path(sys.argv[1] if len(sys.argv) > 1 else 'frontend')

VIEW_WALLET = '(0,U.jsx)(J,{variant:`secondary`,onClick:()=>e(`/wallet`),children:`View wallet`})'
CASHBACK = '`Any cashback this booking earned has already been credited to your wallet and is ready to spend.`'
# Every checkout calls o(`review`) once the hold or extras are saved: u(e) stores the booking first.
TO_REVIEW = re.compile(r'u\(e\),(f\(t\),)?o\(`review`\)\}')


def main():
    bundles = list((ROOT / 'assets').glob('index-*.js'))
    if not bundles:
        sys.exit('checkout polish: no bundle in ' + str(ROOT))
    for path in bundles:
        text = path.read_text(encoding='utf-8')
        if 'fmtGuest()' not in text:
            sys.exit('checkout polish: run the guest checkout patch first')
        n_wallet = text.count(VIEW_WALLET)
        text = text.replace(VIEW_WALLET, '!fmtGuest()&&' + VIEW_WALLET)
        n_cash = text.count(CASHBACK)
        text = text.replace(CASHBACK, '(fmtGuest()?``:' + CASHBACK + ')')
        text, n_review = TO_REVIEW.subn(lambda m: m.group(0)[:-1] + ',window.scrollTo(0,0)}', text)
        if not (n_wallet or 'fmtGuest()&&' + VIEW_WALLET in text) or not n_review:
            sys.exit(f'checkout polish: patterns not found (wallet {n_wallet}, review {n_review})')
        path.write_text(text, encoding='utf-8')
        print(f'checkout polish applied: {n_wallet} wallet buttons, {n_cash} cashback lines, {n_review} review steps')


if __name__ == '__main__':
    main()
