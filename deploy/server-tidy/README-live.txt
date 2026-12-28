FyndMyTrip LIVE - everything for fyndmytrip.com sits in this folder
(Server tidy-up, Dec 28 2026. Code and deploy steps: GitHub repo, folder deploy/.)

  site/        website for fyndmytrip.com and www.fyndmytrip.com (cPanel document root)
  api/         Laravel API for api.fyndmytrip.com (document root: api/public)
               api/storage/app/public   uploaded photos and files (served at /storage)
               api/storage/app/backups  nightly database + uploads copy, 2 nights kept
                                        (Admin settings > Monitoring > backup days)
               api/.env                 settings and passwords - never share or copy
  backups/     release backups (site, API code, database) - newest kept, private
  redirects/   fyndmytrip.in: only a permanent redirect to https://fyndmytrip.com (cPanel > Redirects)
  tools/       tidy.sh (this layout, plus checks: bash tools/tidy.sh verify live)
               write_mycnf.php (database login for mysqldump without showing it)
  README.txt   this map

Scheduled job (cPanel > Cron Jobs): every minute
  cd /home/saisaran1987/fyndmytrip.com/api && php artisan schedule:run
PHP: /opt/cpanel/ea-php85/root/usr/bin/php

Shared work areas in the home folder, used by every release:
  ~/deploy-uploads   release packages uploaded through cPanel File Manager
  ~/deploy-backups   backups taken by releases still being worked on
Old path ~/api.fyndmytrip.com is a link to api/ so older release scripts still work.

Demo lives separately in /home/saisaran1987/demo.fyndmytrip.com (same layout).
Release order: demo first, check it, backup live, then live.
