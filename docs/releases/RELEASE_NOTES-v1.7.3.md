# WARNING
Rqwatch 1.7+ requires Rspamd 3.14.2+ and contains important performance optimizations.

There is also a **change in the DB schema** and upgrade must be done is steps.

You should first follow [this](https://github.com/bilias/rqwatch/blob/master/docs/UPDATE_1.7_plus.md)

# Changes
- OPENIDC improvements
- Support OPENIDC_RP_INITIATED_LOGOUT in .env
- Get dynamic aliases from multivalued LDAP mail attr
- Support LDAP mail alias from alternative attribute.\
 Add LDAP_MAIL_ALIAS_ATTR in .env
- Fixed typo in .env LDAP_SN_ATTR_FALLBAK -> LDAP_SN_ATTR_FALLBACK
- Log session id in login/logout information
- Stricter checking in LDAP methods

v.1.7.3 should be considered as a stable release

**Full Changelog**: https://github.com/bilias/rqwatch/compare/v1.7.2...v1.7.3
