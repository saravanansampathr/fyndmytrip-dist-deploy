#!/bin/bash
# FyndMyTrip release y (Dec 23 2026), one API file: "Create sub-tenant" works again.
# TenantController called Tenant::withoutTenantScope(), which Tenant does not have, so every new
# white-label, agent or API partner failed with a server error.
#   bash deploy-y.sh demo|live
# Upload into ~/deploy-uploads/dec20/: this script, SHA256SUMS25, TenantController.php
# Rollback: cp ~/deploy-backups/y-<env>/TenantController.php <api>/app/Http/Controllers/Api/
set -euo pipefail
U=$HOME/deploy-uploads/dec20
case "${1:-}" in demo) API=$HOME/api-demo.fyndmytrip.in;; live) API=$HOME/api.fyndmytrip.com;; *) echo "usage: $0 demo|live"; exit 1;; esac
cd "$U" && sha256sum -c --ignore-missing SHA256SUMS25
B=$HOME/deploy-backups/y-$1; mkdir -p "$B" && chmod 700 "$B"
F=app/Http/Controllers/Api/TenantController.php
[ -f "$B/TenantController.php" ] || cp "$API/$F" "$B/TenantController.php"
cp "$U/TenantController.php" "$API/$F"
/opt/cpanel/ea-php85/root/usr/bin/php -l "$API/$F"
grep -q 'Tenant::query()->findOrFail' "$API/$F" && echo DEPLOY-OK
