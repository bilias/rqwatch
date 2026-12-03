# WARNING
Rqwatch 1.7+ requires Rspamd 3.14.2+ and contains important performance optimizations.

There is also a **change in the DB schema** and upgrade must be done is steps.

You should first follow [this](https://github.com/bilias/rqwatch/blob/master/docs/UPDATE_1.7_plus.md) if you're upgrading from 1.6.x

# New Features
- Add LDAP_MAIL_ATTR_MULTIVALUE to control multi value mail attribute
- New config values show_mail_reports and show_user_mail_reports
- New config values show_unfiltered_mail_reports and show_unfiltered_user_mail_reports
- Don't show reports to users with empty search filters
- New config values show_unfiltered_mail_stats and show_unfiltered_user_mail_stats
- Don't show stats to users with empty search filters
- Add quick today filter in search
- Clean up database CLI tool
- Initial Charts support

# Changes
- Better filter handling via session
- Various re-factorings
- Deprecate MAILLOGS_TABLE and MAIL_RECIPIENTS_TABLE from .env

v.1.7.4 should be considered as a stable release

**Full Changelog**: https://github.com/bilias/rqwatch/compare/v1.7.3...v1.7.4
