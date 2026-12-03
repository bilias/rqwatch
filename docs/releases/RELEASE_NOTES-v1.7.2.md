# WARNING
Rqwatch 1.7+ requires Rspamd 3.14.2+ and contains important performance optimizations.

There is also a **change in the DB schema** and upgrade must be done is steps.

You should first follow [this](https://github.com/bilias/rqwatch/blob/master/docs/UPDATE_1.7_plus.md)

# Changes
- Implement OpenID Connect Authentication
- Implement RP Initiated Logout for OpenIDC
- Support multiple mail attrs from LDAP
- Show mail aliases in user profile (bug)
- Use new helper methods in login()

v.1.7.2 should be considered as a stable release

**Full Changelog**: https://github.com/bilias/rqwatch/compare/v1.7.1...v1.7.2
