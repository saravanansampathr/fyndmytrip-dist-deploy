#!/usr/bin/env python3
"""Fails when a copy of the FyndMyTrip logo differs from brand/."""
import hashlib
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
COPIES = {
    'brand/fyndmytrip-logo.png': ['frontend/logo.png', 'mobile/assets/logo-color.png', 'backend/resources/images/logo.png'],
    'brand/fyndmytrip-logo-ondark.png': ['frontend/logo-light.png', 'mobile/assets/logo-ondark.png'],
    'brand/fyndmytrip-logo-white.png': ['mobile/assets/logo-white.png', 'backend/resources/images/logo-white.png'],
}
h = lambda p: hashlib.sha256((ROOT / p).read_bytes()).hexdigest()
bad = [c for m, cs in COPIES.items() for c in cs if h(c) != h(m)]
print('brand copies: ' + ('OK' if not bad else 'DIFFERENT: ' + ', '.join(bad)))
sys.exit(1 if bad else 0)
