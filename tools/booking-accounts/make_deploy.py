#!/usr/bin/env python3
"""Builds deploy/booking-accounts-1/ (the demo / live upload) from the repo.

    python3 tools/booking-accounts/make_deploy.py <base commit (the release already on the server)>

The server's API already carries other releases (WhatsApp, legal pages,
assistant...), so changed shared files are not replaced: each change is an
anchored edit (edits.json, applied by apply_edits.php) that stops if the
anchor is not found exactly once. New files are copied whole. The website
part patches the bundle already on the server (site/apply_site.py).
"""
import difflib
import hashlib
import json
import pathlib
import shutil
import subprocess
import sys

ROOT = pathlib.Path(__file__).resolve().parents[2]
BASE = sys.argv[1]
OUT = ROOT / 'deploy' / 'booking-accounts-1'
HERE = pathlib.Path(__file__).resolve().parent

NEW = [
    'app/Domains/BookingAccounts/Models/SupplierCallLog.php',
    'app/Domains/BookingAccounts/Models/SupplierSettlement.php',
    'app/Domains/BookingAccounts/Services/SupplierCallRecorder.php',
    'app/Domains/BookingAccounts/Services/SupplierSettlementService.php',
    'app/Domains/BookingAccounts/Services/BookingAccountsService.php',
    'app/Domains/BookingAccounts/Services/BookingActivityService.php',
    'app/Domains/BookingAccounts/Services/BookingMoneyNotifier.php',
    'app/Http/Controllers/Api/BookingAccountsController.php',
    'app/Console/Commands/SupplierRefundReminders.php',
    'app/Console/Commands/BackfillSupplierCosts.php',
    'database/migrations/2024_02_01_000190_create_booking_accounts_tables.php',
]
CHANGED = [
    'app/Domains/Booking/Services/BookingLifecycle.php',
    'app/Domains/Booking/Services/RefundService.php',
    'app/Domains/Settings/Services/SettingsService.php',
    'app/Domains/Suppliers/Services/SupplierOrchestrator.php',
    'app/Http/Controllers/Api/MyBookingCancellationController.php',
    'config/notification_templates.php',
    'routes/api.php',
    'routes/console.php',
]


def edits_for(rel):
    old = subprocess.run(['git', '-C', str(ROOT), 'show', f'{BASE}:backend/{rel}'], capture_output=True, text=True, check=True).stdout
    new = (ROOT / 'backend' / rel).read_text(encoding='utf-8')
    a, b = old.splitlines(keepends=True), new.splitlines(keepends=True)
    out = []
    for group in difflib.SequenceMatcher(None, a, b, autojunk=False).get_grouped_opcodes(2):
        i1, i2, j1, j2 = group[0][1], group[-1][2], group[0][3], group[-1][4]
        while old.count(''.join(a[i1:i2])) != 1 or i1 == i2:
            if i1 > 0:
                i1 -= 1; j1 -= 1
            if i2 < len(a):
                i2 += 1; j2 += 1
        added = [l.strip() for l in b[j1:j2] if l not in a and len(l.strip()) > 12]
        marker = max((l for l in added if new.count(l) == 1), key=len, default=None)
        assert marker, f'{rel}: no marker for an edit'
        out.append({'file': rel, 'marker': marker, 'anchor': ''.join(a[i1:i2]), 'how': 'replace', 'text': ''.join(b[j1:j2])})
    return out


def main():
    if OUT.exists():
        shutil.rmtree(OUT)
    (OUT / 'api').mkdir(parents=True)
    (OUT / 'site').mkdir()
    for rel in NEW:
        dst = OUT / 'api' / rel
        dst.parent.mkdir(parents=True, exist_ok=True)
        shutil.copy2(ROOT / 'backend' / rel, dst)
    edits = [e for rel in CHANGED for e in edits_for(rel)]
    (OUT / 'edits.json').write_text(json.dumps(edits, indent=1, ensure_ascii=False), encoding='utf-8')
    for f in ['apply_edits.php', 'deploy-ba1.sh', 'write_mycnf.php']:
        shutil.copy2(HERE / 'deploy' / f, OUT / f)
    shutil.copy2(HERE / 'fmt-booking-accounts.src.js', OUT / 'site' / 'fmt-booking-accounts.js')
    shutil.copy2(HERE / 'deploy' / 'apply_site.py', OUT / 'site' / 'apply_site.py')
    shutil.copy2(ROOT / 'tools' / 'release' / 'name_bundle.py', OUT / 'site' / 'name_bundle.py')
    sums = []
    for p in sorted(OUT.rglob('*')):
        if p.is_file() and p.name != 'SHA256SUMS-ba1':
            sums.append(f'{hashlib.sha256(p.read_bytes()).hexdigest()}  {p.relative_to(OUT)}')
    (OUT / 'SHA256SUMS-ba1').write_text('\n'.join(sums) + '\n')
    print(f'{OUT.relative_to(ROOT)}: {len(NEW)} new files, {len(edits)} edits in {len(CHANGED)} files')


if __name__ == '__main__':
    main()
