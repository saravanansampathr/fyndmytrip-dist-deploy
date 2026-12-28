#!/usr/bin/env python3
"""Builds an update package that goes on top of the one before it.

    python3 tools/booking-accounts/make_update.py 2 <commit booking-accounts-1 was built from>   (c783c55)
    python3 tools/booking-accounts/make_update.py 3 <commit booking-accounts-2 was built from>   (817a842c)

booking-accounts-2 (Dec 26 evening):
  - who sees what: supplier cost, selling price and profit only for super admins
    and logins with the accounts right (accounts.view); staff see the history
    without them, partners and travellers see no supplier at all
  - travellers see their own trip steps in Manage trip (website and app)
  - the activity page fits the screen (each column scrolls on its own)
  - /booking-activity and /booking-accounts open from a direct link
booking-accounts-3 (Dec 27):
  - booking IDs open the booking (dashboard list, support tickets, payments lists)
  - payment history on the trip and activity pages: gateway, mode, amount, fee,
    status, reference; gateway charge (MDR) + GST and net for the accounts team;
    the same charge in the payment transactions list and its CSV
Booking-accounts files are replaced whole (the update checks they are still the
previous package's, or already this one's; a new file must not exist yet).
Shared files get anchored edits. The website part patches the bundle already on
the server.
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
N = sys.argv[1]
BASE = sys.argv[2]
OUT = ROOT / 'deploy' / f'booking-accounts-{N}'
HERE = pathlib.Path(__file__).resolve().parent
make_deploy.BASE = BASE

# OWN: booking-accounts files, replaced whole. CHANGED: shared files, anchored edits.
# SITE: the website patch script for the bundle on the server.
PACKAGES = {
    '2': {
        'OWN': [
            'app/Domains/BookingAccounts/Services/BookingActivityService.php',
            'app/Domains/BookingAccounts/Services/BookingMoneyNotifier.php',
            'app/Http/Controllers/Api/BookingAccountsController.php',
        ],
        'CHANGED': [
            'app/Http/Controllers/Api/BusinessReportsController.php',
            'app/Http/Controllers/Api/ManageTripController.php',
            'config/notification_templates.php',
            'config/permissions.php',
        ],
        'SITE': ['apply_site2.py'],
    },
    '3': {
        'OWN': [
            'app/Domains/BookingAccounts/Services/BookingActivityService.php',
            'app/Domains/BookingAccounts/Services/PaymentCharges.php',
        ],
        'CHANGED': [
            'app/Http/Controllers/Api/ManageTripController.php',
            'app/Http/Controllers/Api/ReportsController.php',
        ],
        'SITE': ['apply_site3.py', '../booking_links.py'],
    },
}
OWN = PACKAGES[N]['OWN']
CHANGED = PACKAGES[N]['CHANGED']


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
        old = subprocess.run(['git', '-C', str(ROOT), 'show', f'{BASE}:backend/{rel}'], capture_output=True)
        before[rel] = sha(old.stdout) if old.returncode == 0 else 'new-file'
    # What each of those files must be on the server before this update replaces it
    # (the previous package's version, or "new-file": it must not exist yet).
    (OUT / 'previous-files.sha256').write_text(''.join(f'{h}  {rel}\n' for rel, h in before.items()))
    edits = [e for rel in CHANGED for e in make_deploy.edits_for(rel)]
    (OUT / 'edits.json').write_text(json.dumps(edits, indent=1, ensure_ascii=False), encoding='utf-8')
    shutil.copy2(HERE / 'deploy' / 'apply_edits.php', OUT / 'apply_edits.php')
    shutil.copy2(HERE / 'deploy' / f'deploy-ba{N}.sh', OUT / f'deploy-ba{N}.sh')
    shutil.copy2(HERE / 'fmt-booking-accounts.src.js', OUT / 'site' / 'fmt-booking-accounts.js')
    for f in PACKAGES[N]['SITE']:
        shutil.copy2((HERE / 'deploy' / f).resolve(), OUT / 'site' / pathlib.Path(f).name)
    shutil.copy2(ROOT / 'tools' / 'release' / 'name_bundle.py', OUT / 'site' / 'name_bundle.py')
    sums = []
    for p in sorted(OUT.rglob('*')):
        if p.is_file() and p.name != f'SHA256SUMS-ba{N}':
            sums.append(f'{sha(p.read_bytes())}  {p.relative_to(OUT)}')
    (OUT / f'SHA256SUMS-ba{N}').write_text('\n'.join(sums) + '\n')
    print(f'{OUT.relative_to(ROOT)}: {len(OWN)} replaced files, {len(edits)} edits in {len(CHANGED)} files')


if __name__ == '__main__':
    main()
