# WARNING
PHP 8.3 is no longer supported or tested (it still runs for now). Use PHP 8.4.\
PHP 8.5 is also CI tested.

# Upgrade
Follow [How to upgrade](https://github.com/bilias/rqwatch/blob/master/docs/UPGRADE_NOTES.md#how-to-upgrade).
Nothing to change in `.env` or the config files.

# New
- Fuzzy list: sort by learned date, number of hits or last hit, from the column headers.

# Security
- Dependencies updated with their security fixes, `guzzlehttp/guzzle` among them.
- More passwords, tokens and other secrets are kept out of PHP stack traces.
- OpenID Connect: the provider's logout button is shown only when its `end_session_endpoint`
  is an http(s) URL.
- Flash messages show URLs as plain text, not as links.

# Bug fixes
- A mail body with bytes its charset cannot decode was shown empty. It is now shown, with
  those bytes replaced (`php-mime-mail-parser` 11).
- Fuzzy search: a search for `0` lost its text on the next pages.

**Full Changelog**: https://github.com/bilias/rqwatch/compare/v2.2.2...v2.2.3
