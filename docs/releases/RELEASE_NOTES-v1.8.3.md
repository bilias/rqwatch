# WARNING
Rqwatch 1.8+ contains updates to the database schema.

# Upgrade
If you're upgrading from 1.6.x, you should first follow [Rspamd metadata_exporter multipart formatter](https://github.com/bilias/rqwatch/blob/master/docs/UPDATE_1.7_plus.md#rspamd-metadata_exporter-multipart-formatter)

Follow the [Rqwatch-1.8 UPDATE GUIDE](https://github.com/bilias/rqwatch/blob/master/docs/UPDATE_1.8_plus.md) to update.

# Next Major Version Warning
In next major version Rqwatch we will start to dropping old columns from the DB in order to implement performance updates.

Please **perform the Database migrations** in order to be able to update to the next version when it is available.

Version 1.8+ will keep a compatibility/legacy interface but this will be probably be removed in the next major version.

# New Features
- Performance improvements on multiple pages
- Implement Migration Subsystem
- New DB migration for created_day in mail_logs
- New DB migration for mail_log_data (headers, symbols, fuzzy_hashes)
- New DB migration id_action_index
- Implement App Registry
- Implement MailLogWriter to be used by the API Importer
- Admin and log warnings for pending migrations
- Verify DB schema in system bootstrap. Exit if there is an error
- Extended MigrationStatus
- Legacy/Dual/Split Writes depending on Migration status

v1.8.3 should be considered as a stable release

**Full Changelog**: https://github.com/bilias/rqwatch/compare/v1.7.4...v1.8.3
