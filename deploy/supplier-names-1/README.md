# supplier-names-1 (Jan 2027)

The owner's rule: the public never learns which suppliers FyndMyTrip uses.
Package built from commit 501a9adb: `api/` holds the new HideSupplierCodes.php and
SupplierAlias.php (replaced only if the server has the version in BASE-SHA256), plus one
anchored edit in config/security.php; `site/` holds tools/supplier-names/patch_supplier_names.py
and tools/release/name_bundle.py. Run order on a server:

    bash deploy-supnames.sh demo|live check
    bash deploy-supnames.sh demo|live backup
    bash deploy-supnames.sh demo|live api
    bash deploy-supnames.sh demo|live site     # again after any later release that patches the site
    bash deploy-supnames.sh demo|live verify

Built package: /mnt/project-files/fyndmytrip-builds/supnames-1/supnames.tgz
