# CHANGELOG

## Master Dev Branch

## Version v2.2.3 - Released: 2026-12-21

### 2026-12-21
- Security: update components

### 2026-12-17
- Security: update guzzlehttp/guzzle

### 2026-12-16
- Security: update components
- Security: more passwords, tokens and other secrets are kept out of PHP stack traces
- php-mime-mail-parser 11: a mail body with bytes its charset cannot decode is shown with those bytes replaced, not empty

### 2026-12-11
- OpenID Connect: the provider's logout button is shown only when its end_session_endpoint is an http(s) URL
- Fuzzy search: a search for 0 keeps its text on the next pages
- Fuzzy list: sort by learned date, number of hits or last hit, ascending or descending, from the column headers

### 2026-12-07
- Flash messages show URLs as plain text, not as links

## Version v2.2.2 - Released: 2026-12-06

### 2026-12-06
- bin/upgrade.php -y answers the Before upgrading question; -q prints nothing unless the run fails
- bin/upgrade.php: quiet unless a command fails, or -v; db:migrate lists the migrations it applied

### 2026-12-05
- bin/upgrade.php checks the PHP requirements of the new version before the code changes
- bin/upgrade.php runs composer with its own PHP
- bin/upgrade.php: an older copy takes master's and runs it; --to=master moves a release install onto master
- bin/upgrade.php refuses upgrade notes it cannot read, and a stale unfinished-upgrade record

### 2026-12-04
- docs: one upgrade page, docs/UPGRADE.md merged into docs/UPGRADE_NOTES.md
- composer release: the release commit's edits (VERSION, CHANGELOG, upgrade notes, docs)

### 2026-12-03
- Fix: the log settings of config.local.php (`$LOG_FILE`, `$LOG_FILE_LEVEL`, `$LOG_SYSLOG_LEVEL`, `$LOG_SYSLOG_FACILITY`, `$LOG_SYSLOG_PREFIX`) were ignored; Rqwatch logged with the defaults
- bin/upgrade.php upgrades to the latest release, or master; it asks first when there are Before upgrading steps
- bin/upgrade.php --check: shows what an upgrade to the latest release, or to master, would do
- Redis: after a Redis error the next call connects again and asks Sentinel for the master
- Redis: a command refused with READONLY (a failover) is sent once more on a new connection

### 2026-12-02
- Dependabot: a release is proposed once it is a week old
- composer workflow-lint, actionlint, zizmor offline and CI zizmor
- CSS: remove rules no page uses
- Templates: remove classes no rule styles
- composer luacheck, the Rspamd Lua rules
- Move search filters from FormHelper to SearchFilters
- Move the mail CSS classes from Helper to MailClasses
- Move getCustomMapConfigs from MapService to MapInventory
- Move the import_spool switch from MailLogSpool to Config
- Router injects through RoutedController, not Controller
- Move the Twig environment from ViewController to ViewEnvironment
- MailerService takes its Twig
- cron:notifications builds one Twig per send loop
- MapForms picks a map's form; no forms in MapInventory

### 2026-12-01
- PHP 8.3 is no longer supported or tested (it still runs for now); use PHP 8.4 or 8.5
- Security: Logout, Login as and fuzzy Learn/Add weight/Unlearn are POST forms with CSRF
- OpenID Connect: the "log out from the provider" link on the login page is a button (a POST form)
- Security: map entry Enable/Disable, Delete and Delete All Entries, and custom map Delete,
  are POST forms with CSRF
- Security: alias Delete, login throttle Clear, Reload Config and Flush DNS are POST forms with CSRF
- Security: the quarantine link pages (redeem, view, release) carry their CSRF token in the form body,
  not the URL; no CSRF token is read from a URL any more

## Version v2.2.1 - Released: 2026-11-30

### 2026-11-30
- Fix: with sessions in Redis and no `IDLE_TIMEOUT`, no session was stored and nobody could log in
- Fix: admin user edit refuses a password of `0` instead of ignoring it and saying the user was updated
- Fix: the search page failed (error 500) once a session held more than 100 search filters;
  config `$search_filters_max` (default 20), one more filter is refused with a message

### 2026-11-29
- Security: pages are sent with `Cache-Control: no-store`
- Security: an idle timeout removes the whole login from the session
- Security: a PHP error is logged and never shown in a page or an API answer
- Security: users (non-admins) see a mail's Rspamd symbols by name and score only,
  without their options, and no longer have the `Rspamd symbols` search filter
- Security: an attachment could be listed and saved under another file name
- Security: the detail page no longer looks up (DNS) the names and addresses of a mail's `Received:` lines
- Security: a user can release a mail to at most 5 alternate recipients at once
- Security: a mail with more `Content-Type`/`Content-Disposition` headers than a mail has
  (over 200,000 of them, their lines and parameters together) is not parsed
- Security: config `$notification_domains`, the domains whose addresses get notifications
- Security: the `To:` row of the release mail is the message's own `To:` header
- Security: a mail released to several addresses is sent to each in a mail of its own
- Release: when the mail server refuses some of the addresses, the page says who got the mail and who did not
- Security: a personal whitelist/blacklist entry is applied only when every recipient of the message has one
  (new `contrib/rspamd/lua.local.d/rqwatch_*_from_rcpt_to_*.lua`)
- Rspamd: those rules, and contrib's `multimap.conf`, check their maps every 5 minutes (`watch_interval`), as
  `contrib/maps-htaccess` allows
