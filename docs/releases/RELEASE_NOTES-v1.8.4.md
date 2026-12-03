# Upgrade
Follow [How to upgrade](https://github.com/bilias/rqwatch/blob/master/docs/UPGRADE_NOTES.md#how-to-upgrade).

# Next Major Version Warning
In next major version Rqwatch we will start to dropping old columns from the DB in order to implement performance updates.

Please **perform the Database migrations** in order to be able to update to the next version when it is available.

Version 1.8+ will keep a compatibility/legacy interface but this will be probably be removed in the next major version.

# New Features
- Add responsive hamburger menu and fixed menu widths
- Implement CacheInterface and RedisCache
- Make use of RedisCache in SessionManager, Config and rspamd statistics
- Add Quarantine chart
- Disable DNS if needed from config
- Cache DNS queries in Redis
- Restrict inline attachment preview to safe MIME types
- Prune invalid/ and unknown/ empty dirs inside quarantine
- CSRF protection on GET methods
- CSRF-validated POST user delete
- JS filtering in views
- Enable PKCE in OpenIDC by default
- OIDC OPENIDC_REQUIRE_VERIFIED_EMAIL, OPENIDC_DEBUG_CLAIMS, OPENIDC_PREFERRED_USERNAME_ATTR
- Add Twig cache for compiled templates
- Login Throttling per IP (+admin page)
- Implement getters for URLs instead of initUrls() and initMapUrls()
- Guard for public routes misconfigurations
- Password-less quarantine access from notification mails
- CronCleanupDb in batches to limit memory usage

# Changes
- Deprecate RedisFactory
- One notification mail per recipient and not per mail
- Migrations cleanups
- Correct stats in search page when filters in place
- Faster search results
- ip created_day migration
- various fixes and improvements

v1.8.4 should be considered as a stable release

**Full Changelog**: https://github.com/bilias/rqwatch/compare/v1.8.3...v1.8.4
