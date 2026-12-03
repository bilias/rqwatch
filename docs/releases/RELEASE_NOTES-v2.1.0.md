# WARNING
Rqwatch 2.x+ contains updates to the database schema.

**Upgrade is only supported from 1.8.4 release**.

# Upgrade

## Upgrade to the latest 1.8.x version first
- Follow the [Rqwatch 1.8.4 Upgrade Guide](https://github.com/bilias/rqwatch/blob/master/docs/UPGRADE_1.8_plus.md) to get the latest 1.8.x code
- Follow the [1.8.x DB MIGRATION GUIDE](https://github.com/bilias/rqwatch/blob/master/docs/DB_MIGRATION_1.8.md) to perform the database migrations of 1.8.x

**Perform the 1.8.x database migrations** in order to be able to update to 2.x version.

## Upgrade to the latest 2.x version
- Follow the [Rqwatch 2.x Upgrade Guide](https://github.com/bilias/rqwatch/blob/master/docs/UPDATE_2_plus.md) to get the latest code
- Follow [2.x DB UPDATE Guide](https://github.com/bilias/rqwatch/blob/master/docs/DB_UPDATE_2_plus.md)

## Breaking changes
- Required migrations are enforced at boot. If any is not recorded as completed, the web interface and the API answer **503** until it is. The `db:migrate*` commands stay available so the migrations can be completed; the cron commands do not.
- Deprecated columns and index removal.
- **`api/metadata_importer.php` is removed.** Use  `api/metadata_importer_multipart.php`
- **`api/get_map.php` is removed.** It had been disabled since the first public release; map files are served by the web server.
- **`headers`, `symbols` and `fuzzy_hashes` are gone from `mail_logs`** and live in `mail_log_data`. Anything reading those columns directly needs updating.
- **`server` is admin-only** in reports and in the search filter dropdown.
- **Recipient reports group on `mail_log_recipients`**, so counts are per recipient rather than per mail. The links are retitled *Top Mail Recipients*.

## New Features
- Failed imports are spooled to Redis and replayed by `cron:import_spool`, so mail metadata survives a database outage, a refused write or a Galera certification conflict instead of being lost
- Degraded-mode boot: the importer keeps accepting and spooling mail while the database is unreachable. Requires REDIS to be enabled.
- REGEXP search filters are validated before they reach the session
- Map entries are cleaned up when a user or an alias is deleted, and entries an admin created for other addresses are transferred rather than destroyed

## Changes
- Quarantine notifications for an address held by several users are suppressed only when **every** holder has opted out; previously an arbitrary holder decided
- An admin can no longer delete their own account
- Deleting a user removes their own map entries and transfers the rest to the admin performing the deletion; deleting an alias removes that user's entries for that address
- Recipients compatibility layer removed; `mail_log_recipients` is the only source for recipients
- `created_day` is enforced; the legacy `created_at` query paths are gone
- `MetadataImporterApi`, `GetMapApi` and `MapGeneric` removed, along with their templates and routes
- Logging and error-handling improvements
- Search page degrades instead of breaking when the statistics query fails
- Boot failures answer 503 instead of 200; crons exit non-zero
- The quarantine file is purged when the `mail_logs` insert fails
- QID included in RFC822 parse errors
- CSS fixes
- Dependency upgrades, dead code removal and assorted fixes

v2.1.0 should be considered as a stable release

**Full Changelog**: https://github.com/bilias/rqwatch/compare/v1.8.4...v2.1.0
