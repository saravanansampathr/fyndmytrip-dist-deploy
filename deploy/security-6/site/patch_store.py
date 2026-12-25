#!/usr/bin/env python3
"""Storefront (store/js) security fixes applied in place, for servers whose
storefront build is older than this repo's storefront/ folder:

    python3 tools/security-hardening/patch_store.py <store/js folder>

- extras.js: banner/offer links may be https/http, a path on this site or an
  anchor, never "//other-site".
- checkout.js: the payment window only opens our API's hosted page or Stripe.
- bot-check.js: only the bot-check providers' own scripts load.
Each change is an exact text replacement; a file already patched is left as it
is, and a file whose line is not found is reported (nothing else changes).
"""
import sys
from pathlib import Path

d = Path(sys.argv[1])
FIXES = {
    'extras.js': (
        "  function safeUrl(u) { u = String(u || ''); return /^(https?:\\/\\/|\\/|#)/.test(u) ? u : ''; }",
        "  // A full https/http link, a path on this site (not \"//other-site\") or an anchor.\n"
        "  function safeUrl(u) { u = String(u || ''); return /^(https?:\\/\\/|\\/(?![\\/\\\\])|#)/.test(u) ? u : ''; }",
    ),
    'checkout.js': (
        "    const w = window.open(c.checkout_url, 'fmt_pay', 'width=520,height=760');",
        "    // Only our own API's payment page or Stripe Checkout, never another address.\n"
        "    if (!/^https:\\/\\/(checkout\\.stripe\\.com|([a-z0-9-]+\\.)*fyndmytrip\\.com)\\//.test(String(c.checkout_url))) throw new Error('This payment page address is not allowed. Please try again.');\n"
        "    const w = window.open(c.checkout_url, 'fmt_pay', 'width=520,height=760');",
    ),
    'bot-check.js': (
        "    var scriptP = window.__fmtBotScript || (window.__fmtBotScript = loadScript(cfg.script));",
        "    // Only the bot-check providers' own script addresses.\n"
        "    if (!/^https:\\/\\/(challenges\\.cloudflare\\.com|js\\.hcaptcha\\.com|www\\.google\\.com\\/recaptcha|www\\.recaptcha\\.net\\/recaptcha)\\//.test(String(cfg.script || ''))) return Promise.reject(new Error('bot check script not allowed'));\n"
        "    var scriptP = window.__fmtBotScript || (window.__fmtBotScript = loadScript(cfg.script));",
    ),
}
bad = 0
for name, (old, new) in FIXES.items():
    p = d / name
    if not p.exists():
        print(name + ': not here (skipped)')
        continue
    s = p.read_text(encoding='utf-8')
    if new in s:
        print(name + ': already patched')
    elif s.count(old) == 1:
        p.write_text(s.replace(old, new), encoding='utf-8')
        print(name + ': patched')
    else:
        print(name + ': LINE NOT FOUND, not changed')
        bad += 1
sys.exit(1 if bad else 0)
