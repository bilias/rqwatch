# Upgrade notes

What an admin has to change when upgrading Rqwatch: `.env`, `config.local.php`,
Apache, Rspamd, Postfix and cron.\
Newest version first.

What changed in each version, and why, is in its release notes.

## How to upgrade

From 2.x, the upgrade tool does it all:
- shows the **Before upgrading** steps of the versions in between and asks whether they are done
- upgrades
- ends with their **After upgrading** steps.

### Automatic ([Guide](UPGRADE.md#automatic)):
```
git fetch --tags origin
git checkout origin/master -- bin/upgrade.php
php bin/upgrade.php --check
php bin/upgrade.php
```

### By hand:

1. Find the version you run now:
   ```
   git describe --tags
   ```
2. Read the upgrade notes for every version below that is newer than yours,
   up to the one you are installing:\
   [Unreleased](#unreleased) | [v2.2.1](#v221) | [v2.2.0](#v220) | [v2.1.2](#v212) |
   [v2.1.1](#v211) | [v2.1.0](#v210) | [v1.8.4](#v184) | [Older versions](#older-versions)
3. **Before upgrading**: do their Before upgrading steps, oldest version first.
4. **Upgrade**: get the new code with the [manual Upgrade Guide](UPGRADE.md#manual), once.
   Its `db:migrate` applies all database changes at once.\
   Versions [v2.1.0](#v210) and [v1.8.4](#v184) have their own Upgrade guide. Use that instead.\
   From older than 1.8.4, finish the upgrade to [v1.8.4](#v184) first, then go on to 2.x.
5. **After upgrading**: do their After upgrading steps, oldest version first.
6. **Optional**: their Optional steps, after upgrading, if you need them.

In distributed mode, upgrade every server (APIs first).

---

### Unreleased

#### Before upgrading
1. If `config.local.php` sets `$LOG_FILE`, Rqwatch now writes its log there, no longer to
   `logs/rqwatch.log`: make sure the `rqwatch` user can write it, and point Fail2Ban and
   logrotate to it. Rqwatch does not start while it cannot write that file.
2. `$LOG_FILE_LEVEL`, `$LOG_SYSLOG_LEVEL`, `$LOG_SYSLOG_FACILITY` and `$LOG_SYSLOG_PREFIX` in
   `config.local.php` now take effect too: check them.

#### After upgrading
1. **Recommended**: move to PHP 8.4. PHP 8.3 is no longer supported (it still runs for now).
PHP 8.5 is also tested in CI.

---

### [v2.2.1](https://github.com/bilias/rqwatch/releases/tag/v2.2.1)
Released 2026-11-30

#### Before upgrading
1. Replace example passwords and keys. Rqwatch does not start while `.env` or Rspamd's
   `metadata_exporter.conf` still has a `CHANGE_ME_` value or an example value from before
   v1.8.4. The error names the key. Find them with:
   ```
   grep -nE 'CHANGE_ME_|1vkUSBLf|fnPsTu6p|1k5X73kl|jPaEFfhP|BBfXqlWk|wLwVOWBw|v47o7uz9|itzWMXZa' \
     .env /etc/rspamd/local.d/metadata_exporter.conf
   ```
   - `RSPAMD_API_PASS`: change it in `.env` and `metadata_exporter.conf` together.
   - A database or Redis password: change it on that server too.

   See [.env Configuration file](CONFIGURE.md#env-configuration-file).
2. If `.env` sets `OPENIDC_TRUSTED_HOSTS`, add `https://` (or `http://`) to each host name.
   The web interface does not start otherwise.
   ```
   # before
   OPENIDC_TRUSTED_HOSTS="rqwatch,rqwatch.internal.example.com"
   # after
   OPENIDC_TRUSTED_HOSTS="https://rqwatch,https://rqwatch.internal.example.com"
   ```
   If users open Rqwatch on a port other than the default (443 for https, 80 for http),
   list that host with its port too, `WEB_HOST` included: `https://rqwatch.example.com:8443`.

#### After upgrading
1. Copy the four `contrib/rspamd/lua.local.d/rqwatch_*_from_rcpt_to_*.lua` files to Rspamd's
   `lua.local.d` on each mail server, and reload Rspamd. With them, a user's personal whitelist
   or blacklist entry no longer decides for the other recipients of a mail.
2. **Recommended**: run the cron jobs as `rqwatch` instead of root. Change the user in
   `/etc/cron.d/rqwatch` (as in `contrib/cron`), then run once:
   ```
   chown -R rqwatch:rqwatch /var/www/html/rqwatch/logs /var/www/html/rqwatch/tmp /var/www/html/rqwatch/web/maps
   ```
   See [Cron jobs](CONFIGURE.md#cron-jobs).
3. **Recommended** if Rspamd also scans outgoing or relayed mail: set `$notification_domains`
   in `config.local.php` to your own domains. Otherwise outside recipients of a quarantined
   mail are notified too, and can read and release it.

#### Optional
- In Rspamd's `local.d/multimap.conf`, write each Rqwatch map as
  `map = { url = "http://..."; watch_interval = 300; }`, as in `contrib/rspamd/local.d/multimap.conf`.
  Rspamd then checks the maps every 5 minutes. See [Basic Maps](CONFIGURE.md#basic-maps).
- Add `php_admin_flag[display_errors] = off` to the PHP-FPM pool, as in [INSTALL](INSTALL.md#php-fpm).

---

### [v2.2.0](https://github.com/bilias/rqwatch/releases/tag/v2.2.0)
Released 2026-11-13

#### Before upgrading
1. With OpenID Connect: if users open Rqwatch under more than one host name, list the others
   in `OPENIDC_TRUSTED_HOSTS` in `.env`.

#### After upgrading
1. Postfix: enable long queue IDs, which do not repeat, on each mail server.
   See [Postfix](INSTALL.md#postfix).
   ```
   postconf -e enable_long_queue_ids=yes
   postfix reload
   ```
2. Custom maps: in each custom map definition, fill the new **Rspamd Symbols** field with the
   Rspamd symbols that read the map file, composites built on them included.
   Built-in maps use `$map_symbols`, whose defaults match `contrib/`.
3. Record the map hits of past mail (see [Map Hits](CONFIGURE.md#map-hits)):
   ```
   ./bin/cli.php db:map_hits_backfill -r -v      # the last 31 days
   ./bin/cli.php db:map_hits_backfill -r -a -v   # all mail
   ```
   All mail takes long (70-90 minutes for ~860k mails): run it in `tmux` or `screen`.
   It is safe next to live imports and can be re-run. Run it again after changing map symbols.
4. Rspamd: add `priority = "high"` to the virus rule of `force_actions.conf`, as in
   `contrib/rspamd/local.d/force_actions.conf`, so viruses are discarded even from whitelisted
   senders. Needs Rspamd 4.2.3 or later. See [Basic Maps](CONFIGURE.md#basic-maps).
5. Apache: replace the `<Location /api>` and `<Location /maps>` blocks with the `<Directory>`
   blocks of [contrib/apache-rqwatch.conf](../contrib/apache-rqwatch.conf).
6. Apache: add `Header set X-Content-Type-Options "nosniff"`, as in
   [contrib/apache-rqwatch.conf](../contrib/apache-rqwatch.conf).
7. Your own whitelist and blacklist symbols must end in `_WL`/`_WHITELIST` or `_BL`/`_BLACKLIST`.
   A symbol such as `RQWATCH_X_BLOCK` is no longer counted as blacklisted: rename it.
8. If stored mails are outside `QUARANTINE_DIR` (the quarantine was moved), they can no longer
   be opened. See [Quarantine Settings](CONFIGURE.md#quarantine-settings).
9. Find mails that share one quarantine file. Before 2.2.0, two mails with the same queue ID
   could be stored in one file, which holds the last one's message:
   ```
   SELECT server, mail_location, COUNT(*) AS n, GROUP_CONCAT(id ORDER BY id) AS ids, SUM(mail_stored) AS stored
     FROM mail_logs WHERE mail_location IS NOT NULL AND mail_location <> '0'
     GROUP BY server, mail_location HAVING n > 1 AND stored > 0;
   ```
   In each row, keep the mail imported last, normally the highest id (the importer logs
   `<qid> stored in quarantine` and `saved in DB [id: N]`). Mark the others not stored:
   ```
   UPDATE mail_logs SET mail_stored = 0 WHERE id IN (...);
   DELETE FROM mail_log_tokens WHERE mail_log_id IN (...);
   ```

#### Optional
- Apache: add `ServerSignature Off`, `ServerTokens Prod` and `TraceEnable off`.
- If many users log in from one shared (NAT) address, add it to `LOGIN_IPS_WHITELIST` in `.env`:
  a successful login no longer resets the failed-login count.
- `$mail_fallback_charset` in `config.local.php` (default `Windows-1252`): the charset tried for
  mail text with a missing or wrong charset. Set your region's, e.g. `Windows-1253` for Greek.
- In Rspamd's `multimap.conf`, remove `prefilter` (ignored since Rspamd 3.3).

---

### [v2.1.2](https://github.com/bilias/rqwatch/releases/tag/v2.1.2)
Released 2026-10-13

#### Before upgrading
1. Replace `CHANGE_ME_` API passwords in `.env`. Mail import and remote get/release stop
   working until they are changed:
   ```
   grep -nE '^(RSPAMD|MAIL)_API_PASS=CHANGE_ME_' .env
   ```
   Change `RSPAMD_API_PASS` in `.env` and Rspamd's `metadata_exporter.conf` together.
2. If you have a custom map named `rqwatch_virus_no_notify`, set `$notification_skip_virus_map`
   in `config.local.php` to another name. Otherwise `db:migrate` fails.
3. Upgrade at a quiet time. `db:migrate` builds an index on `mail_logs` (about 2 seconds for
   ~860k mails), and under Galera writes stop on the whole cluster for that time.
   Imports that fail then are replayed later by `cron:import_spool`.

#### After upgrading
1. Apache: add the `<Location /maps>` block of [contrib/apache-rqwatch.conf](../contrib/apache-rqwatch.conf),
   and allow only the Rspamd servers that fetch maps over HTTP.
2. Rspamd: add [force_actions.conf](../contrib/rspamd/local.d/force_actions.conf),
   with the expression changed to your antivirus symbols.

#### Optional
- Fuzzy learning, off by default. See [Rspamd Fuzzy Learning](CONFIGURE.md#rspamd-fuzzy-learning).

---

### [v2.1.1](https://github.com/bilias/rqwatch/releases/tag/v2.1.1)
Released 2026-10-05

#### After upgrading
1. `$notification_days` now defaults to 7 (was 30). To keep 30, set it in `config.local.php`.
2. If your scripts run `user:add -d`, use `user:add --no-notifications` instead.

#### Optional
- Set `$admin_notification_rcpt` in `config.local.php` to get every quarantined mail at or below
  `$notification_score`, whatever the users' settings.
- `$user_notifications_default`: the notification setting of users who have not chosen one.
- `$login_username_label`: the label of the username field on the login page.

---

### [v2.1.0](https://github.com/bilias/rqwatch/releases/tag/v2.1.0)
Released 2026-09-14

The first 2.x release removes old database columns, so it has its own update guide,
the [2.x Update instructions](UPDATE_2_plus.md).

#### Before upgrading
1. While still on 1.8.4, do steps 0 to 2 of the [2.x Update instructions](UPDATE_2_plus.md):
   back up the database, finish the 1.8.4 database migrations, and point Rspamd at the
   multipart importer.

#### Upgrade
1. Instead of the Upgrade Guide, follow steps 3 to 6 of the [2.x Update instructions](UPDATE_2_plus.md).

#### After upgrading
1. Your own scripts or queries that read `headers`, `symbols` or `fuzzy_hashes` from `mail_logs`
   must read them from `mail_log_data` now.

---

### [v1.8.4](https://github.com/bilias/rqwatch/releases/tag/v1.8.4)
Released 2026-09-07

The last 1.x release, and the only one 2.x can be upgraded from. It has its own update guide,
the [1.8+ Update instructions](UPDATE_1.8_plus.md).

#### Before upgrading
1. From 1.6.x, switch Rspamd to the multipart formatter first: see
   [Rspamd metadata_exporter multipart formatter](UPDATE_1.7_plus.md#rspamd-metadata_exporter-multipart-formatter).

#### Upgrade
1. Instead of the Upgrade Guide, follow the [1.8+ Update instructions](UPDATE_1.8_plus.md).
   They get the 1.8.4 code and run its database migrations.

---

### Older versions

Upgrade to 2.x is supported from 1.8.4 only. From 1.6.x or 1.7.x, upgrade to [v1.8.4](#v184) first.
