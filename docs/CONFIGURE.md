# Configuration
Rqwatch uses the following files for its configuration:
- `.env` for sensitive data, various connection details and generally configuration options that are not cached

- `config.php` and `config.local.php` inside `config/` directory for the rest of configuration\
`config.php` is tracked by git and **you should NOT make any changes there as they will be lost on update**.\
`config.local.php` is not tracked by git and you can use it to override any defaults found in `config.php`.

All passwords provided are dummy entries and **should not be used**, as this is public information.
<!--ts-->
* [Configuration](#configuration)
   * [Rspamd (metadata_export)](#rspamd-metadata_export)
   * [Rspamd and Rqwatch Maps](#rspamd-and-rqwatch-maps)
      * [Users personal Whitelists/Blacklists (Combined Maps)](#users-personal-whitelistsblacklists-combined-maps)
      * [Basic Maps](#basic-maps)
      * [Custom Maps](#custom-maps)
   * [Rspamd Fuzzy Learning](#rspamd-fuzzy-learning)
      * [Rspamd Fuzzy configuration](#rspamd-fuzzy-configuration)
      * [Fuzzy Learning notes](#fuzzy-learning-notes)
   * [.env Configuration file](#env-configuration-file)
      * [Database Connection details](#database-connection-details)
      * [Quarantine Settings](#quarantine-settings)
      * [API Settings](#api-settings)
         * [Rspamd API settings (MetadataImporter)](#rspamd-api-settings-metadataimporter)
         * [Mail API settings (GetMail/ReleaseMail/FuzzyMail)](#mail-api-settings-getmailreleasemailfuzzymail)
      * [Web Settings](#web-settings)
      * [Mail Notifications/Release from Quarantine](#mail-notificationsrelease-from-quarantine)
      * [Redis Settings](#redis-settings)
      * [LDAP Settings](#ldap-settings)
      * [OpenID Connect Settings](#openid-connect-settings)
   * [config.local.php (and config.php) Configuration file](#configlocalphp-and-configphp-configuration-file)
      * [Web API Settings](#web-api-settings)
      * [Rspamd Statistics](#rspamd-statistics)
      * [Map Settings](#map-settings)
      * [Logging Settings](#logging-settings)
      * [Quarantine and Notification Settings](#quarantine-and-notification-settings)
      * [Failed Import Spool](#failed-import-spool)
      * [Fuzzy Learning Settings](#fuzzy-learning-settings)
      * [Application Settings](#application-settings)
      * [Reports and Statistics Settings](#reports-and-statistics-settings)
      * [GeoIP](#geoip)
* [CLI](#cli)
   * [User](#user)
   * [Cron](#cron)
* [Cron jobs](#cron-jobs)
* [<a href="INSTALL.md">Installation</a>](INSTALL.md)
<!--te-->

## Rspamd (metadata_export)
The Rspamd [metadata_exporter](https://docs.rspamd.com/modules/metadata_exporter/)
module connects to our Rqwatch metadata_importer/MetadataImporter API to export raw emails and Rspamd
headers and symbols and store that metadata in the database. Depending on the action taken by Rspamd and the
configuration, raw emails can also be saved in local quarantine storage to be examined
and released by administrators or recipient users, if desired.

The connection can be authenticated and also be restricted by IP.

To enable the connection between Rspamd and Rqwatch, copy [metadata_exporter.conf](/contrib/rspamd/local.d/metadata_exporter.conf) from `contrib/` to Rspamd `local.d/metadata_exporter.conf`.
```
cp contrib/rspamd/local.d/metadata_exporter.conf /etc/rspamd/local.d/metadata_exporter.conf
```
Edit `/etc/rspamd/local.d/metadata_exporter.conf`:
- `user` must match `RSPAMD_API_USER` entry in `.env`
- `password` must match `RSPAMD_API_PASS` entry in `.env`
- in `url` you should append `?server=server_name`\
  **`server_name` must match `MY_API_SERVER_ALIAS` entry in `.env`**
  This is needed in order for the (API) server to identify if an email is stored in
  quarantine locally or remotely on another API server.

After configuring `metadata_exporter.conf` and editing `.env` and `config.local.php`, check the configuration and reload Rspamd:
```
rspamadm configtest && systemctl reload rspamd
```

Also see [API Settings](#api-settings) for remote side API authentication and ACL settings for Rspamd MetadataImporter.

Rqwatch identifies each mail by its MTA queue ID, which Rspamd passes on. With Postfix,
enable long queue IDs (`enable_long_queue_ids = yes`), which do not repeat. See
[Postfix](/docs/INSTALL.md#postfix).

## Rspamd and Rqwatch Maps
It is suggested that Rspamd/Rqwatch API servers also run Web (with restricted access)
just forlocal map downloading, instead of connecting to a remote server (better availability).

### Users personal Whitelists/Blacklists (Combined Maps)
In Rqwatch *Combined Maps* have been implemented, where two fields are used instead of one that Rspamd normally uses.\
These type of maps work as users personal whitelists/blacklists.

Rqwatch support the following types of Combined Maps:

| Map description | Map fields | Rspamd map name |
| --------------- | --------- | --------------- |
| Mail From/RCPT_TO Whitelist | mail from\|rcpt to | RQWATCH_SMTP_FROM_RCPT_TO_WHITELIST |
| Mail From/RCPT_TO Blacklist | mail from\|rcpt to | RQWATCH_SMTP_FROM_RCPT_TO_BLACKLIST |
| MIME From/RCPT_TO Whitelist | mime from\|rcpt to | RQWATCH_MIME_FROM_RCPT_TO_WHITELIST |
| MIME From/RCPT_TO Blacklist | mime from\|rcpt to | RQWATCH_MIME_FROM_RCPT_TO_BLACKLIST |

The fields entries in those maps are separated by `|` for example:
```
sender@example1.com|recipient@example2.com
```
Rspamd gives a message one score and one action, shared by all its recipients. So an entry is applied only
when every recipient of the message has one for the sender: a user's entry does not decide for the other
recipients. A mail to several recipients, of which only some have an entry, is scored as if there were none.
Users have access to those maps depending on their email address as well as aliases
created for them.\
If one of those addresses matches recipient address address then access to that user is granted.
(Same process is happening for showing mails to the user)

Admin users can also add entries in those personal user maps.
User access to those entries, created by admin, is controlled by `$USER_CAN_SEE_ADMIN_MAP_ENTRIES` and
`$USER_CAN_DEL_ADMIN_MAP_ENTRIES` in [Map Settings](#map-settings).

**For Combined Maps to work**, custom lua scripts for Rspamd have been implemented and these need to be placed
inside Rspamd's custom lua scripts location:
```
cp contrib/rspamd/lua.local.d/rqwatch_*.lua /etc/rspamd/lua.local.d/
```
Those scripts register the appropriate Rspamd symbols and enable map file download
via http from Rqwatch API running locally on same host as Rspamd.

Each script checks its map every 5 minutes (`watch_interval = 300` in its `url`), whatever Rspamd's
`map_watch_interval` is. Rspamd checks that often only when the web server sends an `Expires` header with the
map files: copy [contrib/maps-htaccess](/contrib/maps-htaccess) to `web/maps/.htaccess` (it needs Apache's
`mod_expires`). Without that header a changed map reaches Rspamd after about 20 minutes.

**In order to define scores for Combined Maps**, you need to append
[groups.conf](/contrib/rspamd/local.d/groups.conf) from `contrib/` to Rspamd's
`local.d/group.conf` file:
```
cat contrib/rspamd/local.d/groups.conf >> /etc/rspamd/local.d/groups.conf
```

Whitelist maps define a score of `-1000`, while Blacklist maps define a score of `1000`.
This can be changed in `groups.conf`.

After installing Rqwatch's lua scripts, edit `groups.conf`, `.env` and `config.local.php` a reload is needed for Rspamd.

### Basic Maps
Rqwarch comes predefined with some *Basic Maps* with common one type field:

| Map description | Map field | Rspamd map name |
| --------------- | --------- | --------------- |
| Mail From Whitelist | smtp from | RQWATCH_SMTP_FROM_WHITELIST |
| Mail From Blacklist | smtp from | RQWATCH_SMTP_FROM_BLACKLIST |
| MIME From Whitelist | mime from | RQWATCH_MIME_FROM_WHITELIST |
| MIME From Blacklist | mime from | RQWATCH_MIME_FROM_WHITELIST |
| IP Whitelist | ip | RQWATCH_IP_WHITELIST |
| IP Blacklist | ip | RQWATCH_IP_BLACKLIST |

**In order to activate Basic Maps**, you need to append [multimap.conf](/contrib/rspamd/local.d/multimap.conf) from `contrib/` to Rspamd's `local.d/multimap.conf`
```
cat contrib/rspamd/local.d/multimap.conf >> /etc/rspamd/local.d/multimap.conf
```
`multimap.conf` defines type of map, score and enable map file download
via http from Rqwatch API running locally on same host as Rspamd.\
Each map is checked every 5 minutes (`watch_interval = 300`), as with the Combined Maps scripts above,
which also say what the web server has to send for that.

Whitelist maps define a score of `-1000`, while Blacklist maps define a score of `1000`.\
The SMTP and MIME From maps also set an `action` (`accept` for whitelists,
`discard` for blacklists): a hit forces that action, and checks that have not
started yet are skipped. The IP and From/To maps only add their score. A forced
`accept` decides the final action even when an antivirus symbol fires. Force an
action on viruses by appending [force_actions.conf](/contrib/rspamd/local.d/force_actions.conf) to
Rspamd's `local.d/force_actions.conf`, adjusting the symbol to your antivirus setup.
Its `priority = "high"` outranks the whitelists' `accept` on Rspamd 4.2.3 and later:
```
cat contrib/rspamd/local.d/force_actions.conf >> /etc/rspamd/local.d/force_actions.conf
```

Blacklist maps and `force_actions.conf` use the `discard` action, which Rspamd
does not define by default: without it they fail with `unknown action discard` in
Rspamd's log, so a blacklisted sender is rejected instead and a virus from a
whitelisted sender is delivered. Declare it by appending
[actions.conf](/contrib/rspamd/local.d/actions.conf) to Rspamd's `local.d/actions.conf`.
It sets a `discard` threshold of 12, so mail scoring between 12 and `reject` is
also discarded (and quarantined):
```
cat contrib/rspamd/local.d/actions.conf >> /etc/rspamd/local.d/actions.conf
```

Using predefined Basic Maps or choosing to use Custom Maps (see below) is up to you.

### Custom Maps
Rqwatch also supports *Custom Maps* where definition and configuration is performed
on the Web interface and is not hardcoded inside Rqwatch code.

You still need to define those maps in Rspamd's in order to define the map type, score and
enable download from Rqwatch API.

Let's take for example a custom map about Spam text found inside Body of emails:
```
Custom Map definition in Rqwatch:

Map Name: bad_words # this will create maps/bad_words.txt URL endpoint for map
Map Description: Bad Body Words
Field Name: text
Field Label: Text (regexp)

multimap.conf:

RQWATCH_BAD_WORDS {
  type = "content";
  filter = "text";
  map = { url = "http://127.0.0.1/maps/bad_words.txt"; watch_interval = 300; }
  regexp = true;
  score = 1;
  dynamic_symbols = true;
}

example map entry:
/common spam text/i LOCAL_spam_text_1:10
```
Rqwatch recognises symbols by name, with the patterns in [Map Settings](#map-settings):
- `RQWATCH_*` or `LOCAL_*` (`$local_symbol_patterns`) marks a symbol as a local map or
rule on the web interface, and records it for [Map Hits](#map-hits).
- `RQWATCH_*_WL` or `RQWATCH_*_WHITELIST` (`$whitelist_symbol_patterns`) marks it as a
whitelisted entry.
- `RQWATCH_*_BL` or `RQWATCH_*_BLACKLIST` (`$blacklist_symbol_patterns`) marks it as a
blacklisted entry (also used by notifications, see [cron:notifications](#cron)).

In the Custom Map definition, **Rspamd Symbols** lists the symbols of the Rspamd rules
that read the map (comma-separated), e.g. `RQWATCH_BAD_WORDS`. It is needed for
[Map Hits](#map-hits) and appears once the map hits migration has run.

Custom maps can be used with any plugin of Rspamd that reads maps of one field such as:
multimap, whitelist, spf, dmarc, reputation, antivirus etc.

For example:

| Map description | Map field | Rspamd reference configuration (not complete) |
| --------------- | --------- | --------------------------------------------- |
| White Domains | domain | `multimap.conf`: `type = "from" filter = "email:domain";` |
| Bad SMTP From | email | `multimap.conf`: `type = "from"; extract_from = "smtp";` |
| White Dmarc | domain | `whitelist.conf`: `domains = [ "http://127.0.0.1/maps/whitelist_dmarc.txt" ];` |
| White Virus | signature | `antivirus.conf`: `whitelist = "http://127.0.0.1/maps/antivirus_whitelist.txt";`|
| Body URLs (host) | url | `multimap.conf`: `type = "url";` |
| Body URLs (full) | url | `multimap.conf`: `type = "url"; filter = "full";` |

In url maps, an entry with an IP host is stored as Rspamd reads it from a mail: a host
canonical and without brackets (`[::FFFF:D93C:ED72]` is stored as `::ffff:217.60.237.114`),
a full URL with its IP canonical, an IPv6 one in brackets
(`http://[::ffff:217.60.237.114]/path`).

Check [Rspamd documentation](https://docs.rspamd.com/) for details.

In our local setup we've implemented multiple different kinds of maps which are
shared between our Rspamd/Rqwatch installations:\
Good/Bad maps for Domains, Emails (smtp/mime), SPF, DKIM, DMARC, IPs,
Body URLs (full/host), Body emails, Headers, ASN, Subject etc.

An administrator can define maps for whatever field Rspamd supports and make
Rqwatch a central repository for distributing those maps, instead of editing
files locally on multiple servers.

In advance, an administrator can choose to not use Basic Maps at all and implement
Custom Maps with different scores.

## Map Hits
Rqwatch records which maps, and which map entries, matched each imported mail,
from the mail's Rspamd symbols. Admins see:
- **Map hits** report (Maps > Map hits): distinct mails per map today, in 7 and in
31 days, the last hit, and idle maps. Each count opens those mails. Recorded symbols
that no map is linked to are listed separately.
- **Outcome** of a map (`[outcome]` on the report, or the map page): its mails per
action, released and notified, with a 31-day chart of hits per day.
- **Hits** and **Last hit** per entry on map pages, search results and all-entries
pages, an **idle entries** filter, and the mails of each entry.
- Links on the mail detail page from each symbol to its map and entry.
- **Top Local and Mapped Symbols** report under Search (the `RQWATCH_*`/`LOCAL_*` and linked
symbols), next to the Top Rspamd Symbols report (every symbol). Both take the search filters,
or the last 7 days when there are none, and read the newest `$max_items` matching mails.

Users see Hits and Last hit on their personal maps, and the mails of their own entries.

To turn it on:
1. Run `./bin/cli.php db:migrate_map_hits` (or just `./bin/cli.php db:migrate`).\
   New installs from `db-init.sql` already have it. New mail is recorded from then on.
2. Link the maps to their Rspamd symbols:
   - Built-in maps: `$map_symbols` in [Map Settings](#map-settings). The defaults match `contrib/`.
   - Custom maps: the **Rspamd Symbols** field of each map definition. List every rule that
     reads the map file, including composites built on the map's symbol, e.g.
     `RQWATCH_WHITE_SMTP_FROM,RQWATCH_WHITE_SMTP_FROM_DKIM_ALLOW`.
3. Record the history with `./bin/cli.php db:map_hits_backfill`:
   ```
   ./bin/cli.php db:map_hits_backfill -v        # count the mails only
   ./bin/cli.php db:map_hits_backfill -r -v     # the last 31 days
   ./bin/cli.php db:map_hits_backfill -r -a -v  # the whole mail log
   ```
   It reads each mail's stored symbols and replaces its recorded hits, so run it again
   after changing map symbols. It is safe to run next to live imports.

### Map Hits notes
- A hit is recorded for every symbol matching `$local_symbol_patterns` and every symbol
  a map is linked to; fuzzy symbols are left out (they have their own hits).
- A hit is credited to the map entry that produced it when Rqwatch can tell which:
  - the symbol's option is the entry: exact maps (from, rcpt, domain, header values),
    Combined Maps and the `whitelist` module (`domain:D:+`), case-insensitive;
  - IP maps: the entry whose network holds the IP, the most specific one, as Rspamd matches;
  - entries carrying their own symbol (`/regexp/i LOCAL_name:10` with `dynamic_symbols = true`).
- Regexp and glob maps without own symbols are counted for the map, not per entry:
  Rspamd reports the matched value, not the expression that matched it.
- Exclusion lists (`whitelist` of the `dkim`, `spf`, `rbl`, `antivirus` and `reputation`
  modules) make a module skip a check without a symbol, so they never show hits.
- Editing an entry's key (or its own symbol) moves its past hits to the map only;
  a deleted entry's hits stay on the map.
- The virus skip map (`$notification_skip_virus_map`) is linked to `RQWATCH_VIRUS_NO_NOTIFY`.
  Rqwatch reads that map itself, so it shows hits only if an Rspamd rule with that symbol
  reads the map too.

## Rspamd Fuzzy Learning
Rspamd can recognise mail it has seen before, using
[fuzzy hashes](https://docs.rspamd.com/workers/fuzzy_storage/).
Rqwatch lets an admin teach it: open a stored mail and learn it as
**Spam** or as **Not spam**. After this similar mails get
`RQWATCH_FUZZY_DENIED`, which adds to their score, or
`RQWATCH_FUZZY_WHITE`, which takes from it. **Not spam** is how you fix a
false positive.

An email can be learned once, into one list. To move it to the other
list, Unlearn it and learn it again (see the notes).\
Each list has a default weight from the config. You can change it in the
box next to the button before you learn.

A learned mail that is still in quarantine has an **Add weight** box. It sends
the mail to Rspamd again with that weight, which adds to what is there, and
restarts the 90 days. Use it to make a learn stronger, instead of unlearning
and learning again.

Different mails can have the same content, e.g. copies of one spam campaign.
Rspamd keeps one entry per hash, so learning several of them adds their weights
together. **Shared with**, on the Fuzzy page and in the mail's details, lists the
other learned mails that share a hash, and Rqwatch warns right after a learn
whose hashes were already learned. Unlearn keeps a shared hash in Rspamd until
the last mail that has it is unlearned.

It's off by default.

To turn it on:
1. Create the table with `./bin/cli.php db:migrate_mail_log_fuzzy` (or just `./bin/cli.php db:migrate`).\
   New installs from `db-init.sql` already have it.
2. Set up Rspamd on every API server (see below) and reload it.
3. In `config.local.php`, on the web **and** the API servers, set `$fuzzy_learn_enable = true;`
   and add `fuzzy_url` to the `$API_SERVERS` entries on every API and WEB server.\
   See [Fuzzy Learning Settings](#fuzzy-learning-settings).

### Rspamd Fuzzy configuration
You need three files from `contrib/rspamd/local.d/` in `/etc/rspamd/local.d/`.
If you already have any of them, merge them instead of copying over.

- `worker-fuzzy.inc`\
  Turns on the fuzzy storage worker (stock Rspamd ships it disabled)
  and keeps the hashes in Redis for 90 days (`expire`).\
  Point all your Rspamd servers at the **same** Redis, so a mail
  learned on one server is recognised by all of them.
  Leave `allow_update` at the stock `localhost`: that is how the
  controller gets to write.

- `fuzzy_check.conf`\
  Adds the `rqwatch` rule next to Rspamd's public one. It talks to the
  local Fuzzy storage (`localhost:11335`), it is writable (`read_only = false`),
  and it maps flag `11` to `RQWATCH_FUZZY_DENIED` and flag `13` to
  `RQWATCH_FUZZY_WHITE`.\
  The flags have to match `$fuzzy_learn_flags`, and no other writable rule
  should use them, because Rspamd learns into every writable rule that has
  that flag.\
  On Rspamd 3.x write `max_score` instead of `hits_limit`.
  3.x doesn't know `hits_limit`, ignores it, and the symbol then fires with a score of 0.

- `fuzzy_group.conf`\
  Gives the symbols their scores: `5.0` for `RQWATCH_FUZZY_DENIED`,
  `-5.0` for `RQWATCH_FUZZY_WHITE` and `0` for `RQWATCH_FUZZY_UNKNOWN`.

### Fuzzy Learning notes
- Learned hashes expire from the fuzzy storage when they haven't matched any
  mail for 90 days (`expire`); Add weight starts the 90 days again. Rqwatch
  counts the hits, and [`cron:fuzzy_cleanup`](#cron) deletes the records with
  no hit or added weight in `$fuzzy_learn_expire_days`, so the Fuzzy page
  lists what is still active.
- Each hit count on the Fuzzy page links to the mails that hit it. Needs the
  `db:migrate_mail_log_fuzzy_hits_mails` migration, which also links the hits
  counted before it from the stored fuzzy hashes. Hits on purged mails are not listed.
- Small mails can't be learned. Rspamd skips anything under about 1 KB (`min_bytes`) or
  with very short text, and answers `No content to generate fuzzy for flag 11`.
  You'll see that message as is.
- The weight decides how much of the symbol score a match gets. With the
  `hits_limit` of `20` in `fuzzy_check.conf`, a weight of `10` gives about
  90% of it and `20` gives almost all of it.
  In Rspamd, weights add up per hash: learning a different mail with the same
  content adds its weight to the same entry, while Rqwatch shows each mail with
  its own weight. Add weight raises the weight in both.
- Rspamd stores learns and unlearns with a short delay. If you Unlearn a mail
  and want to learn it again, wait a couple of minutes in between.
- If a remote API server fails, the page shows a short error.
  The details are in the file log of both the web and the API server.

## .env Configuration file
You should create a copy of the provided file:
```
cp .env-example .env
```
Replace every `CHANGE_ME_...` value with a secret of your own. Rqwatch refuses to start while a
secret it reads is a published one: a `CHANGE_ME_` placeholder, or one of the example values
`.env-example` and `contrib/` shipped before v1.8.4 (public in the git history). Each key is
checked where it is read: `DB_PASS` always; `RSPAMD_API_PASS` and `MAIL_API_PASS` while
`API_ENABLE` is on; `LDAP_BIND_PASS`, `OPENIDC_CLIENT_SECRET` and the password in `REDIS_DSN`
while LDAP, OIDC or Redis is enabled; the password in `MAILER_DSN` while `MAILER_FROM` is set;
`RSPAMD_CONTROLLER_PASS` and `RSPAMD_CONTROLLER_ENABLE_PASS` by the web interface. The error
names the key, never its value. A key that is not read is not checked (leave it as it is or
blank it). The importer API logs these errors and goes on, so no mail is lost, but it still
refuses a published `RSPAMD_API_PASS`.
### Database Connection details
- `DB_HOST` - Database server IP

- `DB_NAME` - Database name

- `DB_USER` - Database user

- `DB_PASS` - Database password

- `DB_PORT` - Database port

- `DB_WEB_MAX_STATEMENT_TIME` - Maximum seconds a single database statement may run
  for web pages (not the APIs or CLI). A search that exceeds it is stopped and the
  search page asks for more filters, for example a date.\
  Default is `30`. Set to `0` to disable.

### Quarantine Settings
- `QUARANTINE_DIR` - Local Quarantine directory\
  rqwatch user must have read/write access in this directory.\
  Each stored mail's database row holds the mail's absolute path, and Rqwatch
  reads, releases or deletes a stored mail only when that path resolves to a file
  under `QUARANTINE_DIR`. To move the quarantine, either keep its path (mount the
  new filesystem there, or leave a symlink from the old path to the new one), or
  change `QUARANTINE_DIR` and rewrite the stored paths in the same step:
  ```
  UPDATE mail_logs SET mail_location = CONCAT('/new/quarantine', SUBSTRING(mail_location, LENGTH('/old/quarantine') + 1))
    WHERE mail_location LIKE '/old/quarantine/%';
  ```

- `QUARANTINE_DAYS` - Number of days to keep emails in quarantine.\
  Default is `180`
  Cleanup is performed by `cron:quarantine`

- `DATABASE_DAYS` - Number of days to keep emails in database.\
  Default is `366`
  Cleanup is performed by `cron:cleanupdb`

### API Settings
If the server runs the API (MetadataImporter, GetMail, ReleaseMail, FuzzyMail)
the following settings apply:

- `API_ENABLE` - Set to `false` to disable the APIs

- `MY_API_SERVER_ALIAS` - If the server runs the API, specify its alias (server name).\
  This must match `?server=` setting of `url` in `metadata_exporter.conf` in order
  for the server to identify if an email is stored in quarantine locally or remotely
  on another API server.

  If this host is only a Web Server (that does not run the API) then **put a name here
  that does not match** `$API_SERVERS` entries in `config.php/config.local.php`

#### Rspamd API settings (MetadataImporter)
- `RSPAMD_API_USER` - Authentication username for our metadata_importer API\
  Same as `user` in `metadata_exporter.conf`

- `RSPAMD_API_PASS` - Authentication password for our metadata_importer API\
  Same as `password` in `metadata_exporter.conf`

- `RSPAMD_API_ACL` - Rspamd IPs (comma-separated) that are allowed to connect to our
metadata_importer API\
  Use `127.0.0.1` if Rspamd and Rqwatch API run on the same host.

#### Mail API settings (GetMail/ReleaseMail/FuzzyMail)
- `MAIL_API_USER` - ReleaseMail/GetMail/FuzzyMail Mail API username\
  Used by both Mail API (server) and Web (client)

- `MAIL_API_PASS` - ReleaseMail/GetMail/FuzzyMail Mail API password\
  Used by both Mail API (server) and Web (client)

- `MAIL_API_ACL` - Comma-separated IPs that are allowed to connect to our
local ReleaseMail/GetMail/FuzzyMail API\
  Use `127.0.0.1` if API and Web run on the same host.

- `RSPAMD_CONTROLLER_ENABLE_PASS` - The Rspamd [controller](https://docs.rspamd.com/workers/controller/)
  `enable_password`, used for [fuzzy learning](#rspamd-fuzzy-learning).\
  Set it on the API servers, since they are the ones talking to Rspamd.
  You don't need it when `fuzzy_url` is `http://127.0.0.1:11334`,
  because Rspamd trusts localhost (`secure_ip`).

The FuzzyMail API uses the same `MAIL_API_*` credentials and ACL as GetMail and ReleaseMail.

### Web Settings
If the server runs the Web service then the following settings are relevant:
- `WEB_ENABLE` - Set to `false` to disable web interface

- `WEB_HOST` - Full name (FQDN) of our server\
  Used for routing and constructing URLs for maps

- `WEB_SCHEME` - Web scheme to use (https/http)\
  Default is `https`.\
  If you have `https` WEB_SCHEME and access the site by http then you might a get error\
  "*The CSRF token is invalid*"\
  With `http`, passwords, sessions and notification release links travel in cleartext.

- `WEB_BASE` - Default is empty if the web server runs on `/`\
  If under `/subfolder`, also update RewriteBase in `web/.htaccess`

- `FAILED_LOGIN_TIMEOUT` - How many seconds to sleep after a failed login.\
  Failed logins, including IPs, are logged in Rqwatch's log file
  (`$LOG_FILE`) and Fail2Ban can be applied.

- `LOGIN_THROTTLE_ENABLE` - Set to `true` to enable Login Throttling per IP.\
 It requires [`REDIS_ENABLE`](#redis-settings)

  If Rqwatch web interface is behind a reverse proxy or load balancer, configure
  mod_remoteip so that REMOTE_ADDR is the real client address:

  ```
  RemoteIPHeader X-Forwarded-For
  RemoteIPTrustedProxy <proxy-address>
  ```

  Only list addresses you control in `RemoteIPTrustedProxy`.
  Any host allowed there can set its own apparent client IP.

  Without this, every request appears to come from the proxy and per-IP
  login throttling will block all users at once after
  `LOGIN_MAX_ATTEMPTS_IP` failed logins from anyone. Set
  `LOGIN_THROTTLE_ENABLE=false` if you cannot configure mod_remoteip and your
  web interface is behind a proxy.

- `LOGIN_MAX_ATTEMPTS_IP` - Failed attempts from one IP before it is blocked.
 Default is `10`

- `LOGIN_WINDOW` - Login check window duration in seconds.\
 Default is `600` which is 10 minutes

- `LOGIN_BLOCK_DURATION` - Block duration in seconds.\
 Default is `900` which is 15 minutes

- `LOGIN_IPS_WHITELIST` - Comma-separated IPs never subject to login throttling.\
 Exact string match against REMOTE_ADDR - no CIDR ranges

- `IDLE_TIMEOUT` - Login Session timeout is seconds.\
  Default is `14400` which is 4 hours. Set to `0` to disable it:
  PHP's `session.gc_maxlifetime` then ends an idle session.

- `RSPAMD_CONTROLLER_PASS` - Rspamd [Controller worker](https://docs.rspamd.com/workers/controller/) password.\
  This is needed to get stats from Rspamd.
  Must be the same as the `password` in `/etc/rspamd/local.d/worker-controller.inc`.\
  (Also see `stat_url` for `$API_SERVERS` and `$rspamd_stat_disable`
  in `config.local.php/config.php` files).

### Mail Notifications/Release from Quarantine
If an email is quarantined and a notification must be sent (according to settings) or released from quarantine:
- `WEB_HOST_NOTIFICATIONS` - Used for URL construction for links in mail notifications to
  users regarding quarantined emails\
  It should point to the hostname of the public web server, where users can login to Rqwatch.

- `MAILER_DSN` - Connection details for the mailer in order to sent mail notifications\
  See [Symfony Mailer](https://symfony.com/doc/current/mailer.html) documentation
  for details.

- `MAILER_FROM` - From address used for notifications and mail release mails, sent by Rqwatch

- `NOTIFICATION_RELEASE_LINKS` - Password-less quarantine access from notification mails.\
  Recipients get a tokenised link to view and release their own message without an account.\
  Requires the mail_log_recipients migration.\
  Must be set on the web server as well as where `cron:notifications` runs.\
  Links work once by default; see `$notification_links_one_time`.\
  Links have the form `https://<host>/notify#<token>`: the token is in the URL fragment,\
  which browsers never send, so it does not appear in web or proxy logs.\
  Opening a link requires JavaScript in the browser.\
  Default is `false`

If the SMTP server in `MAILER_DSN` scans submitted mail (e.g. clamav-milter),
releasing a virus-flagged message is refused. Exempt the `MAILER_DSN` login,
e.g. clamav-milter `SkipAuthenticated ^rqwatch@example\.com$`.

### Redis Settings
Rqwatch supports Redis for saving login sessions, caching configuration
(`config.php` and `config.local.php`), caching of Rspamd statistics,
caching DNS lookups, login throttling and spooling failed imports.\
Sentinel is also supported.
- `REDIS_ENABLE` - Set to `true` to enable Redis support

- `REDIS_DSN` - Redis connection details\
  See [Redis Cache Adapter](https://symfony.com/doc/current/cache/adapters/redis_adapter.html#configure-the-connection) documentation for details.

- `REDIS_CONFIG_KEY` - Redis key to use for storing/caching server configuration\
  Should be different on each server if running in distributed mode.\
  Default is `rqwatch_config_${WEB_HOST}` in order to append a unique value to it.

- `REDIS_CONFIG_CACHE_TTL` - How many seconds to keep config in the Redis cache,
  before refresh\
  Default is to refresh config every 5 minutes (300sec)

Unlike everything else Rqwatch keeps in Redis, the
[Failed Import Spool](#failed-import-spool) is not a cache but the only copy of
metadata that failed to be recorded in the database.\
If you set a `maxmemory` limit, it is recommended to keep `maxmemory-policy` at
`noeviction` (the default) or Redis may discard spooled mails.

### LDAP Settings
System supports LDAP Authentication.
- `LDAP_AUTH_ENABLED` - Set to `true` to enable LDAP Authentication

- `LDAP_URI` - The LDAP URI for connection

- `LDAP_BASE` - The LDAP Base for search

- `LDAP_BIND_DN` - LDAP Bind DN

- `LDAP_BIND_PASS` - LDAP Bind Password

- `LDAP_LOGIN_ATTR` - The LDAP attribute we use to search for the user\
  It's the user's username for login.

- `LDAP_MAIL_ATTR` - LDAP mail attribute. If more than one values are listed then we sort the values, keep the first for primary email and use the rest for dynamic user aliases.

- `LDAP_MAIL_ATTR_MULTIVALUE` - Set to `false` to deny authentication if `LDAP_MAIL_ATTR` contains multiple values. Defaults to `true`, in which case additional values are treated as mail aliases.

- `LDAP_MAIL_ALIAS_ATTR` - LDAP mail alias attribute for dynamic user (mail) aliases

- `LDAP_SN_ATTR` - LDAP attribute for getting user's surname

- `LDAP_SN_ATTR_FALLBACK` - Fallback LDAP attribute for getting user's surname

- `LDAP_GIVENNAME_ATTR` - LDAP attribute for getting user's first name

- `LDAP_GIVENNAME_ATTR_FALLBACK` - Fallback LDAP attribute for getting user's first name

- `LDAP_UPDATE_NAME_ON_LOGIN` - Update user's first/last name on every login

- `LDAP_TIMEOUT` - Seconds to wait for the LDAP server: to connect, and for each answer (bind, search).\
  Defaults to `5`, so an LDAP server that does not answer cannot hold a login. `0` leaves it to the LDAP library, which may wait without limit.

- `LDAP_TLS_CACERTDIR` - (**unused**; use `/etc/openldap/ldap.conf` for now)\
  Specifies the path of the directory containing CA certificates for LDAP server TLS verification

- `LDAP_TLS_REQCERT` - (**unused**; use `/etc/openldap/ldap.conf` for now)\
  Specifies the certificate checking strategy. This must be one of: `never, demand, allow, try`

- `LDAP_ADMINS` - Define LDAP admin usernames, comma-separated

### OpenID Connect Settings
System supports OpenID Connect Authentication.
- `OPENIDC_AUTH_ENABLED` - Set to `true` to enable OpenID Connect Authentication

- `OPENIDC_RP_INITIATED_LOGOUT` - Set to `true` to enable logout from OpenID Provider

- `OPENIDC_LABEL` - Label to show for login button

- `OPENIDC_REQUIRE_PKCE` - Set to `false` to disable PKCE

- `OPENIDC_URL` - Provider URL

- `OPENIDC_CLIENT_ID` - Client ID\
  Register `<origin>/openidc/callback` as a redirect URI and `<origin>/login`
  as a post-logout redirect URI for every origin users browse Rqwatch with
  (e.g. `https://rqwatch.example.com/openidc/callback`; the path prefixed with `WEB_BASE` if set).

- `OPENIDC_TRUSTED_HOSTS` - Other origins users browse Rqwatch with, comma-separated:
  `http(s)://host` or `http(s)://host:port`, e.g. `"https://rqwatch,https://rqwatch.example.com:8443"`\
  Scheme, host and port must all match; the scheme's default port (443, 80) is the same as none.
  `WEB_SCHEME://WEB_HOST` and `WEB_SCHEME://WEB_HOST_NOTIFICATIONS` are always trusted,
  so a site served on another port lists its own origin here. OIDC callback and logout
  URLs use the requested origin when it is trusted, so each name keeps its own session;
  any other origin is replaced by `WEB_SCHEME://WEB_HOST` and logged as `OPENIDC: untrusted origin`.
  A bare host name or anything else (a path, a trailing `/`) stops the web interface at boot.

- `OPENIDC_CLIENT_SECRET` - Client Secret

- `OPENIDC_PREFERRED_USERNAME_ATTR` - IdP preferred username attribute\
  Default is `preferred_username`. It becomes the Rqwatch username and is matched against
  `OPENIDC_ADMINS`, so use a claim that is unique and not user-editable at the IdP.

- `OPENIDC_DEBUG_CLAIMS` - Set to true to log claims returned by IdP

- `OPENIDC_UPDATE_NAME_ON_LOGIN` - Update user's first/last name on every login

- `OPENIDC_REQUIRE_VERIFIED_EMAIL` - Deny OIDC login if the IdP does not assert email_verified=true\
 Set to false only if your IdP omits the claim

- `OPENIDC_ADMINS` - Define OpenID Connect admin usernames, comma-separated

## config.local.php (and config.php) Configuration file
`config.local.php` can override all default configuration options found in `config.php`

Use `config.local.php` for all your configuration changes instead of modifying `config.php`.\
This is a PHP file, so you should follow PHP syntax rules when editing
and making changes.\
Examine the `config.php` for details and default settings.

You should create a copy of the provided file:
```
cd config/
cp config.local-example.php config.local.php
```

### Web API Settings
These settings are used by the web servers in order to connect to API servers (as a web client):
- `$API_SERVERS` - Array of API server aliases (url, statistics url, fuzzy url and TLS options)\
  See `config.php` for all available options

- `$SYS_CA_PATH` - Default CA path dir ([capath](https://symfony.com/doc/current/reference/configuration/framework.html#capath)) to verify remote API servers' TLS

- `$GET_MAIL_API_PATH` - Path to use for remote API get mail

- `$RELEASE_MAIL_API_PATH` - Path to use for remote API mail release

- `$FUZZY_MAIL_API_PATH` - Path to use for remote API fuzzy learning

`MAIL_API_USER` and `MAIL_API_PASS` from `.env` are also used from web client in order to be authenticated to remote Mail API servers.

If the Web server also runs the API, and `MY_API_SERVER_ALIAS` matches an entry in
`$API_SERVERS` and mail is stored locally with a `server` entry matching its local alias name,
then GetMail, ReleaseMail and FuzzyMail are handled locally.\
In all other cases, a call to the remote API server is made.

### Rspamd Statistics
- `$rspamd_stat_disable` - Set to `true` to disable fetching statistics from Rspamd servers

- `$rspamd_stat_api_timeout` - Timeout for Rspamd statistics (float, seconds).\
 Default is `3.0`

- `$rspamd_stat_redis_key` - Redis key for caching Rspamd statistics

- `$rspamd_stat_redis_cache_ttl` - How many seconds to cache Rspamd statistics in Redis.\
 Default is `300`

- `$rspamd_stat_redis_failure_ttl` - After every Rspamd server failed to answer, how many
 seconds to show no statistics before asking again (Redis only), instead of waiting for
 the timeout on every page.\
 Default is `60`

### Map Settings
- `$MAP_DIR` - Directory for storing and serving map files\
  rqwatch user must have read/write access in this directory.

- `$MAP_FILE_PERM` - Permissions for map files

- `$USER_CAN_SEE_ADMIN_MAP_ENTRIES` - Control if user can see personal map entries
  created by admin\
  Set to `false` to only show entries created by user.

- `$USER_CAN_DEL_ADMIN_MAP_ENTRIES` - Control if user can delete personal map entries
  created by admin\
  If you set this to `true`, `$USER_CAN_SEE_ADMIN_MAP_ENTRIES`,
  must also be set to `true` to allow delete.\
  This also applies to Enable/Disable of entry.

- `$USER_MAP_MAX_ENTRIES` - Max entries a user can add to each personal map.\
  Admins are not limited, and entries created by admins do not count.\
  Default is `1000` (0 = unlimited)

- `$map_symbols` - Rspamd symbols of the built-in maps, for [Map Hits](#map-hits):
  map name => list of the symbols whose rules read it.\
  Custom maps take theirs from the map definition.\
  Default matches the rules in `contrib/rspamd/`

- `$local_symbol_patterns` - Symbols of local rules and maps: shown as `[map]` and
  recorded for [Map Hits](#map-hits). Shell-style patterns, case-insensitive.\
  Default is `array('RQWATCH_*', 'LOCAL_*')`

- `$whitelist_symbol_patterns` - Whitelist symbols (the `-1000` rules): green rows
  and the whitelisted tag.\
  Default is `array('RQWATCH_*_WL', 'RQWATCH_*_WHITELIST')`

- `$blacklist_symbol_patterns` - Blacklist symbols (the `+1000` rules): red rows,
  the notification blacklist checks (`-b`/`-B`) and the reason on the detail page.\
  Default is `array('RQWATCH_*_BL', 'RQWATCH_*_BLACKLIST')`

### Logging Settings
- `$LOG_FILE` - Log file for Rqwatch\
  rqwatch user must have read/write access in the parent directory.\
  Default is `rqwatch.log` inside `logs/` directory in Rqwatch main path.\
  What is logged before the configuration is read (a missing or broken `.env`,
  a Redis error at boot) always goes to the default file.\
  A `$LOG_FILE` that cannot be written stops Rqwatch with "Application configuration error".
  Default is `logs/rqwatch.log`

- `$LOG_FILE_LEVEL` - Logging level for file logging\
  See [LoggerFactory.php](/app/Core/Logging/LoggerFactory.php) for all available levels.
  Default is `INFO`

- `$LOG_SYSLOG_PREFIX` - Prefix to use in syslog
  Default is `rqwatch`

- `$LOG_SYSLOG_LEVEL` - Logging level for syslog\
  Minimal data is logged in mail log.
  Default is `DEBUG`

- `$SYSLOG_FACILITY` - Logging facility for syslog\
  Default is `mail`

- `$log_to_files` - Set to `true` to store details into files\
  Every new email overrides previous files there. This is used for debugging Rspamd
  connection to our metadata_importer API.

- `$log_to_files_dir` - Directory to store these debug files

Secrets are kept out of the log file and of syslog. In every line, the value of each `.env` key
with `PASS` or `SECRET` in its name and the password inside each DSN (`MAILER_DSN`, `REDIS_DSN`)
are replaced with `[redacted]`, wherever they stand; so are the password of any URL
(`scheme://user:password@host`) and the credentials of an `Authorization` header.
A value shorter than 8 characters is not replaced. PHP's own error log does not pass through this.

### Quarantine and Notification Settings
- `$store_settings` - Array defining which mails (raw) to store in Quarantine
based on action taken by Rspamd\
  Default is to store mails with `add header`, `rewrite subject`, `discard`, and `reject`
  action.\
  Mails with virus symbols are stored independently of the action.

- `$release_mail_subject` - Default subject in release mail

- `$release_alt_max` - How many alternate recipients a user (not an admin) can release a mail to at once.
  With `0` users release to the original recipient only, with `null` to any number. Admins have no limit.\
  Default is `5`

- `$user_notifications_default` - Should notifications be enabled for users
  who have not chosen in their profile.\
  Needs db:migrate_user_notifications_default, otherwise always on.\
  Default is `true`

- `$notification_domains` - Domains whose addresses get notifications, e.g. `['example.org', 'example.com']`.
  A subdomain is listed by itself. A recipient in another domain is not notified, whatever its user chose;
  admin notifications are not affected.\
  Set it when Rspamd also scans outgoing or relayed mail: a notification lets its recipient read and release
  the mail, and without the list the outside recipients of a quarantined outgoing mail get one.\
  Default is `[]` (every recipient is notified)

- `$admin_notification_rcpt` - Admin notifications: comma-separated addresses
  that get notification for every quarantined mail at or below `notification_score`,
  regardless of user settings.\
  Only mails arriving while this is set are included.\
  Empty disables admin notifications.\
  Default is empty `""`

- `$notify_mail_subject` - Default subject in notification mail

- `$admin_notify_mail_subject` - Default subject in admin notification mail

- `$notification_score` - Mails with score higher than this don't get notifications.\
 Default is `50.1`

- `$notification_skip_virus_map` - Custom map whose entries stop notifications
  for mails with a matching antivirus symbol or virus name, e.g. `SECURITE_SPAM` or
  `SecuriteInfo.com.Spam-*`. Entries are case-insensitive globs. Applies to user and
  admin notifications.\
  The map is created by db:migrate_virus_skip_map, which refuses if a map with that
  name already exists. Empty disables.\
  Default is `"rqwatch_virus_no_notify"`

- `$notification_days` - Retry and catch-up window: pending notifications
 older than this many days are no longer sent. Use `0` for no limit.\
 Default is `7`

- `$admin_notification_days` - Retry and catch-up window for admin notifications, in days.\
  Keep it short: admin_notified has no index, so a long window makes every notification run scan the whole mail_logs table.\
  Default is `3`

- `$notification_links_one_time` - Links in notification mails work once: the first
  "View message details" click uses them up, and the message stays reachable only in
  that browser session. Set to `false` to let a link be reopened until the message is released.\
  Default is `true`

- `$notification_links_idle_minutes` - Minutes a notification link stays usable in its
  browser session without a page load. Values below 1 fall back to 10.\
  Default is `10`

- `$mail_signature` - Default mail signature

### Failed Import Spool
When the database refuses a write, the API keeps the mail's metadata in Redis
and [`cron:import_spool`](#cron) imports it later into database.

- `$import_spool` - Set to `false` to disable spooling in Redis.\
  Requires [`REDIS_ENABLE`](#redis-settings)\
  Default is `true`

- `$import_spool_redis_key` - Redis key prefix for spooled metadata.\
  Entries are `<key>:mail:<MY_API_SERVER_ALIAS>:<id>`, the per-server counter
  is `<key>:count:<MY_API_SERVER_ALIAS>`

- `$import_spool_ttl` - How many seconds a spooled entry survives if it is
  never imported.\
  Default is `2592000` (30 days)

- `$import_spool_max` - Maximum spooled entries per server. Past this the API
  stops spooling and answers `500`, so the metadata for those mails is not
  recorded.\
  Default is `20000`

### Fuzzy Learning Settings
How it all fits together is in [Rspamd Fuzzy Learning](#rspamd-fuzzy-learning).

- `$fuzzy_learn_enable` - Turns fuzzy learning on.
  Needs the `db:migrate_mail_log_fuzzy` migration.\
  Default is `false`

- `$fuzzy_learn_flags` - The lists an admin can learn into, keyed by flag
  (`1`-`255`). Each one has:
  - `label`: the button text, e.g. **Learn as Spam**
  - `symbol`: the Rspamd symbol of that flag. It's only shown in Rqwatch;
    Rspamd maps the flag to the symbol itself.
  - `weight`: the default weight (`1`-`65535`, default `10`). Admins can
    change it on each learn.

  Every flag must be in the `fuzzy_map` of the `rqwatch` rule in
  `fuzzy_check.conf`. Entries that don't fit are logged and skipped.\
  Default is `11` (Spam, `RQWATCH_FUZZY_DENIED`) and `13` (Not spam,
  `RQWATCH_FUZZY_WHITE`), both with weight `10`

- `fuzzy_url` in each `$API_SERVERS` entry - Where that API server
  finds its own Rspamd controller. Only the API server holding the mail
  ever connects to it, so `http://127.0.0.1:11334` is the right value
  everywhere, even in the config of a separate web server.\
  It also works as a per-server switch: Learn is only offered for mails
  whose server has a `fuzzy_url`.\
  Set it in the config of both the web and the API servers: the API
  server uses it to reach Rspamd, the web server only checks that it is
  there before offering Learn.

- `$fuzzy_learn_expire_days` - How long a learned record is kept without a
  hit or added weight. Set it to the `expire` of `worker-fuzzy.inc`.
  [`cron:fuzzy_cleanup`](#cron) deletes older records; `0` turns that off.\
  Default is `90`

### Application Settings
- `$APP_NAME` - Name to use on HTML pages

- `$APP_LOGO_PATH` - Image to use as logo

- `$APP_LOGO_ALT` - Text to show on mouse hover over logo

- `$FOOTER` - Footer on HTML pages

- `$login_username_label` - Label to use for username on Login page

- `$refresh_rate` - Auto-refresh rate for maillogs web pages.\
 Default is `60` seconds

- `$refresh` - Auto-refresh is disabled by default on all web pages and explicitly enabled
on maillogs pages.\
  Set to `true` to enable globally.\
  Default is `false`

- `$items_per_page` - Number of pager items to show per page.\
  Used in maillogs, users, aliases etc.\
  Default is `50`

- `$q_items_per_page` - Pager quarantine days to show.\
  Default is `31`

- `$max_items` - Certain pages have an SQL restriction on upper items returned.\
  Default is `10000`

- `$subject_privacy` - Hide the email subject on the web interface.\
 Default is `false`

- `$show_user_rspamd_symbols` - What a user (not an admin) sees of a mail's Rspamd symbols,
  on its detail and mail pages. A symbol's options can name other recipients of the mail,
  BCC ones too (`FORGED_RECIPIENTS` lists them), which a user must not learn.
  - `'names'` - the symbols' names and scores, without their options
  - `'all'` - as an admin sees them, options included. Users also get the `Rspamd symbols`
    search filter, which matches the options too
  - `'none'` - no symbols

  Admins always see everything.\
  Default is `'names'`

- `$password_hash` - Default password hash for local users.\
  See PHP's [password_hash](https://www.php.net/manual/en/function.password-hash.php)
  documentation for details.

- `$dns_resolv` - Do DNS resolving: the name of a mail's client address, as Rspamd recorded it
 (`Received from` in the detail page, and the reports).\
 Default is `true`\
 A mail's relays (its `Received:` lines) are shown as written, without lookups: those lines came with the mail.

- `$dns_resolv_timeout` - Timeout in seconds for a DNS lookup.\
 Default is `0.5`

- `$dns_resolv_redis_cache_ttl` - How many seconds to cache DNS queries in Redis.\
 Default is `86400` which is one day

- `$dns_resolv_redis_neg_cache_ttl` - How many seconds to cache a DNS query that
 got no answer or NXDOMAIN.\
 Default is `3600`

- `$dns_resolv_redis_fail_cache_ttl` - How many seconds to cache a DNS query that
 failed (timeout, SERVFAIL).\
 Default is `60`

### Reports and Statistics Settings
- `$top_reports` - How many items to show in Top reports under Search, including
 the Rspamd symbols and the virus reports.\
 Default is `30`

- The **Top Viruses** report (admin) counts the mails per virus name today, yesterday,
 in the last 7 and the last 31 days. It needs the `db:migrate_mail_log_viruses` migration
 (or just `./bin/cli.php db:migrate`), which also records the viruses of past mail.
 It applies the search filters except Date, which it ignores for its own windows.
 Scan failures are the antivirus symbols ending in `_FAIL`, Rspamd's default
 `symbol_fail`; a failure symbol with another name is listed among the viruses.

- `$search_filters_max` - How many search filters a search can have at once, from `1` to `100`.
 One more is refused with a message until a filter is removed.\
 Default is `20`

- `$show_mail_stats` - Calculate and show statistics on the mail search page.\
 Default is `true`

- `$show_user_mail_stats` - Show mail stats to users.\
 Requires `$show_mail_stats = true`\
 Default is `true`

- `$show_unfiltered_mail_stats` - Show mail stats when no active filters.\
 Default is `true`

- `$show_unfiltered_user_mail_stats` - Show user mail stats when no active filters.\
 Requires `$show_unfiltered_mail_stats = true`\
 Default is `true`

- `$show_mail_reports` - Enable reports on the mail search page.\
 Default is `true`

- `$show_user_mail_reports` - Show mail reports to users.\
 Requires `$show_mail_reports = true`\
 Default is `true`

- `$show_unfiltered_mail_reports` - Show mail reports when no active filters.\
 Default is `true`

- `$show_unfiltered_user_mail_reports` - Show user mail reports when no active filters.\
 Requires `$show_unfiltered_mail_reports = true`\
 Default is `false`

- `$show_charts` - Set to `false` to disable charts.\
 Default is `true`

- `$show_user_charts` - Set to `true` to enable charts for users.\
 Requires `$show_charts = true`\
 Default is `false`

### GeoIP
GeoIP is used to show country location for each for mail relays in detailed mail log.

- `$geoip_enable` - Set to `true` to enable GeoIP for relay IPs (country)

- `$geoip_country_db` - GeoIP country database (requires MaxMind account)

# CLI
Rqwatch uses [symfony/console](https://symfony.com/doc/current/console.html) for creating command line tools. You can list all Rqwatch available tools by running:\
`./bin/cli.php list` inside Rqwatch main directory.

Alternatively you can create a symlink for this and use `rqwatch` instead of
`./bin/cli.php` inside Rqwatch main folder:
```
ln -s /var/www/html/rqwatch/bin/cli.php /usr/local/bin/rqwatch
```

Use command option `-v` for verbose output.\
Use command option `-h` for help.

The following tools are available:

## User
```
./bin/cli.php list user

Available commands for the "user" namespace:
  user:add  Create a user
```

- **user:add**\
  Create a user.
    ```
    Usage:
      user:add [options] [--] <username> <mail>

    Arguments:
      username                   Username for the user
      mail                       Email for the user

    Options:
      -f, --first=FIRST          First name
      -s, --surname=SURNAME      Surname
      -a, --admin                Create user with admin privileges
      -l, --ldap                 Create an LDAP user
          --notifications|--no-notifications  Enable or disable notifications (default: follow user_notifications_default)
      -p, --password[=PASSWORD]  Specify user password
    ```
For instance, in order to create an admin user after Installation and Configuration use:
```
./bin/cli.php user:add -a admin admin@example.com
```

## Cron
```
./bin/cli.php list cron

Available commands for the "cron" namespace:
  cron:cleanupdb       Cleanup Database
  cron:fuzzy_cleanup   Clean expired fuzzy learn records
  cron:import_spool    Import spooled mail metadata
  cron:notifications   Notifications for stored mails
  cron:quarantine      Clean Quarantine
  cron:updatemapfiles  Update Map Files
```

- **cron:notifications**\
  This command scans the Rqwatch database for new undelivered stored mails
  and then sends notification mails to recipients, depending on the configuration.

  By default, notifications for blacklisted emails are not sent unless `-b` option
  is specified. `$notification_score` still applies with `-b`, so a blacklist that
  scores higher is only notified with `-B`, which sends blacklisted mails at any score.\
  Blacklisted emails are tracked based on Rspamd symbols.
  A symbol matching `$blacklist_symbol_patterns` (by default `RQWATCH_*_BL` or
  `RQWATCH_*_BLACKLIST`) marks that email as blacklisted.

  Users are also able to disable notifications by visiting their Profile page and
  opting out of notifications. This also applies for their aliases.

  Option `$notification_days` is the retry and catch-up window: pending notifications
  older than this many days are no longer sent. Use `0` for no limit.\
  Default is `7` days.

  Finally, config option `$notification_score` also disables notifications
  for emails having a score higher that this.\
  Default score is `50.1`.

  It is suggested that your run this command via [cron](#cron-jobs) in order for users to
  receive notifications for quarantined emails as soon as possible.
    ```
    ./bin/cli.php cron:notifications -h

    Options:
      -l, --local           Notifications for local server only
      -m, --mail            Send notification mails
      -s, --show            Show pending notifications
      -b, --blacklisted            Send notifications for blacklisted mails
      -B, --blacklisted-any-score  Send notifications for blacklisted mails at any score (implies -b)
    ```

- **cron:import_spool**\
  This command imports mail metadata that the API spooled to Redis because the
  database insert failed, and removes it from the spool once imported.

  When Rspamd posts a mail to the API and the database refuses the write - a
  deadlock, a cluster certification failure, a read-only node - the message is
  written to Quarantine as usual but its metadata is kept in Redis and the API
  answers `200` to Rspamd. This command replays it into the database.

  A database that cannot be reached at all is also spooled: the API boots
  without it, keeps the metadata in Redis and still answers `200`.

  Redis is what makes that possible, so if Redis is unavailable too - or
  `REDIS_ENABLE` is `false` - the API answers `503` or `500` and the metadata
  for that mail is lost. Rspamd's `metadata_exporter` posts once while
  scanning and does not resend, so the only record is then in Rspamd's own
  log.

  Run it with `-l` on each API server: only the server that received a mail can
  check that its raw file is still on disk. A mail whose file has gone is
  imported with `mail_stored = 0` rather than a database row pointing at a
  missing file. Without `-l` a server drains every server's spooled entries,
  which works because the import is only a database write, but the file check
  is then skipped.

  If an import fails the whole run stops and the remaining entries stay
  spooled for the next run, so nothing is lost and nothing is imported twice.

  Requires [`REDIS_ENABLE`](#redis-settings)

    ```
    ./bin/cli.php cron:import_spool -h

    Options:
      -i, --import          Import spooled entries into the database
      -b, --batch[=BATCH]   Batch size [default: 500]
      -l, --local           Only entries spooled by the local server
      -s, --show            Show spooled entries
    ```

- **cron:quarantine**\
  This command scans the Rqwatch database and cleans the Quarantine.

  Depending on the value set in .env `QUARANTINE_DAYS` (default 180),
  Rqwatch database in being searched for emails stored before that date.
  If `-d` command option is used then those emails are deleted from Quarantine
  directory (.env `QUARANTINE_DIR`) permanently. However entries remain in the database.
  A mail of this server whose quarantine directory is already gone is marked as
  not stored (logged as `already gone`).
  With `-p`, mail directories under a date past `QUARANTINE_DAYS` that no database
  row names are removed too (only with `-d`; `-s` lists them), then empty date
  directories are pruned.
    ```
    ./bin/cli.php cron:quarantine -h

    Options:
      -d, --delete          Delete entries from quarantine
      -l, --local           Clean quarantine for local server only
      -p, --prune           Prune empty directories from quarantine
      -s, --show            Show entries in quaranting pending to be deleted
    ```

- **cron:cleanupdb**\
  This command scans the Rqwatch database and cleans old entries.

  Depending on the value set in .env `DATABASE_DAYS` (default 366),
  Rqwatch database in being searched for emails stored before that date.
  If `-d` command option is used then those emails are deleted from Database.
    ```
    ./bin/cli.php cron:cleanupdb -h

    Options:
      -d, --delete          Delete entries from database
      -l, --local           Delete entries for local server only
      -s, --show            Show entries to be deleted from database
    ```

- **cron:fuzzy_cleanup**\
  This command deletes fuzzy learn records that had no hit and no added weight
  within `$fuzzy_learn_expire_days` (default 90). Rspamd has dropped their
  hashes by then, so only the Rqwatch records go.

  Needs the `db:migrate_mail_log_fuzzy_hits` migration.
    ```
    ./bin/cli.php cron:fuzzy_cleanup -h

    Options:
      -d, --delete          Delete expired records
      -l, --local           Records of the local server only
      -s, --show            Show expired records
    ```

- **cron:updatemapfiles**\
  This command scans the Rqwatch database and updates map files if needed.

  It is suggested that your run this via cron on the API servers if you run Rqwatch
  in Distributed mode.
  A map might be created/updated on one server (WEB or API) but could be requested
  from Rspamd running on another server.
    ```
    ./bin/cli.php cron:updatemapfiles -h

    Options:
      -m, --map[=MAP]       Specify map, default all maps
    ```

# Cron jobs
Some of the CLI tools provides by Rqwatch should be run via cron.\
Use `./bin/cli.php list cron` to see all available cron tools.

In `contrib/cron` you will find a template that you can put in `/etc/cron.d/rqwatch`.

The jobs run as the `rqwatch` user, not as root: it owns everything they write
(the quarantine, `logs`, `web/maps`), and a job that removes old quarantine
directories should not have more rights than the web application that fills them.

If your cron file ran them as root until now, change the user in `/etc/cron.d/rqwatch`
and give the files root may have created back to `rqwatch`, once:
```
chown -R rqwatch:rqwatch /var/www/html/rqwatch/logs /var/www/html/rqwatch/tmp /var/www/html/rqwatch/web/maps
```

It is recommended to enable the following cron jobs on all API servers,
no matter if you run Rqwatch in Distributed or Local mode.

The default cron template suggests:
```
# send mail notifications for blocked/stored mails (local only) every 5 min
*/5 * * * * rqwatch /var/www/html/rqwatch/bin/cli.php cron:notifications -m -l

# import mail metadata spooled by the API when database refused a write
# (local only, so the raw file can be verified) every 5 min
3-58/5 * * * * rqwatch /var/www/html/rqwatch/bin/cli.php cron:import_spool -i -l

# update local map files if needed every 5 min
*/5 * * * * rqwatch /var/www/html/rqwatch/bin/cli.php cron:updatemapfiles

# clean quarantine (local only) daily
01 00 * * * rqwatch /var/www/html/rqwatch/bin/cli.php cron:quarantine -d -l -p

# clean database (local only) daily
04 00 * * * rqwatch /var/www/html/rqwatch/bin/cli.php cron:cleanupdb -d -l

# delete fuzzy learn records whose hashes expired in rspamd (local only) daily
07 00 * * * rqwatch /var/www/html/rqwatch/bin/cli.php cron:fuzzy_cleanup -d -l
```
- Sends notification every 5 minutes for mails stored locally (API servers)
- Imports spooled mail metadata every 5 minutes (API servers)
- Update Map files every 5 minutes (API servers)
- Cleans Quarantine once every day for mails stored locally (API servers)
- Cleans Database once every day for mails stored locally (API servers)
- Cleans expired fuzzy learn records once every day (API servers)

Frequency can be adjusted to suite your setup.

# [Installation](INSTALL.md)
