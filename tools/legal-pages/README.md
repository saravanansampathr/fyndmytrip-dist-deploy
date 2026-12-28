# Legal pages (Dec 2026)

Terms of use, privacy, cancellation, refund, cookie, disclaimer and grievance
pages, editable in **Admin settings → Website pages**.

- **Text:** `backend/config/cms_pages.php` (starter text). Company details are
  `{{tokens}}` filled from **Company details** on the same screen
  (`App\Domains\Cms\Services\LegalDetails`): legal name, registered address,
  CIN, GSTIN, support and grievance contacts. A white-label partner that has
  entered its own legal name gets its own details on its own domain.
- **Publish:** `php artisan cms:publish-legal` (dry run) then `--apply`.
  Pages an admin already saved are kept unless named in `--replace=`.
- **Site:** `legal_pages.src.js` is spliced into the running bundle by
  `patch_legal_pages.php`: new Pages screen (visual editor, HTML view,
  company details, "Use original text"), every published page opens at its
  own address (`/cookie-policy`, `/grievance-redressal`, pages added in the
  admin), footer links. The patched bundle and its chunks get new file names.
- **Deploy:** `release/deploy-legal1.sh demo|live check|backup|api|publish|site|verify`
  with the files listed in its header uploaded to `~/deploy-uploads/legal1/`.
- **Tests:** `backend/tests/Feature/LegalPagesTest.php`, `e2e/ui_legal_pages_e2e.js`.

## Updating a site that already has the layer

Running `patch_legal_pages.php <site> legal_pages.src.js apply` on a bundle that already has the legal pages
layer replaces the old copy with the new one and renames the bundle again, so browsers fetch the new file.
The catch-all route, footer links and `seo/pages.json` are left alone, since the first run already set them.
If the layer is already the same version, it prints "nothing to do".
