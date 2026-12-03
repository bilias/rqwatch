# WARNING
PHP 8.4 is now the default PHP version; 8.3 and 8.5 are also supported.\
The documented MariaDB version is now 10.6 or later.

# Upgrade
Follow [How to upgrade](https://github.com/bilias/rqwatch/blob/master/docs/UPGRADE_NOTES.md#how-to-upgrade).

# New Features
- **Map hits**: Rqwatch records which maps and map entries matched each mail, from its Rspamd symbols.
  See [Map Hits](https://github.com/bilias/rqwatch/blob/master/docs/CONFIGURE.md#map-hits).
  - Map hits report (Maps > Map hits, admin): mails per map today, in 7 and 31 days, last hit,
    idle maps, and the recorded symbols no map is linked to. Each count opens its mails.
  - Map outcome (admin): a map's mails per action, released and notified, with a 31-day chart
    of hits per day. Linked from the report and from each map page.
  - Hits and Last hit per entry on map, search and all-entries pages, an idle entries filter,
    and the mails of each entry. Users see these for their personal maps.
  - The mail detail page links each symbol to its map and map entry.
  - `db:map_hits_backfill` records the hits of past mail from its stored symbols.
- **Top Viruses** report under Search (admin): the virus names of the search's mails today,
  yesterday, in the last 7 and the last 31 days, each count linked to its mails, with
  antivirus scan failures (`*_FAIL` symbols) listed apart. It applies the search filters
  except Date, which it shows as "(ignored)". Rqwatch now records each mail's antivirus
  symbols and virus names at import, in `mail_log_viruses`.
- **Top Rspamd Symbols** and **Top Local and Mapped Symbols** reports under Search:
  symbols of the newest `$max_items` mails of the search, per action, with links to the mails.
  Without filters they read the last 7 days.
- Custom maps have a **Rspamd Symbols** field; built-in maps use `$map_symbols`.
- `$local_symbol_patterns`, `$whitelist_symbol_patterns` and `$blacklist_symbol_patterns`
  set which symbols are shown as `[map]`, whitelisted and blacklisted.
- Search filters: Map hit, Local symbol, Fuzzy hit and Virus; week and month quick filters.
- Fuzzy: each hit count links to its mails; sort by last hit.
- Reports: by month, a daily bar chart, hostname and GeoIP country in the top IP report.
- Mail detail: homoglyphs marked in Subject and MIME From; embedded (cid:) images shown;
  DSN report parts open as text.

# Behaviour changes
- Added .env and config validators that fail application early on boot if required
  config vars are missing or wrong
- Login throttle: a successful login no longer resets the failure counter.\
  Busy shared NAT addresses may need `LOGIN_IPS_WHITELIST`
- Whitelist and blacklist symbols must now end in `_WL`/`_WHITELIST` or `_BL`/`_BLACKLIST`
  (patterns `RQWATCH_*_WL` etc.). Before, the suffix could be followed by more text
  (`RQWATCH_X_BLOCK` counted as blacklisted). This also applies to the notification
  blacklist checks (`-b`/`-B`).
- Symbols linked to a map are shown as `[map]` even without the `RQWATCH_`/`LOCAL_` prefix.
- A search stopped by `DB_WEB_MAX_STATEMENT_TIME` returns to the search page with a message
  instead of a "Query error" page.
- The Top Actions report links each action to its mails.
- A stored mail is read (mail page, `get_mail` API, fuzzy learn) only when its path is a file
  under `QUARANTINE_DIR`, as release and quarantine cleanup already required. If you moved the
  quarantine, see [QUARANTINE_DIR](https://github.com/bilias/rqwatch/blob/master/docs/CONFIGURE.md#quarantine-settings).
- Add Content-Security-Policy, Permissions-Policy, COOP and CORP headers
- Mail preview: remote images, fonts and stylesheets in quarantined HTML are blocked
- CSP: script-src 'self', no inline script or event handler runs
- CSP: style-src 'self'; inline styles are allowed only on the mail preview pages (mail view,
  notification-link view)
- Mail preview: a mail's `<link>` and `<meta>` are made inert
- Go to message accepts Postfix long queue IDs (letters and digits, 6 to 30 characters)
- `cron:quarantine -d` marks a mail of this server not stored when its quarantine directory
  is already gone, instead of keeping it stored and logging a warning on every run
- `cron:quarantine -d -p` also removes mail directories past `QUARANTINE_DAYS` that no mail row names
- Sessions end when the account, its email or its login provider changes. LDAP/OIDC admin
  status follows `*_ADMINS` on every request. Login as rotates the session id.
- The database session time zone follows PHP's.

# Fixes
- Quarantine: Postfix reuses short queue IDs, and a second mail with the same queue ID on
  the same day overwrote the first mail's stored file. The first mail's page, download and
  release then showed the second mail, usually another recipient's. Each mail now gets its
  own directory; for mails stored before this release, see the check in the
  [Upgrade notes](https://github.com/bilias/rqwatch/blob/master/docs/UPGRADE_NOTES.md#v220)
- Upgrades from <=2.0 to 2.1.2 whose `db:migrate_drop_mail_log_columns` failed with error 1846 can now re-run it
- Long values without spaces (e.g. a regexp) wrap inside Active Filters
- Mail text and 8-bit headers in a missing or wrong charset are decoded instead of shown
  as `?`. The new `$mail_fallback_charset` (default `Windows-1252`) sets the charset
  tried last.
- A mail without an action caused an error on mail lists and detail
- Rspamd stats failed on an unset `RSPAMD_CONTROLLER_PASS` or a non-JSON reply
- Notification mails: a line break in the Subject, From or To (an encoded header) could add
  lines of the sender's own, such as a fake release link, to the plain-text part

# Changes
- multimap.conf: drop `prefilter` (ignored since rspamd 3.3)
- Require Symfony 7.4 (LTS) for all components
- PHP 8.5 support

**Full Changelog**: https://github.com/bilias/rqwatch/compare/v2.1.2...v2.2.0
