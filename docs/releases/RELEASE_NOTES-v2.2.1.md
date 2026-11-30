# WARNING
Rqwatch 2.x+ contains updates to the database schema.

**Upgrade is only supported from 1.8.4 and 2.x**.

# Upgrade

## From 2.x
- When upgrading across several releases, first follow the **From 2.x** steps of each release in between,
  oldest first.
- **Before deploying**, check `.env` and Rspamd's `metadata_exporter.conf` for published
  secrets. Rqwatch now refuses to start while a key it reads holds a `CHANGE_ME_` placeholder
  or one of the example values shipped before v1.8.4, and names the key:
  ```
  grep -nE 'CHANGE_ME_|1vkUSBLf|fnPsTu6p|1k5X73kl|jPaEFfhP|BBfXqlWk|wLwVOWBw|v47o7uz9|itzWMXZa' \
    .env /etc/rspamd/local.d/metadata_exporter.conf
  ```
  Change `RSPAMD_API_PASS` in `.env` and `metadata_exporter.conf` together, and a database or
  Redis password on the server too. A key Rqwatch does not read is not checked
  (see [.env Configuration file](https://github.com/bilias/rqwatch/blob/master/docs/CONFIGURE.md#env-configuration-file)).
- **Before deploying**, if `OPENIDC_TRUSTED_HOSTS` is set in `.env`, rewrite each host name
  as an origin, `http(s)://host` or `http(s)://host:port`. The web interface refuses to start
  on a bare host name and names the entries to fix:
  ```
  # before
  OPENIDC_TRUSTED_HOSTS="rqwatch,rqwatch.internal.example.com"
  # after
  OPENIDC_TRUSTED_HOSTS="https://rqwatch,https://rqwatch.internal.example.com"
  ```
  The default port (443 for https, 80 for http) need not be written: `https://rqwatch` and
  `https://rqwatch:443` are the same. If users browse Rqwatch on another port, list that
  origin too, including `WEB_HOST`'s own (e.g. `https://rqwatch.example.com:8443`).
- Follow the [Rqwatch Upgrade Guide](https://github.com/bilias/rqwatch/blob/master/docs/UPGRADE.md) to get the latest code
- In distributed mode update every server. An older web server shows a partly failed release, made through
  an updated server's API, as a failed release. See **Behaviour changes**.
- **Recommended**: run the cron jobs as the `rqwatch` user instead of root. Change the user in
  `/etc/cron.d/rqwatch` (as in `contrib/cron`) and give the files root may have created back to
  `rqwatch`, once:
  ```
  chown -R rqwatch:rqwatch /var/www/html/rqwatch/logs /var/www/html/rqwatch/tmp /var/www/html/rqwatch/web/maps
  ```
  See [Cron jobs](https://github.com/bilias/rqwatch/blob/master/docs/CONFIGURE.md#cron-jobs).
- Copy the four `contrib/rspamd/lua.local.d/rqwatch_*_from_rcpt_to_*.lua` rules to Rspamd's `lua.local.d`
  on each mail server and reload Rspamd. See **Security**: a personal whitelist/blacklist entry no longer
  decides for the other recipients of a message.
- Optional: in Rspamd's `local.d/multimap.conf`, write each Rqwatch map as
  `map = { url = "http://..."; watch_interval = 300; }`, as `contrib/rspamd/local.d/multimap.conf` has them now.
  Rspamd then checks the maps every 5 minutes, whatever its `map_watch_interval`
  (see [Basic Maps](https://github.com/bilias/rqwatch/blob/master/docs/CONFIGURE.md#basic-maps)).
- Optional: add `php_admin_flag[display_errors] = off` to the PHP-FPM pool, as in
  [INSTALL](https://github.com/bilias/rqwatch/blob/master/docs/INSTALL.md). It covers a PHP error before Rqwatch runs.
## From 1.8.x

1. **Upgrade to the latest 1.8.x version first**
   - Follow the [Rqwatch 1.8.4 Upgrade Guide](https://github.com/bilias/rqwatch/blob/master/docs/UPGRADE_1.8_plus.md) to get the latest 1.8.x code
   - Follow the [1.8.x DB MIGRATION GUIDE](https://github.com/bilias/rqwatch/blob/master/docs/DB_MIGRATION_1.8.md) to perform the database migrations of 1.8.x

   **Perform the 1.8.x database migrations** in order to be able to update to 2.x version.

2. **Upgrade to the latest 2.x version**
   - Follow the [Rqwatch 2.x Upgrade Guide](https://github.com/bilias/rqwatch/blob/master/docs/UPDATE_2_plus.md) to get the latest code
   - Follow [2.x DB UPDATE Guide](https://github.com/bilias/rqwatch/blob/master/docs/DB_UPDATE_2_plus.md)

   The same `db:migrate` run applies every 2.x migration up to this release.\
   Then follow the **From 2.x** steps of the [2.1.2](https://github.com/bilias/rqwatch/blob/master/docs/releases/RELEASE_NOTES-v2.1.2.md#from-2x)
   and [2.2.0](https://github.com/bilias/rqwatch/blob/master/docs/releases/RELEASE_NOTES-v2.2.0.md#from-2x) release notes, in that order, and the ones above.

# Security
- Secrets that were published in `.env-example` or `contrib/` (the `CHANGE_ME_` placeholders,
  and the example values shipped before v1.8.4, still in the git history) are refused at boot
  where Rqwatch reads them. Before, only the importer and mail APIs refused `CHANGE_ME_`, and
  an install that kept a pre-1.8.4 example password still accepted it.
- OIDC: the port of a trusted host name came unchecked from the request's `Host` header into
  the callback and logout URLs sent to the IdP (which still had to accept them). Origins must
  now match in scheme, host and port, and the URLs are built on the `.env` origin, not on the request's.
- Attachments: a download carries the mail's Content-Type only when it is a plain type/subtype, else `application/octet-stream`.
- Pages are sent with `Cache-Control: no-store`. Before, the default `no-cache, private` let the browser
  keep a page with mail data on disk and show it again with Back after a logout.
- An idle timeout removed only the username from the session; the admin flag, email and aliases of that
  login stayed until the next one. Nothing read them without the username; they now go with it.
- A mail's Rspamd symbols showed their options to every user. An option can name other recipients of the
  mail, BCC ones too: `FORGED_RECIPIENTS` lists each envelope recipient that is not in To or Cc. Users now
  see the symbols' names and scores only, and can no longer search the symbols. See **Behaviour changes**.
- An attachment could be listed and saved under a file name other than the one mail clients show.
- With `$dns_resolv` on, opening a mail's detail page looked up every name and address in its `Received:`
  lines. A sender can write such a line with a name whose DNS they run, and then sees a query when the mail is
  opened. Those lines are no longer looked up: the mail relays are shown as written. The client's address,
  as Rspamd recorded it (`Received from`), is still resolved. See **Behaviour changes**.
- A user could release one of their quarantined mails to any number of alternate recipients, all in one `To:`
  from `MAILER_FROM`. The limit is 5 now (`$release_alt_max`); admins have none. See **Behaviour changes**.
- A mail made of very many `Content-Type`/`Content-Disposition` headers (over 200,000 of them, their lines
  and parameters together) could keep a request busy for seconds. Such a mail is not parsed: it is imported
  without its headers (logged as a warning, with the qid), stored as usual, and shown as not available.
- Where Rspamd also scans outgoing or relayed mail, the outside recipients of a quarantined mail get a
  notification, which lets them read and release it. Set `$notification_domains` to your domains there: only
  their addresses are notified. It is empty by default, and every recipient is notified as before
  (see [$notification_domains](https://github.com/bilias/rqwatch/blob/master/docs/CONFIGURE.md)).
- Distributed mode: the notice mail of a release made on another server listed every envelope recipient of the
  mail in its `To:` row, to a non-admin too (the others may be BCC). The row is now the message's own `To:` header,
  as the pages show it. See **Behaviour changes**.
- A release to several addresses was one mail with all of them in its `To:`. When an admin released a mail to
  its original recipients they saw each other, those who were BCC on the original too. Each address now gets
  a mail of its own. See **Behaviour changes**.
- A user's personal whitelist or blacklist entry (the `From/RCPT_TO` maps) scored the whole message, for all
  its recipients: a blacklist entry rejected it for the others too, and a whitelist entry let spam through to
  them (with the `MIME From` maps, on a `From:` header the sender writes). The entry is now applied only when
  every recipient of the message has one for the sender. A mail to several recipients, of which only some have
  an entry, is scored as if there were none. Needs the updated Rspamd rules, see **Upgrade**.
- A PHP error is logged and never shown in a page or an API answer: Rqwatch turns `display_errors` off
  for web and API requests, whatever php.ini says. The command line keeps php.ini's setting.
- API credentials in `.env` made only of blanks are refused, as empty ones already were. LDAP logins with a
  blank username or a NUL byte in the password are refused before the directory is asked.
- Components updated, `twig` and `symfony` among them.

# Behaviour changes
- Rqwatch does not start while a secret it reads is a published one. See **Upgrade**.
- `OPENIDC_TRUSTED_HOSTS` takes origins instead of host names. See **Upgrade** and
  [OPENIDC_TRUSTED_HOSTS](https://github.com/bilias/rqwatch/blob/master/docs/CONFIGURE.md#openid-connect-settings).
- `WEB_HOST` and `WEB_HOST_NOTIFICATIONS` are trusted with `WEB_SCHEME` and its default port only.
- LDAP: .env LDAP_TIMEOUT (5 seconds by default)
- The mail APIs answer 422 for a mail that is not found (was 400).
- A search takes at most 20 filters at once; one more is refused with a message until a filter is removed.
  Set `$search_filters_max` in `config.local.php` for another limit, up to 100
  (see [$search_filters_max](https://github.com/bilias/rqwatch/blob/master/docs/CONFIGURE.md)).
- Users' email addresses are stored and used in lower case. An existing address is normalized when the user is
  next saved or logs in.
- `cron:updatemapfiles` exits with failure when a map file could not be written, `cron:cleanupdb` when it refuses an unsafe `DATABASE_DAYS`.
- `contrib/cron` runs the cron jobs as `rqwatch` instead of root. See **Upgrade**.
- `Mail Relays` in the detail page shows each relay's name as its `Received:` line gives it (the name beside
  the address, else the HELO name), not its reverse DNS name, and no longer lists a relay whose line has a
  name but no address.
- Users (non-admins) can release a mail to at most 5 alternate recipients at once. Set `$release_alt_max`
  in `config.local.php` for another limit, `null` for none as before
  (see [$release_alt_max](https://github.com/bilias/rqwatch/blob/master/docs/CONFIGURE.md)).
- The `To:` row of the release notice (the mail a released message is attached to) shows the message's own
  `To:` header (`MIME To` on the pages), not its envelope recipients.
- A mail released to several addresses is sent to each in a mail of its own, with the released message attached
  to each. If the mail server refuses some of the addresses, the others still get it and the mail counts as
  released: the page says, as a warning, who got it and who did not (`released to 2 of 3 addresses`), and the
  log has the same. In distributed mode update every server: the release API answers such a release with 207
  and the two lists, which an older web server shows as a failed release.
- The `To:` row of the notification mails shows the message's own `To:` header too (it was the notified
  address, and for admins the envelope recipients). The admin notification has the envelope recipients in a new
  `RCPT To:` row, next to `MAIL From:`.
- While an admin is logged in as a user (`Login as`), every log line of those requests carries
  `"impersonated_by":"<admin>"` in its context, in the log file and in syslog. Until now only the line of
  the switch itself named the admin, and what was done afterwards read as the user's own.
- Users (non-admins) see a mail's Rspamd symbols without their options, and have no `Rspamd symbols` search
  filter. Set `$show_user_rspamd_symbols = 'all';` in `config.local.php` for the old behaviour, `'none'` to hide
  the symbols from users altogether
  (see [$show_user_rspamd_symbols](https://github.com/bilias/rqwatch/blob/master/docs/CONFIGURE.md)).
- The mail page shows the `Fuzzy` row to admins, as the detail page does: whether the mail is learned, its hits,
  and the learn, unlearn and add weight actions.

# Bug fixes
- OpenID Connect logout did not sign out at the provider (broken in v2.2.0)
- With sessions in Redis and no `IDLE_TIMEOUT`, no session was stored and nobody could log in
- With Redis sessions, the request after a login could arrive before the session was stored
- Passwords set in user edit and profile are trimmed, as the login does
- A map change whose map file could not be written was reported as failed, though it was saved
- Users whose stored email had capitals could not add or edit map entries for their own address
- A user's page listed the viewing admin's aliases
- The search page failed (error 500) once a session held more than 100 search filters, until the next login.
  See **Behaviour changes**
- LDAP: a server failure counted as a failed login. It is now told to the user and not counted by the login throttle
- `url` map entries with an IP host are stored as Rspamd reads them: a host canonical and without brackets,
  a full URL with its IP canonical (an IPv6 one in brackets)
- Opening a stored mail whose file did not end with a newline added one to the file. A stored mail is no
  longer written to
- LDAP/OpenID Connect: a user added to or removed from `LDAP_ADMINS`/`OPENIDC_ADMINS` after their first login
  kept the old admin flag in the database (the login itself was right). The users list showed it, and map
  entries "created by an admin" went by it. The flag is now written at each login
- A mail stored on the local server with more parts than the mail parser reads (over 300, or nested too deep)
  could not be opened. It opens, and the page says that the parts after them are not shown

**Full Changelog**: https://github.com/bilias/rqwatch/compare/v2.2.0...v2.2.1
