# FyndMyTrip server tidy-up: map and plan (Dec 28 2026)

Read-only inventory taken with tools/server-inventory/inventory.sh on the cPanel
account (whole account: 123 GB). Nothing has been moved or deleted. This plan
covers FyndMyTrip only (demo + fyndmytrip.com); the account also holds Afynd,
FyndStay, EduFynd, InRecruit, FyndTech and other sites, which stay as they are.

## Where FyndMyTrip sits today

| What | Folder now | Size |
|---|---|---|
| Live website (fyndmytrip.com) | ~/fyndmytrip.com | 108 MB |
| Live API (api.fyndmytrip.com) | ~/api.fyndmytrip.com | 18 GB |
| Demo website (demo.fyndmytrip.com, also ota.fyndglobal.in) | ~/demo.fyndmytrip.com | 194 MB |
| Demo API (api-demo.fyndmytrip.com) | ~/api-demo.fyndmytrip.in | 19 GB |
| .in redirects (fyndmytrip.in, demo/api-demo .in) | ~/fyndmytrip.in, ~/fyndmytrip-in-redirect | tiny |
| partner.fyndmytrip.com, wa.fyndmytrip.com | ~/partner.fyndmytrip.com, ~/wa.fyndmytrip.com | tiny |
| Release backups (one folder per release, Dec 19-28) | ~/deploy-backups (108 folders) | 1.7 GB |
| Uploaded release packages | ~/deploy-uploads (55 items) | 224 MB |
| Older loose copies | ~/fmt-backups-20261217, ~/deploy_tmp, ~/wa6/8/9/10-stage, ~/wa8-tools, ~/rel-20261228(b), ~/deploy-2026122*.sh/.log, ~/api-wa3..10.zip, ~/wa8b/c.zip, ~/portal-wa8.zip, ~/wa*-routes/seo/merge.php | ~100 MB |

Inside each API folder, storage/app/backups holds 5 nightly copies of the
uploaded files (about 3 GB each, 15 GB per API, 30 GB in all), and the folder
root holds 74 old release tarballs (Sept-Oct), app.zip (42 MB) and
totalapp.zip (84 MB). public/storage is a link with the full folder path.

## Proposed layout: one folder, ~/fyndmytrip

```
~/fyndmytrip/
  README.txt            this map: what each folder is and which domain uses it
  live/site             fyndmytrip.com            (was ~/fyndmytrip.com)
  live/api              api.fyndmytrip.com        (was ~/api.fyndmytrip.com)
  demo/site             demo.fyndmytrip.com       (was ~/demo.fyndmytrip.com)
  demo/api              api-demo.fyndmytrip.com   (was ~/api-demo.fyndmytrip.in)
  redirects/            fyndmytrip.in and the .in demo/api addresses
  backups/live/         newest full backup of live (site, API, database)
  backups/demo/         newest full backup of demo
  releases/             the release packages still in use
  tools/                deploy and inventory scripts
```

Moving the four site/API folders means changing each domain's folder in cPanel
> Domains, the two scheduled jobs (artisan schedule:run) and the public/storage
links. A few minutes per site, done demo first, then live, with a fresh backup.
The lighter option keeps the four folders where they are and puts links to them
in ~/fyndmytrip, with everything else moved in.

## What I'd remove (after a fresh backup)

1. Nightly upload copies: keep the newest night on each API, remove the other 4
   (about 24 GB). Set the nightly job to keep 2 nights from now on.
2. Old release tarballs, app.zip and totalapp.zip in both API folders (about
   260 MB): the code is in GitHub.
3. ~/deploy-backups: keep the newest full backup of each site (b2b1-live with
   its database copy, b2b1fix-live, b2b1-demo, b2b1fix-demo) and the Dec 27-28
   backups of releases still being worked on; remove the Dec 19-26 folders
   (about 1.5 GB).
4. ~/deploy-uploads: remove packages already applied (dec20 alone is 210 MB);
   keep the ones still in use.
5. Older loose copies listed above (about 100 MB), once the WhatsApp task's
   current release is live.
6. Empty the API error_log files (33 MB each), keeping the newest lines.


## Done on Dec 28 2026 (his yes: two top folders, move and remove)

Fresh backups first (site, API code, database, crontab), then:
- Removed: 4 of 5 nightly upload copies and older nightly database copies per API
  (about 24 GB), 76 old code packages per API, Dec 19-26 release backups, applied
  release packages, loose copies; API error_log trimmed. Nightly job keeps 2 nights.
- Moved, no downtime (website copied, document root repointed, old copy removed;
  API moved with a link left at the old path for older release scripts):

| Domain | Document root now |
|---|---|
| fyndmytrip.com | ~/fyndmytrip.com/site |
| api.fyndmytrip.com | ~/fyndmytrip.com/api/public |
| fyndmytrip.in | ~/fyndmytrip.com/redirects/fyndmytrip.in |
| demo.fyndmytrip.com, ota.fyndglobal.in | ~/demo.fyndmytrip.com/site |
| api-demo.fyndmytrip.com | ~/demo.fyndmytrip.com/api/public |
| demo.fyndmytrip.in, api-demo.fyndmytrip.in | ~/demo.fyndmytrip.com/redirects/fyndmytrip.in |

Each top folder holds site/, api/, backups/, redirects/, tools/ (tidy.sh,
write_mycnf.php) and README.txt (README-live.txt / README-demo.txt here).
Scheduled jobs point at the new api/ folders; public/storage is now a relative link.
Left as they were: partner.fyndmytrip.com and wa.fyndmytrip.com folders,
WhatsApp staging files, ~/deploy-uploads and ~/deploy-backups (shared release
work areas; other tasks' newest backups tjp1-demo and wa10-demo stay there).

### Dec 28 follow-up: fyndmytrip.in removed (his words: only demo.fyndmytrip.com and fyndmytrip.com)
- fyndmytrip.in and www.fyndmytrip.in: permanent redirect to https://fyndmytrip.com (path kept),
  document root ~/fyndmytrip.com/redirects (holds only that redirect).
- demo.fyndmytrip.in and api-demo.fyndmytrip.in subdomains deleted in cPanel; their folder removed.
  Backup: ~/deploy-backups/in-removal-1806.tgz.
- Left: the link ~/api-demo.fyndmytrip.in (other tasks' release scripts still use the old API path);
  one suspended tenant's support email and one user's email ending in .in (data only).
- ota.fyndglobal.in is his white-label tenant test: keep as it is.