- Notifications: the `To:` row is the message's own `To:` header
- Fix: opening a stored mail whose file does not end with a newline added one to the file
- Fix: LDAP/OpenID Connect: a user's admin flag in the database follows `LDAP_ADMINS`/`OPENIDC_ADMINS` at each login
- Login as: while an admin is logged in as a user, every log line of those requests names the admin too
- contrib/cron: the cron jobs run as the `rqwatch` user instead of root
- Fix: a mail stored on the local server with more parts than the mail parser reads
  (over 300, or nested too deep) could not be opened
- Mail parser warnings are logged with the mail's qid

### 2026-11-28
- Security: an attachment is downloaded with the mail's Content-Type only when it is a plain type/subtype, else as application/octet-stream
- Fix: sessions are saved before the response is sent; with Redis sessions the next request could arrive before the login was stored
- Fix: a map change and its activity log are saved together; a map file that cannot be written no longer reports the saved change as failed
- Fix: OIDC: a username or email claim of blanks denies the login (a blank username was an error 500)
- Fix: database errors in map entry delete/toggle and custom map add show a message instead of an error 500;
  a failed user edit no longer shows the database's own error

### 2026-11-27
- Fix: OpenID Connect logout signs out at the provider again (broken in v2.2.0)
- Fix: passwords set in user edit and profile are trimmed, as the login does
- Fix: a user's page listed the viewing admin's aliases
- cron:updatemapfiles and cron:cleanupdb exit with failure when a map file is not written or DATABASE_DAYS is unsafe
- Mail APIs answer 422 for a mail that is not found (was 400)
- Users' email addresses are stored and used in lower case; existing addresses are normalized when the user is next saved or logs in
- Fix: users whose stored email had capitals could not add or edit map entries for their own address
- LDAP: a server failure is no failed login
- LDAP: .env LDAP_TIMEOUT (5 seconds by default)
- OpenIDConnectAuth: Client through an OidcClient
- LdapAuth: LDAP calls through an LdapDirectory

### 2026-11-26
- mail page: fuzzy row for admins, shared with the detail page
- maps: url map entries with an IP host are stored as rspamd reads them: a host canonical and
  without brackets, a full URL with its IP canonical (an IPv6 one in brackets)
- Fix: get_mail.php answered a non-numeric mail id with an error 500 instead of a 400
- Importer: the "Message saved/spooled" reply now declares its charset (`text/plain; charset=UTF-8`), like the other APIs
- Security: API credentials in `.env` made only of blanks are refused at the first request, as empty ones already were
- Security: LDAP logins with a blank username or a NUL byte in the password are refused before the directory is asked
- Security: Components update

### 2026-11-25
- Security: refuse published secrets at boot. A `CHANGE_ME_` placeholder, or an example value
  `.env-example` and `contrib/` shipped before v1.8.4 (still in the git history), in `DB_PASS`,
  the API, controller, LDAP and OIDC secrets or the `REDIS_DSN`/`MAILER_DSN` password stops
  Rqwatch where that key is read. The APIs and the mail API client also refuse the old values,
  not only `CHANGE_ME_`
- OIDC: `OPENIDC_TRUSTED_HOSTS` takes origins (`https://host`, `https://host:8443`) instead of
  host names. Scheme, host and port must match; the port was ignored, and the request's `Host`
  port went into the callback and logout URLs. They are now built on the `.env` origin, not on
  the request's. A bare host name stops the web interface at boot

### 2026-11-24
- Security: Update twig/twig

### 2026-11-17
- Mail detail: the dot marking an invisible character is drawn in CSS, so copied text has neither the dot nor the character

### 2026-11-13
- Fix: MIME From shows the header's first real address, not a fragment the mail parser makes of a quoted name with a comma
- Fix: a map entry added from a mail takes the MIME From address from the mail parser, not the first email-shaped text in the header

## Version v2.2.0 - Released: 2026-11-13

### 2026-11-13
- Notification mails: a line break in the Subject, From or To (an encoded header) could add
  lines of the sender's own, such as a fake release link, to the plain-text part
- Show rspamd's soft reject (greylisting, rate limits) as temporarily rejected

### 2026-11-12
- PHP 8.4 is the default now in INSTALL.md
- PHP 8.5 support
- QA gate: PHPStan level 10 and Psalm level 1

### 2026-11-10
- Fix: map hits lost for symbols named with digits only
- Fix: a mail without an action caused an error on mail lists and detail

### 2026-11-09
- Added .env and config validators that fail application early on boot if required
  config vars are missing or wrong
- Quarantine: a mail whose queue ID is already in that day's quarantine gets its own
  directory (`<qid>-<uniqid>`). Postfix reuses short queue IDs, and a second mail with the
  same ID overwrote the first one's file, so the first mail showed the second one
- cron:quarantine: a mail of this server whose quarantine directory is already gone is
  marked not stored instead of staying stored and logging a warning on every run
- cron:quarantine -p: remove mail directories past retention that no row names
- Go to message: accepts Postfix long queue IDs (letters and digits, 6 to 30 characters)
- Docs: enable Postfix long queue IDs (`enable_long_queue_ids = yes`)

### 2026-11-08
- Fix: Rspamd stats on an unset `RSPAMD_CONTROLLER_PASS` or a non-JSON reply

