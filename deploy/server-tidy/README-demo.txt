FyndMyTrip DEMO - developer guide for this folder
=================================================
Everything for demo.fyndmytrip.com is in /home/saisaran1987/demo.fyndmytrip.com.
Live is the same layout in /home/saisaran1987/fyndmytrip.com. Test every change here first.
Source code: GitHub repo saravanansampathr/fyndmytrip-dist-deploy (see HANDOVER.md there).

1. Folders and domains
   site/        Website: demo.fyndmytrip.com (cPanel document root). ota.fyndglobal.in, a
                white-label tenant test, also points here: leave it as it is.
                A built React app. Do not edit files here by hand: change the source,
                rebuild with tools/build_portal.sh and release it (section 4).
                site/seo.php + site/seo/  page titles and the list of real pages (others answer 404)
                site/.htaccess            routing to index.html / seo.php
   api/         Laravel API: api-demo.fyndmytrip.com (document root api/public).
                api/.env                  all settings and passwords. Never share, copy or commit it.
                api/config/               Laravel config (reads .env)
                api/storage/app/public    uploaded photos and documents (served at /storage)
                api/storage/app/backups   nightly backup (section 5)
                api/public/ocr            passport reading data - needed
   backups/     Release backups, newest per release (section 5). Private.
   tools/       tidy.sh (folder checks: bash tools/tidy.sh verify demo)
                write_mycnf.php (database login for mysqldump without showing the password)
                junk-scan.php (lists leftover files; changes nothing unless told to)

2. Server
   PHP 8.5: /opt/cpanel/ea-php85/root/usr/bin/php   Web server: LiteSpeed (cPanel, MilesWeb)
   Database: MySQL, name and login in api/.env
   Run artisan from the API folder:  cd ~/demo.fyndmytrip.com/api && /opt/cpanel/ea-php85/root/usr/bin/php artisan <command>

3. Logs - where to look when something breaks
   api/storage/logs/laravel.log          API errors (newest at the end)
   api/storage/logs/security-YYYY-MM-DD.log  sign-ins, blocked requests, staff actions
   api/error_log                          PHP errors from the API
   site/error_log                         PHP errors from the website (seo.php)
   Admin settings > Monitoring           health, last backup, queue status

4. How to release a change (demo first, always)
   a. Change the code in the repo, run the tests there (backend: php artisan test; browser
      tests run in GitHub Actions). Never run the test suite on this server.
   b. Each release has a folder deploy/<release>/ in the repo with a script that runs
      check -> backup -> apply -> verify. Upload its .tgz with cPanel File Manager to
      ~/deploy-uploads, unpack it there and run, in the cPanel Terminal:
        bash <script> demo check ; bash <script> demo backup ; bash <script> demo apply ; bash <script> demo verify
      Check the demo site, then repeat with "live". Live only with the owner's OK.
   c. Scripts must use these paths: website ~/fyndmytrip.com/site, API ~/fyndmytrip.com/api
      (demo: ~/demo.fyndmytrip.com/site and /api).
   d. After an API change: php artisan migrate --force (if the release has migrations),
      then php artisan optimize:clear.

5. Backups
   Nightly at 1:30 AM: database + uploaded files to api/storage/app/backups,
   2 nights kept (Admin settings > Monitoring > backup days). Copy one off the server now and then.
   Every release first saves site, API and database to ~/deploy-backups/<release>-demo; once the
   release is done it is moved to backups/ here. Keep the newest few, remove older ones.
   Restore a release backup: unpack site.tgz into site/, api.tgz into api/, and only if a
   database change must be undone: gunzip < db.sql.gz | mysql <database from .env>

6. Scheduled job (cPanel > Cron Jobs)
   * * * * *  cd /home/saisaran1987/demo.fyndmytrip.com/api && /opt/cpanel/ea-php85/root/usr/bin/php artisan schedule:run
   It runs the nightly backup, scheduled reports and the other timed jobs. List them: php artisan schedule:list

7. Old names (temporary)
   ~/api-demo.fyndmytrip.in is a link to api/ for release scripts written before Dec 28 2026.
   It is removed once the WhatsApp and partner-API releases in progress use the new paths.
   ~/deploy-uploads   release packages being uploaded (shared work area, keep it small)
   ~/deploy-backups   backups of releases still in progress

8. Demo differences
   Emails are written to api/storage/logs/laravel.log instead of being sent (MAIL_MAILER=log),
   so tests never email real people.
