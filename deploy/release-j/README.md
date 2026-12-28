# Release j (Dec 22 2026)

Release i site changes plus FyndMyTrip's own photos for all 201 visa countries.
Site files only: no API code or database change.

Build (from the repo root):

    python3 tools/service-pages/visa/import_own_photos.py <folder of cc.jpg photos>   # only when photos change
    bash tools/build_portal.sh                                                         # demo build in frontend/
    cp -a frontend /tmp/live && python3 tools/domains/retarget.py --profile live /tmp/live

Upload zips (not kept in git; each under 3.8 MB for the cPanel upload page):

- `site-demo-j.zip`: site files changed since release i, with `site-demo.sha256`
- `site-live-j-1..6.zip`: whole live site except visa photos, with `site-live.sha256`
- `visa-photos-j-1..7.zip`: `img/visa/<cc>-480.jpg` and `<cc>-800.jpg`, same for demo and live

Deploy (cPanel Terminal, after uploading into `~/deploy-uploads/dec20/`):

    bash deploy-j.sh demo check && bash deploy-j.sh demo backup && bash deploy-j.sh demo apply
    bash deploy-j.sh live check && bash deploy-j.sh live backup && bash deploy-j.sh live apply

Backups go to `~/deploy-backups/j-<env>/` (site, API, database). Done on Dec 22: demo 18:29, live 18:34 server time.
