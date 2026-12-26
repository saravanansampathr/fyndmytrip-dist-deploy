#!/usr/bin/env python3
"""Builds deploy/booking-accounts-2/ : the update that goes on top of booking-accounts-1.

    python3 tools/booking-accounts/make_update.py <commit booking-accounts-1 was built from>

booking-accounts-2 (Dec 26 evening):
  - who sees what: supplier cost, selling price and profit only for super admins
    and logins with the accounts right (accounts.view); staff see the history
    without them, partners and travellers see no supplier at all
  - travellers see their own trip steps in Manage trip (website and app)
  - the activity page fits the screen (each column scrolls on its own)
  - /booking-activity and /booking-accounts open from a direct link
The booking-accounts files ba1 added are replaced whole (ba2 checks they are
still ba1's, or already ba2's). Shared files get anchored edits as in ba1.
The website part patches the bundle already on the server.
"""
import hashlib
import json
import pathlib
import shutil
import subprocess
import sys

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))
import make_deploy  # noqa: E402  (edits_for: anchored edits from a base commit)

ROOT = pathlib.Path(__file__).resolve().parents[2]
BASE = sys.argv[1]
OUT = ROOT / 'deploy' / 'booking-accounts-2'
HERE = pathlib.Path(__file__).resolve().parent
make_deploy.BASE = BASE

# Files booking-accounts-1 added, replaced whole.
OWN = [
    'app/Domains/BookingAccounts/Services/BookingActivityService.php',
    'app/Domains/BookingAccounts/Services/BookingMoneyNotifier.php',
    'app/Http/Controllers/Api/BookingAccountsController.php',
]
# Shared files: anchored edits.
CHANGED = [
    'app/Http/Controllers/Api/BusinessReportsController.php',
    'app/Http/Controllers/Api/ManageTripController.php',
    'config/notification_templates.php',
    'config/permissions.php',
]


def sha(b):
    return hashlib.sha256(b).hexdigest()


def main():
    if OUT.exists():
        shutil.rmtree(OUT)
    (OUT / 'api').mkdir(parents=True)
    (OUT / 'site').mkdir()
    before = {}
    for rel in OWN:
        dst = OUT / 'api' / rel
        dst.parent.mkdir(parents=True, exist_ok=True)
        shutil.copy2(ROOT / 'backend' / rel, dst)
        old = subprocess.run(['git', '-C', str(ROOT), 'show', f'{BASE}:backend/{rel}'], capture_output=True, check=True).stdout
        before[rel] = sha(old)
    # What each of those files must be on the server before ba2 replaces it (ba1's version).
    (OUT / 'ba1-files.sha256').write_text(''.join(f'{h}  {rel}\n' for rel, h in before.items()))
    edits = [e for rel in CHANGED for e in make_deploy.edits_for(rel)]
    (OUT / 'edits.json').write_text(json.dumps(edits, indent=1, ensure_ascii=False), encoding='utf-8')
    shutil.copy2(HERE / 'deploy' / 'apply_edits.php', OUT / 'apply_edits.php')
    shutil.copy2(HERE / 'deploy' / 'deploy-ba2.sh', OUT / 'deploy-ba2.sh')
    shutil.copy2(HERE / 'fmt-booking-accounts.src.js', OUT / 'site' / 'fmt-booking-accounts.js')
    shutil.copy2(HERE / 'deploy' / 'apply_site2.py', OUT / 'site' / 'apply_site2.py')
    shutil.copy2(ROOT / 'tools' / 'release' / 'name_bundle.py', OUT / 'site' / 'name_bundle.py')
    sums = []
    for p in sorted(OUT.rglob('*')):
        if p.is_file() and p.name != 'SHA256SUMS-ba2':
            sums.append(f'{sha(p.read_bytes())}  {p.relative_to(OUT)}')
    (OUT / 'SHA256SUMS-ba2').write_text('\n'.join(sums) + '\n')
    print(f'{OUT.relative_to(ROOT)}: {len(OWN)} replaced files, {len(edits)} edits in {len(CHANGED)} files')


if __name__ == '__main__':
    main()