### 2026-11-07
- LDAP: an attribute with options (`LDAP_SN_ATTR="sn;lang-en"`) is read as such. The options
  were stripped, so the primary setting read the plain attribute (the fallback's value) and the
  language tag never took effect. Attribute names now match case-insensitively

### 2026-11-05
- CSP: script-src 'self', no inline script or event handler runs. Page behaviour (confirm
  dialogs, Show/Hide toggles, charts, release form, menu, notification-link landing) moved
  to the new web/js/rqwatch.js; the chart config is a JSON data block
- CSP: style-src 'self'; inline styles are allowed only on the mail preview pages (mail view,
  notification-link view), as quarantined HTML is styled inline. Template style attributes
  moved to style.css
- Mail preview: a mail's `<link>` and `<meta>` are made inert. CSP does not cover resource
  hints: a `<link rel="preconnect">` made the browser resolve the sender's hostname as soon
  as the preview opened (a DNS-level read receipt)
- Add COOP and CORP headers

### 2026-11-04
- Add Content-Security-Policy and Permissions-Policy headers
- Mail preview: remote images, fonts and stylesheets in quarantined HTML are blocked in every
  browser (the preview inherits the page's CSP; the iframe's own csp attribute is Chromium-only)
- Mail preview: embedded (cid:) images are shown

### 2026-11-03
- Psalm 7

### 2026-11-02
- Require Symfony 7.4 (LTS) for all components

### 2026-10-31
- Read a stored mail only from a file under QUARANTINE_DIR (get_mail, mail view, fuzzy learn, as release)
- Discard viruses even from whitelisted senders (`force_actions.conf`, Rspamd 4.2.3+)

### 2026-10-30
- Importer: decode unencoded 8-bit headers with the declared charset, then `$mail_fallback_charset`

### 2026-10-29
- End sessions on account, email or provider change; LDAP/OIDC admin status follows `*_ADMINS` per request
- Login as rotates the session id
- Database session time zone follows PHP's
- CI: rspamd import integration tests
- QA: rspamd metadata export -> importer end-to-end test (rspamd:4 + MariaDB via Podman)
- Login throttle: a successful login no longer resets the failure counter

### 2026-10-28
- CI: Add data-scoping tests against MariaDB
- CI: Add route access and middleware security tests
- CI: add daily composer audit workflow
- CI: add Opengrep job with signature-verified binary
- Add Opengrep checks
- Fix normalizeToUtf8 charset fallback; new `$mail_fallback_charset`
- Add `OPENIDC_TRUSTED_HOSTS`
- Add psalm, phpstan checks

### 2026-10-27
- Search: Add Map hit search filter
- Search: Add Local symbol search filter
- Search: Add Fuzzy hit search filter
- Search: Add Virus search filter

### 2026-10-26
- Reports: add reports by month
- Reports: bar chart of total, stored and size per day on date/day
- Reports: hostname and GeoIP country in the top IP report
- Reports: hide Hostname column when dns_resolv is off
- Fuzzy: each hit count links to the mails that hit the learned mail.
  Run `php bin/cli.php db:migrate` (or `db:migrate_mail_log_fuzzy_hits_mails`) to create
  the new `mail_log_fuzzy_hits` table and link the existing hits

### 2026-10-21
- Mark homoglyphs in Subject and MIME FROM address

### 2026-10-20
- Add sort by last hit in Fuzzy
- Mail detail: open DSN report parts as text
- Add quick filters for week and month in search
- Top Viruses report (admin): the virus names of the search's mails today,
  yesterday, in the last 7 and the last 31 days, with antivirus scan failures listed apart.
  Run `php bin/cli.php db:migrate` (or `db:migrate_mail_log_viruses`) to create and fill
  the new `mail_log_viruses` table; the report link appears once it has completed.
  Each count links to its mails; Date filters are ignored (shown as "(ignored)")
- Migration: mail_log_viruses table with batched backfill from stored symbols

### 2026-10-19
- Rspamd stats: cache a total failure briefly, fetch the servers concurrently
- Map hits: Rqwatch records which maps and map entries matched each mail.
  Run `php bin/cli.php db:migrate` (or `db:migrate_map_hits`), link the custom maps to
  their Rspamd symbols (new Rspamd Symbols field; built-in maps use `$map_symbols`),
  then `php bin/cli.php db:map_hits_backfill -r -a` for past mail.
  See docs/CONFIGURE.md#map-hits
- Map hits report (admin): mails per map today, in 7 and 31 days, last hit, idle maps;
  per map outcome by action, released and notified, with a 31-day trend chart
- Hits and Last hit per map entry, idle entries filter and the mails of each entry;
  users see these for their personal maps
- Mail detail page links each symbol to its map and map entry
- Top Rspamd Symbols and Top Local and Mapped Symbols reports, per action,
  with links to the mails
- A search stopped by `DB_WEB_MAX_STATEMENT_TIME` shows a message instead of an error
- Top Actions report links each action to its mails
- Wrap long values in Active Filters

### 2026-10-17
- Configurable local, whitelist and blacklist symbol patterns
- Map symbols config for built-in maps

### 2026-10-14
- Update components
- Add bars with percentages in the Quarantine charts
- Show active filters in reports and results pages

## Version v2.1.2 - Released: 2026-10-13

### 2026-10-13
- Cache DNS timeouts and SERVFAIL for 60s ($dns_resolv_redis_fail_cache_ttl)
  instead of the negative TTL
- Login Throttle on /64 for IPv6 clients
- Deny CHANGE_ME_ mock password usage: the importer and mail APIs refuse a
  CHANGE_ME_ placeholder in RSPAMD_API_PASS or MAIL_API_PASS
- OIDC: don't fail the login page when end_session_endpoint is unavailable
- Release: refuse when the stored original is missing instead of sending the
  notice without it

### 2026-10-12
- Check MAILER_DSN and MAILER_FROM on the node that sends the release
- Add the release form to the mail page, shared with the detail page
- Fix release dropping alternate recipients and failing for multi-recipient mail via API
- Fix password-less release in distributed mode: the mail's own server sends it
- Password-less release is refused with a message while MAILER_FROM is empty
- Log every release (file and syslog) on the web node with user, client IP and sending node
- Skip user and admin notifications for mails with virus matching the
  Antivirus No Notify map ($notification_skip_virus_map; the map is created by db:migrate)
- Notification links carry the token in the URL fragment (/notify#<token>), so it
  never reaches web or proxy logs; opening a link requires JavaScript. Links in
  notifications sent before this change no longer work: users log in instead.
- Notification mails say when a link can be used only once
- Make notification links one-time by default, configurable by $notification_links_one_time
- Password-less access expires after $notification_links_idle_minutes (default 10) idle
- Trade the emailed quarantine token for a session-bound handle on landing
- Notification link pages send Cache-Control: no-store and Referrer-Policy: no-referrer
- Require the current password to change it; end other sessions on change
- SEC FIX: sessions kept a user's aliases and admin rights from login time,
  so removed aliases or admin changes only took effect after logout. A user's
  sessions now end when an alias of theirs is deleted or an admin changes
  their username, email, password, admin flag or auth provider, and when the
  user is deleted. Run `php bin/cli.php db:migrate_session_version`
  (instant; no one is logged out); until then behaviour is unchanged.
- Fix: Sender-controlled attachment filename can make attachment-open requests fail
- Mail Relays: parse only real Received: headers, extract Postfix, Exim, IPv6
  and folded IPs, cap DNS lookups per details page
- No login delay on unmatched routes, blocked IPs or empty credentials

### 2026-10-11
- SEC FIX: non-admins could see, and with USER_CAN_DEL_ADMIN_MAP_ENTRIES
  delete/toggle, other users' map entries for a shared address (alias or
  email). Users now see only their own entries and, with
  USER_CAN_SEE_ADMIN_MAP_ENTRIES, entries created by an admin.
- Add quota for user personal map entries: default 1000 per user per map
  (set $USER_MAP_MAX_ENTRIES = 0 in config.local.php to keep unlimited)
- contrib: force_actions.conf discards viruses even from whitelisted senders
  Add it to existing installs
- SEC FIX: Restrict users seeing other user's map. Map entry edit, delete
  and toggle looked the entry up by id alone, so a non-admin could open,
  delete or toggle any user's entry by changing the id in the URL.
  Entries are now scoped to the map and to the user's own entries.
- SEC FIX: non-admins see only their own envelope recipients now.
  Prior this they could read BCC addresses
- SEC FIX: login takes the same time for unknown, local and externally
  provisioned (LDAP/OIDC) users, so usernames cannot be enumerated by timing
- SEC FIX: CR/LF in logged values is neutralised so log lines cannot be
  forged; the importer accepts only alphanumeric QIDs
- SEC FIX: logout link requires a CSRF token
- Don't show the absolute quarantine path to non-admins
- Importer: repair malformed Rspamd symbols (logged) instead of failing
- Whitelisted mail is green only when the whitelist won, not on a forced reject/discard

### 2026-10-10
- SEC FIX: Update Apache rqwatch.conf. Protect /maps location. Map files
  (whitelists, personal map entries) were readable by anyone.
  Add the <Location /maps> block to existing installs
- Migration: indexed ever_stored column on mail_logs
- Fix PTR and A lookups when the DNS answer starts with a CNAME (RFC 2317)
- Authorization: redirect home instead of a blank page without a session

### 2026-10-09
- Web: cap each statement (DB_WEB_MAX_STATEMENT_TIME, default 30s) so a
  runaway search query fails fast
- Fuzzy: show which learned mail a mail matched
- cron:notifications: -B sends blacklisted mails at any score
- Fuzzy page: search by QID, learned by, server or hash prefix
- Fuzzy search: include mails sharing a hash with a matching QID
- Searches (fuzzy, aliases, users, maps): results are a plain GET page, so Back
  and refresh work and paging keeps the search
- Map search: fix result pages after the first
- Alias and user search: allow partial addresses (e.g. @domain)
- Search: refresh or Back after adding a filter no longer adds it again

### 2026-10-08
- Add support for Rspamd Fuzzy Learning
- Fuzzy: show learned mails sharing a hash, warn on duplicate learns
- Fuzzy: add weight to a learned mail
- Fuzzy: add hit counters
- Fuzzy: cron:fuzzy_cleanup cli
- Fuzzy: mark mails with a local fuzzy hit in listings
- Fix detail page and listings failing on mails without IP or subject
- Main menu: hamburger at 1400px
- GetMail API client: refuse redirects, mention API_ENABLE
- Release API client: refuse redirects, accept only the API's reply

### 2026-10-07
- Quarantine per month page

### 2026-10-06
- Store IP map entries in canonical form
- Allow IPv6 networks and verify IPs in IP maps
- Make chart bars in Quarantine page clickable

## Version v2.1.1 - Released: 2026-10-05

### 2026-10-05
- Admin notifications: $admin_notification_rcpt gets every quarantined mail at or below
  $notification_score, regardless of user settings
- Add AdminNotified migration
- $notification_days changed from 30 -> 7
- Skipped notifications (high score, blacklisted, disabled or no recipient)
  are now final (notified = NULL), never retried, and searchable via "Notification skipped (0/1)"
- Added default notification setting in config for all users ($user_notifications_default)
- cli user:add removed -d option. Use --notifications|--no-notifications
- Add UserNotificationsDefault migration

### 2026-10-03
- Add configurable username label on login page
- Fix All page paginator links

### 2026-09-17
- Count DNS cache entries

### 2026-09-15
- Use Model consts for Database schema verification
- Make Database verifyMigrationSchema check REQUIRED Migrations

### 2026-09-14
- Record failed (if we can) for a failed migration
- Dead code removal
- Don't exit and instead fail requests on Router
- Negative DNS cache TTL 3600
- Fix TEXT notification/release mail, invert virus info. HTML version was correct

## Version v2.1.0 - Released: 2026-09-14

### 2026-09-14
- First update map_activity_logs in db then map file
- Update map activity logs timestamp when entry is deleted from user/alias delete
- Notifications for an alias held by several users are only suppressed when all of them have opted out

### 2026-09-12
- Fix map entry cleanup when a user alias is deleted
- Map and alias user constraints migration (20260912_map_user_constraints)
- Log the acting admin on user and alias deletion
- Reassign map entries on user delete
- An admin can no longer delete their own account

### 2026-09-11
- Gate server search field for non-admin users
- Recipient reports count per recipient; non-admins see only their own addresses
- Reports and search filter for recipients now use mail_log_recipients
- Remove recipients compatibility layer
- Remove deprecated twigs
- Remove deprecated GetMapApi
- Remove deprecated MapGeneric
- Drop deprecated indexes from mail_logs table

### 2026-09-10
- Upgrade components
- Validate REGEXP filters
- Fix search page for headers and symbols
- Add default collation and charset in AppConfig
- Fix charts position
- Create day migration enforced. Remove legacy path
- Show QID in RFC822 parse errors for mime address decoding
- Add import_spool config option to disable spooling

### 2026-09-09
- Spool failed mails even if DB is unavailable
- Spool failed imports to Redis, replayed by cron:import_spool

### 2026-09-08
- Purge the quarantine file when the mail_logs insert fails
- Deprecate and remove MetadataImporterApi
- MailLogWriter refactoring
- db:optimize_table for mail_logs table optimization after columns drop
- db:migrate_drop_mail_log_columns migration
- Drop headers, symbols, fuzzy_hashes from mail_logs table

### 2026-09-07
- ID_ACTION_INDEX Migration no longer REQUIRED

## Version v1.8.4 - Released: 2026-09-07

### 2026-09-07
- CronCleanupDb in batches to limit memory usage
- Correct stats in search page when filters in place
- ip created_day migration

### 2026-09-06
- Faster search results
- Migrations cleanups

### 2026-09-04
- Password-less quarantine access from notification mails
- One notification mail per recipient
- Guard for public routes misconfigurations
- Implement getters for URLs instead of initUrls() and initMapUrls()

### 2026-09-02
- Login Throttling admin page
- Login Throttling per IP
- Add Twig cache for compiled templates

### 2026-09-01
- OIDC OPENIDC_REQUIRE_VERIFIED_EMAIL, OPENIDC_DEBUG_CLAIMS, OPENIDC_PREFERRED_USERNAME_ATTR
- Don't allow admin account takeover by external auth
- Enable PKCE in OpenIDC by default
- JS filtering in views
- CSRF protection on GET methods
- CSRF-validated POST user delete
- iframe protection in html quarantined mail view
- More checks in updateMapFile()
- Rotate session id after login and use_strict_mode in sessions
- store_raw_mail() checks
- Prune invalid/ and unknown/ empty dirs inside quarantine

### 2026-08-31
- Prevent timing attacks in db password_verify
- Add security headers
- Restrict inline attachment preview to safe MIME types
- Protect for file traversal via qid
- Add DNS Flush in search page
- Cache DNS queries in Redis
- Disable DNS if needed from config
- Use mikepultz/netdns2 for DNS resolution
- Typo in mail_log_data table creation

### 2026-08-25
- Add Quarantine chart

### 2026-08-07
- Deprecate RedisFactory
- Make use of RedisCache in SessionManager, Config and rspamd statistics
- Implement RedisCache
- Implement CacheInterface
- Add responsive hamburger menu and fixed menu widths

## Version v1.8.3 - Released: 2026-08-06

### 2026-08-06
- Catch Serialization failure deadlock in MetadataImporterMultipartApi
- Optimizations in search and All pages
- Optimizations by created_day
- Added id action Index Migration

### 2026-08-05
- DB schema verifications related to migrations
- Warm MigrationStatus cache in Kernel

## Version v1.8.2 - Released: 2026-08-04

### 2026-08-04
- Migrations Subsystem

### 2026-08-03
- Admin and log warnings for pending migrations
- Verify DB schema inside Kernel. Exit if there is error
- Extended MigrationStatus
- Legacy/Dual/Split Writes depending on Migration status

### 2026-08-01
- Added application service registry (App::)
 for centralized access to shared services
- Use App logger in SessionManager, Auth Providers and Helper

### 2026-07-31
- Migrations Repository
- Migration Classes
- Migration Status
- New DB migration for created_day in mail_logs
- New DB migration for mail_log_data (headers, symbols, fuzzy_hashes)
- New MailLogData Model
- Full Migration CLI tool
- New MailLogWriter for Import

### 2026-07-29
- Initial DB Migrations

## Version v1.7.4 - Released: 2026-07-29

### 2026-07-29
- Deprecate MAILLOGS_TABLE and MAIL_RECIPIENTS_TABLE from .env

### 2026-07-28
- Kernel.php in app/Core
- RouteName.php, Router.php in app/Core/Routing
- config/routes.php in app/Core/Routing/Routes.php as class
- AppConfig in app/Configuration
- Config in app/Configuration
- config/db.php in app/Configuration/Database.php as class
- app/Utils/UrlHelper.php in app/Core/Routing/UrlBuilder.php

### 2026-07-24
- Better filter handling via session
- Initial Charts support via Chart.js

### 2026-07-21
- Add Upgrade doc
- Clean up database CLI tool

### 2026-07-20
- Add sorted reports by number of mails stored
- Add quick today filter in search
- Show user stats even without filter by default
- Show user stats and reports by default
- Don't show stats to users with empty search filters.\
 New config values show_unfiltered_mail_stats and show_unfiltered_user_mail_stats

### 2026-07-18
- Don't show reports to users with empty search filters.\
 New config values show_unfiltered_mail_reports and show_unfiltered_user_mail_reports
- Don't show reports to users if mail reports are disabled.\
 New config values show_mail_reports and show_user_mail_reports

### 2026-07-13
- Add LDAP_MAIL_ATTR_MULTIVALUE to control multi value mail attribute

## Version v1.7.3 - Released: 2026-07-13

### 2026-07-12
- Strict checking in LDAP methods
- Support LDAP mail alias from alternative attribute.\
  Added new .env LDAP_MAIL_ALIAS_ATTR
- Fixed typo in .env LDAP_SN_ATTR_FALLBAK -> LDAP_SN_ATTR_FALLBACK

### 2026-07-11
- Log session id in login/logout information
- Get dynamic aliases from multivalued LDAP mail attr
- OPENIDC improvements

### 2026-07-10
- Cover logout when loginAs and OPENIDC

### 2026-07-09
- Provide link for OIDC logout to user after logout from Rqwatch
  if OPENIDC_RP_INITIATED_LOGOUT is false
- Redirect back to Rqwatch after manual OIDC logout

## Version v1.7.2 - Released: 2026-07-09

### 2026-07-08
- Allow multiple mail attrs in LDAP authenticate
- Implement RP Initiated Logout for OpenIDC

### 2026-07-07
- Show mail aliases in user profile
- Use new helper methods in login()
- Implement OpenID Connect Authentication

## Version v1.7.1 - Released: 2026-07-08

### 2026-06-02
- Updates for components
- Security updates for components

### 2026-05-27
- Sort maps by key

### 2026-05-22
- MAIL_RECIPIENTS_UPDATE optimizations
- Update rspamd metadata_exporter to use the multipart formatter
- Update MAIL_RECIPIENTS_UPDATE.md
- Updated components (SECURITY)

### 2026-05-04
- Add debug to exceptions in MailLogService

### 2026-04-30
- Fix bug in custom maps. Don't unset the pattern

### 2026-04-29
- Fix wrong foreign key reference in db-init.sql

### 2026-04-15
- Normalize mail to UTF8

### 2026-03-18
- Sandbox in iframe only and not whole page

### 2026-03-11
- Prevent XSS from quarantined raw mails
- Verify redirect url
- Escape ldap search filter
- Update composer.lock
- Update illuminate to 12.54
- Update symfony to 7.4

### 2026-02-26
- Limit notification scan by days
- Use mail_log_recipients for mail notifications

### 2026-02-25
- Prune empty directories from Quarantine

### 2026-02-18
- Remove unused vars

### 2026-02-13
- Add CGIPassAuth On
- Check subject before mb_decode_mimeheader

## Version v1.7.0 - Released: 2026-02-11
Warning, schema change. See docs/MAIL_RECIPIENTS_UPDATE.md

### 2026-02-11
- Day queries optimizations
- Refactor deleteDirectory() for quarantine delete
- Use hash_equals for username/password checking to mitigate timing attacks

### 2026-02-11
- Created MetadataImporterMultipartApi for new multipart formatter of metadata exporter
- Faster performance for some queries
- Update storage of raw mail to be used my legacy and multipart formatter

### 2026-02-10
- Update CLI tools to use mail_log_recipients table
- Update MailLogServices to use mail_log_recipients table for (much) better performance
- Create MigrateMailRecipients cli tool

### 2026-02-09
- Modify MetadataImporterApi.php to write to mail_log_recipients table
- Create mail_log_recipients table

## Version v1.6.10 - Released: 2026-02-10

### 2026-02-09
- Return 401 for authentication failures
Fixed https://github.com/bilias/rqwatch/issues/4
- Enforce LDAP version 3
Fixed https://github.com/bilias/rqwatch/issues/3

### 2026-01-23
- Add db indexes (contrib/updates/01-db-update-2026-01-23.sql)

### 2026-01-22
- Increase rspamd stat timeout

### 2025-11-18
- Show statistics for users toggle
- Wrap applyUserScope filters as one WHERE in DB (bug)
- Fix error on empty result set (bug)

## Version v1.6.9 - Released: 2025-11-28

### 2025-11-20
- Use FIND_IN_SET in applyUserScope() for faster results
- Rename Controler.php -> Controller.php (`composer dump-autoload` might needed)
- FormFactoryInterface returns FormInterface, not Form
- Router refactoring

### 2025-11-19
- Create Kernel.php and use it in web
- Add DB_CONFIG_PATH and ROUTER_PATH ROUTES_PATH REDIS_CONFIG_KEY REDIS_CONFIG_CACHE_TTL
  in AppConfig
- Add ext-iconv in composer
- Update symfony (security)
- Log IP in login

### 2025-11-18
- Add noindex tag
- Percentages in Total records
- Totals in Mails per day
- Mails per day and by quantity/volume

### 2025-11-13
- remove app_config.php
- Use AppConfig in ViewController globals
- Move some config defaults to AppConfig
- Move middlewares inside routes

### 2025-11-12
- Move app_config to AppConfig
- Routing updates
- Created app_config.php

## Version v1.6.8 - Released: 2025-11-10

### 2025-11-06
- Install instructions for Ubuntu 24
- TextType instead of EmailType in Mail Aliases username
- Add missing user_id for maps_combined in contrib

### 2025-11-05
- Add missing array definition for data in forms create
- Add missing array definition for options in forms create
- Save deleted search filter

### 2025-10-31
- Catch and log GeoIP problem
- Update config defaults
- Use check_virus_from_all in model instead of twig call
- Number format in maps and reports
- Number format in quarantine
- Track composer.lock in git
- Update all components to latest versions
- Update illuminate components to v12.36.1
- Update symfony components to v7.3.5
- Better error handling for Remote API 403 permission denied
- Catch MAIL_API_USER or MAIL_API_PASS not set
- Show login form error
- Catch error when rspamd stat connection fails (Unauthorized)

### 2025-10-30
- Let paginator not fetch everything (less memory)
- Increase php memory limit to handle 10K entries
- Color on mapped entry
- Show MIME From instead of Mail From on main mail logs pages

### 2025-10-29
- Fallback to smtp mail from incase mime from in empty in metadata_export
- Enforce background so raw mail does not override it

### 2025-10-27
- Remove WEB_BASE from api calls to remote MAIL API
- Rename WEB_API to MAIL_API

### 2025-10-23
- Log IP on failed logins
- Allow logo change from config
- Use UserService userExists() and userAdd() in UserController
- Add user:add CLI
- Add userAdd() in UserService
- Add userExists() in UserService

### 2025-10-22
- Updated documentation
- Prepare for public release
- Added screenshots
- Created INSTALL.md
- Created CONFIGURE.md
- Check DB connection in bootstrap
- Fixed typos in db-init.sql

### 2025-10-21
- Added top reports by Volume

## Version v1.6.7 - Released: 2025-10-20

### 2025-10-20
- Tagged v1.6.7
- Github release

### 2025-10-16
- Update Custom Map Config
- Update Map entry

### 2025-10-14
- Dynamic results after top reports
- Add report for mails per date
- Map cache control with expires
- Store has_virus mails no matter the action

### 2025-10-12
- Show config cache TTL
- Reload config from gui (before redis expire)

## Version v1.6.6 - Released: 2025-10-10

### 2025-10-10
- Changed Mail ID -> Mail Queue ID
- Number formatting
- Add actions and has_virus in search stats
- Allow search users by name
- Add validation user, aliases search

### 2025-10-09
- Search aliases
- Search users

### 2025-10-08
- Add reports by domain
- showStats should not use full MailLogs results but counters only

### 2025-10-07
- Top Reports in search
- Respect DB limits in mail_logs. Truncate fields exceeding and log
- Clean invalid UTF-8 characters in headers

### 2025-10-03
- Increase subject size
- Show search form if no entry found
- Move Login as user in user info

### 2025-10-02
- Login as user
- Implemented unsetSessionVars() and moved clearSession in Controller
- Fix bug in map delete redirect
- Fix bug in search 'does not contain'

### 2025-10-01
- Delete all entries from map
- Don't add map entry if already exists
- Handle multi line entries in add custom map entry
- Add missing updated_at from custom map search

## Version v1.6.5 - Released: 2025-10-01

### 2025-10-01
- Implement setSessionVars() and call it upon login
- Add Totals in rspamd stats
- Add Message-ID in mail_logs

### 2025-09-30
- Fix a bug where getIsAdmin() is not enough on initUrls() and make default login page to be day and not all
- Fix mail release when rcpt_to contains more than one mail
- Fix notifications and release when rcpt_to contains more than one mail

### 2025-09-29
- Add link for map file in map

### 2025-09-25
- Disable notifications for high scored spam

### 2025-09-24
- Hide/show rspamd stats
- Enable/Disable rspamd stats
- Add sn/givenName fallback for LDAP
- Mention personal white/black list in notification mail
- Add warning about links in html
- Show both textBody and htmlBody when viewing mail

### 2025-09-24
- Increase rcpt_to/mime_to size in mail_logs db
- Add more logging in MetadataImporterApi
- Catch exception in MetadataImporterApi (failsafe)

## Version v1.6.4 - Released: 2025-09-24

### 2025-09-24
- Updated illuminate to v12.31.1
- Updated symfony to v7.3.3
- Use initMapUrls instead of initUrls and local generates
- Move initMapUrls in MapController

### 2025-09-23
- Add search map entry
- Misc changes. mostly view formatting

### 2025-09-22
- Add map link in manage custom maps
- Change color for mails matching rqwatch map
- Allow insert of disabled entries, detect #comments
- Enable/Disable map entries
- Allow dash and parentheses in labels in custom maps
- Case insensitive match for whitelists/blacklists

### 2025-09-19
- Moved some predefined maps to MapCustom
- Deprecated MapGeneric. Moved to MapCustom
- Support insert of multiple entries in custom maps
- Fix bug in map entry delete

## Version v1.6.3 - Released: 2025-09-18

### 2025-09-18
- Custom Maps

## Version v1.6.2 - Released: 2025-09-17

### 2025-09-11
- Log remote user reading mail
- Log remote user releasing mail
- Javascript on release form
- Add Virus name in mail notifications

### 2025-09-05
- Minor fixes

### 2025-09-04
- Moved config loading internals out of bootstrap
- Refresh config in redis in app version changes
- Added logo image

### 2025-08-04
- Added Body E-mail links blacklist
- Added Body Host URL links blacklist
- Added Body Full URL links blacklist

## Version v1.6.1 - Released: 2025-08-01

### 2025-08-01
- Added user option to disable notifications for quarantined mails

### 2025-07-31
- Added Mail/MIME From Blacklist/Whitelist
- Redis cache for Rspamd stats

### 2025-07-30
- Limited show all Paginator
- Added Rspamd statistics for all servers

## Version v1.6.0 - Released: 2025-07-29

### 2025-07-29
- Added CLI tool to update Map Files if needed
- Added MIME From/Rcpt To Whitelist/Blacklist links in detail view
- Added SMTP From/Rcpt To Whitelist/Blacklist links in detail view
- Added MIME From Whitelist/Blacklist links in detail view
- Added SMTP From Whitelist/Blacklist links in detail view
- Added IP Whitelist/Blacklist links in detail view

## Version v1.5.0 - Released: 2025-07-18

### 2025-07-18
- Added Generic Maps with custom field (asn, domain, url etc)

### 2025-07-17
- Don't send notifications for blacklisted mails by default
- Added colorcoded for whitelist/blacklist in maillogs

## Version v1.4.0 - Released: 2025-07-16

### 2025-07-16
- Control if user is allowed to show/del user map entries created by admin

### 2025-07-15
- User Map Forms

### 2025-07-14
- WEB_ENABLE/API_ENABLE .env control
- showAllMaps method
- Move API_ACLs to .env
- Rename API credentials
- Rename WEB_API_PATHS in config

## Version v1.3.0 - Released: 2025-07-14

### 2025-07-14
- Deprecated GetMap API, moved to apache static file download
- Maps updateMapActivityLog in Service
- Maps updateMapFile in Service
- Maps add/del entry in Service
- Maps pagination

### 2025-07-11
- Added more maps
- Created Generic Two Field/One Field form map
- Created showMap/addMap/delMap
- Created SmtpFromRcptToWhitelist Map
- Created Map Selector

### 2025-07-10
- Added Maps

## Version v1.2.0 - Released: 2025-07-09

### 2025-07-09
- Clear Quarantine CLI tool
- Logging in Config
- Logging in RedisFactory
- Logging in SessionManager
- Config caching in Redis
- Created RedisFactory
- Moved SessionManager to Core
- Redis Sentinel session support

### 2025-07-08
- Fixed search remove filters
- Disable GeoIP for localhost
- Moved LOG_ from env to config
- Renamed CronCommand to CronNotifications
- Added cli option to show pending notifications (cli cron:notifications)
- Added cli option for notifications for local server only (cli cron:notifications)

## Version v1.0.0 - Released: 2025-07-08

### 2025-07-08
- Version v1.0.0 tag created
- Removed refresh from Users and Alias pages
- Aliases show/add/del
- Get First/Last Name from LDAP and update on login
- Added Mail Aliases

### 2025-07-07
- Implemented GetMailApi
- Move releaseMail to a separate method

### 2025-07-04
- API server TLS verification
- Implemented release via remote API server
- Created ApiClient class
- metadata_importer API refactoring to use MetadataImporterApi class
- mail_release API refactoring to use MailReleaseApi class
- RqwatchAPI base class for API calls

### 2025-07-03
- Initial Mail Release API
- metadata_importer IP ACL
- Auto create LDAP users upon first login
- Added user auth_provider in db
- Added DB user last login timestamp
- Added CLI cron locking
- Paginated Quarantine page
- Add runtime prints in CLI
- Add GeoIP for mail relays, show country
- Add mail relays in detail

### 2025-07-02
- Fixed withPath in paginator
- Unified Logging
- Config refactoring

### 2025-07-01
- Moved config defines to .env and refactored code to use those
- Logging Interface based on Monolog

### 2025-06-30
- Support /subfolder for rqwatch
- User notifications for stored mails via cron command

### 2025-06-28
- Initial cron console command
- Mail Release update

### 2025-06-27
- Added twig template support from mail release
- Initial Mail release from Quarantine/Storage

### 2025-06-26
- Profile page
- Implemented LDAP Authentication
- Implemented Authentication Manager
- Normal users see only their emails. Limit by rcpt_to db field

### 2025-06-25
- Added CHANGELOG and ROADMAP/TODO
- Admin pages
- Added default Middleware Classes for all routes
- Added Authorization Middleware

### 2025-06-24
- Implemented show stored mail
- Implemented open/save attachmentd for stored mail

### 2025-06-23
- Session expiration

### 2025-06-22
- Implemented DB Authentication
- Use http foundation in API instead of custom basic auth

### 2025-06-21
- Added flash messages

### 2025-06-20
- Added Users Model
- Added password hashing
- Added Authentication Middleware

### 2025-06-18
- New Paginator

### 2025-06-17
- Added statistics in search

### 2025-06-16
- Search form

### 2025-06-14
- Code refactoring to MVC
