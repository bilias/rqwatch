# WARNING
Rqwatch 2.x+ contains updates to the database schema.

**Upgrade is only supported from 1.8.4 or from 2.1.0**.

# Upgrade

## From 2.1.0
- Follow the [Rqwatch Upgrade Guide](https://github.com/bilias/rqwatch/blob/master/docs/UPGRADE.md) to get the latest code
- Run the database migrations:
  ```
  ./bin/cli.php db:migrate
  ```
  This applies two new migrations:
  `User notifications default` and `Mail Log admin notification columns`.
  Both are quick and need no maintenance window.

## From 1.8.x

### Upgrade to the latest 1.8.x version first
- Follow the [Rqwatch 1.8.4 Upgrade Guide](https://github.com/bilias/rqwatch/blob/master/docs/UPGRADE_1.8_plus.md) to get the latest 1.8.x code
- Follow the [1.8.x DB MIGRATION GUIDE](https://github.com/bilias/rqwatch/blob/master/docs/DB_MIGRATION_1.8.md) to perform the database migrations of 1.8.x

**Perform the 1.8.x database migrations** in order to be able to update to 2.x version.

### Upgrade to the latest 2.x version
- Follow the [Rqwatch 2.x Upgrade Guide](https://github.com/bilias/rqwatch/blob/master/docs/UPDATE_2_plus.md) to get the latest code
- Follow [2.x DB UPDATE Guide](https://github.com/bilias/rqwatch/blob/master/docs/DB_UPDATE_2_plus.md)

The two 2.1.1 migrations are applied by the same `db:migrate` run.

## Changes

- Admin notifications:
  `$admin_notification_rcpt` (comma-separated) receives every quarantined mail at or below
  `$notification_score`, regardless of user settings.
  Only mails arriving after it is set are included.
  Retry window: `$admin_notification_days` (default 3).
- Global default for user notifications: `$user_notifications_default`.
  Users can choose Default / Yes / No; an explicit choice always wins.
- Skipped notifications (high score, blacklisted, disabled, no recipient) are now final and never retried.
  Searchable via "Notification skipped (0/1)".
- Detail page shows why a mail was not notified, and an admin-only "Admin notified" row.
- Show the pending-migration warning on every admin page, not only All/Today/Search
- Add configurable username label on login page (`$login_username_label`)
- Count and show DNS cache entries in Search page
- Make Database verifyMigrationSchema check REQUIRED Migrations
- Record failed (if we can) for a failed migration
- Dead code removal
- Don't exit and instead fail requests on Router
- Negative DNS cache TTL 3600

## Behaviour changes

- `$notification_days` default changed from 30 to 7 (now a retry window only).
  Set it in `config.local.php` to keep the old value.
- `user:add -d` removed: use `--no-notifications` (or `--notifications`).
- The first `cron:notifications -m` after upgrading marks previously skipped mails as final. This is a one-time catch-up.

## Fixes
- Fix All page paginator links
- Fix TEXT notification/release mail, invert virus info. HTML version was correct

v2.1.1 should be considered as a stable release

**Full Changelog**: https://github.com/bilias/rqwatch/compare/v2.1.0...v2.1.1
