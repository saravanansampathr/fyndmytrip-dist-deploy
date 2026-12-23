# Removing the live test logins later

Added on 23 Dec 2026 by `add_test_users.php`. Do this only when Saravanan says so.

How to find them:
- Logins: names end in `[TEST]`; their ids are in `storage/app/test-accounts.json` (`user_ids`).
- Organisations: names end in `[TEST]` and `config.test_account = true`; ids in `tenant_ids`.
- What they made: bookings with `created_by_user_id` in `user_ids` or `tenant_id` in `tenant_ids`,
  and wallets / wallet entries owned by those logins or organisations.

Before removing, take a fresh database backup (`add-test-users.sh backup`), list what will go,
and get his yes. Removing should cancel or void the test bookings with their suppliers first,
so no real ticket stays open.
