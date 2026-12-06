# WARNING
PHP 8.3 is no longer supported or tested (it still runs for now). Use PHP 8.4.\
PHP 8.5 is also CI tested.

# Upgrade
Follow [How to upgrade](https://github.com/bilias/rqwatch/blob/master/docs/UPGRADE_NOTES.md#how-to-upgrade).

# New
- Upgrade tool, `bin/upgrade.php`: upgrades to the latest release, or follows master. It shows the
  **Before upgrading** steps and asks whether they are done, checks that PHP has what the new
  version needs before changing anything, installs the dependencies, runs the database migrations
  and ends with the **After upgrading** steps.
  - `--check` shows what it would do, and changes nothing.
  - `-y` answers the question, and `-q` prints nothing unless the upgrade fails: for cron.
  - `--to=vX.Y.Z` stops at an earlier release; `--to=master` moves a release install onto master.
- One upgrade page: `docs/UPGRADE.md` is merged into
  [UPGRADE_NOTES.md](https://github.com/bilias/rqwatch/blob/master/docs/UPGRADE_NOTES.md).

# Security
- Actions that change something are POST forms with the CSRF token in the form body, no longer
  links with the token in the URL, where it could end up in logs, browser history or a Referer.
- The quarantine link pages of notification mails (redeem, view, release) carry their CSRF token
  in the form body too. No CSRF token is read from a URL any more.
- A `.env` that does not parse put the text where parsing stopped in the log, and that text
  could be part of a password. The log now names only the error, the line and the key.
- Alias add showed a database error, with its SQL, on the page. The error now goes to the log,
  and the page says only that it failed.
- As an extra safeguard, every log line is masked for secrets: the passwords and secrets of
  `.env`, a URL's password and `Authorization` credentials.

# Behaviour changes
- Redis: after a Redis error, the next call connects again.

# Changes
- The PHP `ctype` extension is required (included in most PHP builds).
- `symfony/expression-language` and `symfony/password-hasher` are no longer required.
- Code reorganized into smaller classes, unused CSS rules and template classes removed.

# Bug fixes
- Log settings of config.local.php (`$LOG_FILE`, `$LOG_FILE_LEVEL`, `$LOG_SYSLOG_LEVEL`, `$LOG_SYSLOG_FACILITY`, `$LOG_SYSLOG_PREFIX`) were ignored; Rqwatch logged with the defaults.

**Full Changelog**: https://github.com/bilias/rqwatch/compare/v2.2.1...v2.2.2
