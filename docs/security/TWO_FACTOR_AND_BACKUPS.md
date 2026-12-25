# Compulsory two-factor for admins, and nightly backups

Saravanan, 23 Dec 2026: "Require two-factor".

## Two-factor for every admin login

Roles: super admin, staff, partner admin (every white-label's admin). Agents,
sub-agents, API users and travellers are not affected.

Order, so nobody is locked out:

1. A super admin signs in, opens **Login security** (`/account-security`),
   scans the QR code with an authenticator app (Google Authenticator,
   Microsoft Authenticator, Authy …), types the 6-digit code and keeps the
   **recovery codes** somewhere safe (one code works once, instead of the app).
2. On the server: `php artisan security:require-two-factor`. It refuses until
   step 1 is done. `--list` shows who still has to set it up; `--off` undoes it.
3. Every other admin is sent to Login security at their next sign-in (or at
   their next click, if already signed in) and can do nothing else until two-factor
   is on (`EnforceTwoFactorSetup`). Each sign-in after that asks for the code.

Lost phone:
- **Staff or partner admin:** a super admin uses Tenants → Manage users →
  **Reset two-factor**; they set it up again at the next sign-in.
- **Super admin:** use a recovery code. If those are lost too, on the server:
  `php artisan security:reset-two-factor <email>` (only the hosting
  account's owner can reach the server).

The Android and iOS apps already ask for the code at sign-in. An admin who
has not set up two-factor yet does that on the website first.

## Nightly backups

`backup:run` runs every night at 01:30 through Laravel's scheduler, and the
live server already runs the scheduler every minute (cron). But MilesWeb's
PHP disables `shell_exec`, `exec`, `system` and `popen`, and the command
called `shell_exec` to look for `mysqldump`, which is a fatal error there, so
every nightly backup failed. It now checks first and uses its built-in PHP
dump when those functions are off.

`deploy/security-5/deploy-sec5.sh <env> backups` adds a backup-only cron job
only where no scheduler job exists (not needed on demo or live), takes one
backup straight away and checks that the file is complete. Backups are kept in
`storage/app/backups` for the days set in Admin settings → Monitoring (14 by
default). They are on the same server: copy them off it regularly (owner
action S-4 in ACCESS_REVIEW_2026-12-22.md).
