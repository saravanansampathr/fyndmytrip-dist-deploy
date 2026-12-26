# Move the live super admin login to the owner's email

Changes the existing super admin login `admin@fyndmytrip.com` to `saravanan@afynd.com`
(name "Saravanan"). Same login: password, role, permissions and history stay.
The login is signed out everywhere and the change is written to the security trail.

Upload this folder to `~/deploy-uploads/saemail/` and run in the cPanel terminal:

    bash ~/deploy-uploads/saemail/change-email.sh plan     # shows what would change
    bash ~/deploy-uploads/saemail/change-email.sh backup   # users table backup
    bash ~/deploy-uploads/saemail/change-email.sh apply    # refuses without today's backup
    bash ~/deploy-uploads/saemail/change-email.sh check

It stops without changing anything if the new address is already used or if there
isn't exactly one active super admin on the old address. Running it twice is safe.
Undo: restore the users table from the backup in `~/deploy-backups/saemail-live/`.
