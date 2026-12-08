#!/usr/bin/env python3
"""One FyndMyTrip logo everywhere (Saravanan, 2026-12-08: "use same logo
everywhere"). The master artwork lives in brand/; this copies it to the
places the portal serves it from:
    python3 tools/brand/apply_brand.py <built frontend dir>
logo.png       = navy + pink wordmark (light backgrounds, SEO/og image, emails' fallback)
logo-light.png = white + pink wordmark (dark backgrounds: admin sidebar, email header)
The app (mobile/assets/logo-*.png) and PDFs (backend/resources/images/) hold
copies of the same files; tools/brand/check_brand.py checks they match.
"""
import shutil
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
out = Path(sys.argv[1])
shutil.copyfile(ROOT / 'brand/fyndmytrip-logo.png', out / 'logo.png')
shutil.copyfile(ROOT / 'brand/fyndmytrip-logo-ondark.png', out / 'logo-light.png')
print('brand: logo.png + logo-light.png from brand/')
