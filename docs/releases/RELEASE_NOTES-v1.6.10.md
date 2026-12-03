# Update instructions
`git pull`

`composer dump-autoload` will be needed if you have run it in the past

# Changes
- Return 401 for authentication failures
Fixed https://github.com/bilias/rqwatch/issues/4
- Enforce LDAP version 3
Fixed https://github.com/bilias/rqwatch/issues/3
- Add db indexes (https://github.com/bilias/rqwatch/blob/v1.6.10/contrib/updates/01-db-update-2026-01-23)
- Increase rspamd stat timeout
- Show statistics for users toggle
- Wrap applyUserScope filters as one WHERE in DB (bug)
- Fix error on empty result set (bug)

**Full Changelog**: https://github.com/bilias/rqwatch/compare/v1.6.9...v1.6.10
