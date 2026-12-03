# WARNING
Rqwatch 1.7+ requires Rspamd 3.14.2+ and contains important performance optimizations.

There is also a **change in the DB schema** and upgrade must be done is steps.

# Update instructions
You should first follow [MAIL_RECIPIENTS_UPDATE](https://github.com/bilias/rqwatch/blob/master/docs/MAIL_RECIPIENTS_UPDATE.md)
in order to **update your database prior upgrading Rqwatch** code and migrate data to the new mail recipients table.

# Rspamd metadata_exporter multipart formatter
According to [Rspamd](https://docs.rspamd.com/modules/metadata_exporter/#settings-http-backend)
the `meta_headers` has been deprecated in 3.14.2
We  switched Rqwatch to use the new `multipart` formatter instead of the `default` one.

See [metadata_exporter.conf](https://github.com/bilias/rqwatch/blob/master/contrib/rspamd/local.d/metadata_exporter.conf) for configuration updates:
- Comment out `meta_headers`
- Use `formatter = "multipart";` instead of `formatter = "default";`
- Update `url` to enable the new API on Rqwatch which is
`/api/metadata_importer_multipart.php` instead of `/api/metadata_importer.php` which is still available for backwards compatibility.

# Changes
- Day queries optimizations
- Refactor deleteDirectory() for quarantine delete
- Use hash_equals for username/password checking to mitigate timing attacks
- Created MetadataImporterMultipartApi for new multipart formatter of metadata exporter
- Faster performance for some queries
- Update storage of raw mail to be used my legacy and multipart formatter
- Update CLI tools to use mail_log_recipients table
- Update MailLogServices to use mail_log_recipients table for (much) better performance
- Create MigrateMailRecipients cli tool
- Modify MetadataImporterApi.php to write to mail_log_recipients table
- Create mail_log_recipients table

**Full Changelog**: https://github.com/bilias/rqwatch/compare/v1.6.10...v1.7.0
