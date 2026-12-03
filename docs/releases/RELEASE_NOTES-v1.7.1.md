# WARNING
Rqwatch 1.7+ requires Rspamd 3.14.2+ and contains important performance optimizations.

There is also a **change in the DB schema** and upgrade must be done is steps.

You should first follow [this](https://github.com/bilias/rqwatch/blob/master/docs/UPDATE_1.7_plus.md)

# Changes
- Security updates for components
- MAIL_RECIPIENTS_UPDATE optimizations
- Update rspamd metadata_exporter to use the multipart formatter
- Fix bug in custom maps
- Fix wrong foreign key reference in db-init.sql
- Normalize mail to UTF8
- Sandbox in iframe only and not whole page
- Prevent XSS from quarantined raw mails
- Verify redirect url
- Escape ldap search filter
- Limit notification scan by days
- Use mail_log_recipients for mail notifications
- Prune empty directories from Quarantine
- Add CGIPassAuth On
- Check subject before mb_decode_mimeheader

v.1.7.1 should be considered as a stable release

**Full Changelog**: https://github.com/bilias/rqwatch/compare/v1.7.0...v1.7.1
