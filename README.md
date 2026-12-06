# Rqwatch

**Rqwatch** is a quarantine and map management system for [Rspamd](https://rspamd.com),
written in PHP.

It provides an intuitive web interface to monitor all incoming emails passing through your
mail gateway, accessible to both administrators and recipient users.

An API is available to insert data from Rspamd. This API is used by the Rspamd
[Metadata Exporter](https://docs.rspamd.com/modules/metadata_exporter/) plugin to
export raw emails and Rspamd headers and symbols and store that metadata in a database.

Depending on the action taken by Rspamd and the configuration, raw emails can also
be saved in local quarantine storage to be examined and released by administrators
or recipient users, if desired.  This is particularly useful for rejected or discarded
emails, which in a default Rspamd setup would be lost, leaving the recipient unaware of them.

Additionally, an administrator can monitor all email traffic and the information
provided by Rqwatch, taking appropriate actions to improve Anti-Spam and Anti-Virus control
and minimize false positives and false negatives.

Apart from monitoring, this system can also be used as a complete map
management and distribution point for Rspamd, independent of other functionalities.

Rqwatch is able to operate in two modes:
- Local mode (single-host), where the Web and API components run on the same host
as Rspamd.
- [Distributed](docs/DISTRIBUTED.md) mode, where the API servers run on the same
hosts as Rspamd, while the Web servers (public or private) run on separate hosts.\
  In this mode, the Web servers communicate with the corresponding API servers
  to retrieve mail data and release messages as needed.

In both modes, Rspamd communicates with Rqwatch API running on the same host,
introducing only minimal overhead, without affecting Rspamd’s spam decisions or
block its operation — even if mail import fails, Rspamd keeps running as usual.

Rqwatch comes packed with a variety of [features](#features). From detailed email traffic
monitoring to actionable insights and Quarantine and maps management, Rqwatch provides administrators
with extra tools to make the most of Rspamd’s powerful anti-spam capabilities.

<!-- [[_TOC_]] -->

<!--ts-->
* [Rqwatch](#rqwatch)
* [Features](#features)
   * [Architecture](#architecture)
   * [Components](#components)
   * [Web](#web)
      * [Mail Logs and Quarantine](#mail-logs-and-quarantine)
      * [Authentication](#authentication)
      * [Access Control](#access-control)
      * [Users](#users)
      * [Aliases](#aliases)
      * [Maps](#maps)
      * [Map Hits](#map-hits)
      * [Fuzzy Learning](#fuzzy-learning)
      * [Redis Caching](#redis-caching-highly-recommended)
   * [API for Rspamd - RSPAMD API (metadata_importer)](#api-for-rspamd---rspamd-api-metadata_importer)
   * [Mail API](#mail-api)
   * [CLI](#cli)
* [<a href="docs/INSTALL.md">Installation</a>](docs/INSTALL.md)
* [<a href="docs/UPGRADE_NOTES.md">Upgrade</a>](docs/UPGRADE_NOTES.md)
* [<a href="docs/CONFIGURE.md">Configuration</a>](docs/CONFIGURE.md)
* [<a href="docs/SCREENSHOTS.md">Screenshots</a>](docs/SCREENSHOTS.md)
* [INFO](#info)
   * [Similar software](#similar-software)
   * [<a href="CHANGELOG.md">Changelog</a>](CHANGELOG.md)
   * [<a href="ROADMAP.md">Roadmap</a>](ROADMAP.md)
   * [<a href="NOTICE.md">Third-Party Software Notice</a>](NOTICE.md)
   * [<a href="LICENSE">License: Mozilla Public License Version 2.0</a>](LICENSE)
   * [Security](#security)
<!--te-->

# Features

## Architecture
- Custom MVC framework (+more than MVC)
- Router
- Authentication and Access Control middlewares per route
- Pretty URLs
- Can run either in Local mode (Web/API on same host), or [Distributed](docs/DISTRIBUTED.md)
mode (Web/API on different hosts).\
  Dedicated Mode, where Rqwatch runs separately than Rspamd could also work in theory,
however this setup has not been tested.
- Supports /subfolder in base URL
- Default config file + local override file

## Components
- Symfony components (http-foundation, router, form, mailer, console etc)
- Eloquent ORM/Query Builder for MySQL/MariaDB connection
- Twig Views
- Monolog Logging
- .env file for sensitive parameters (+ config options that are not cached)
- MaxMind GeoIP reader
- composer installation

## Web

### Mail Logs and Quarantine
All mail metadata received by Rqwatch metadata_importer API are stored in the database.

Depending on configuration, raw emails can also be stored in the local Quarantine
(on each API server).\
Web servers contact the corresponding API servers to retrieve
mail data and release messages as needed.

The following functionalities are supported:
- Search mails by filters
- Mail statistics (by filters)
- Top mail reports (by filters)
- Top Rspamd symbols reports (by filters), per action: all symbols, or local and mapped only
- Top viruses report (by filters, admin): today, yesterday, in 7 and 31 days, scan failures
  apart, with links to the mails
- Show mail metadata
- Show mail headers
- Show Rspamd symbols
- Show virus report
- Quick links for white/black lists
- Charts

If mail is stored in Quarantine:
- Show raw mail (text/html)
- Show/save mail attachments
- Notify recipient via CLI command run from cron
- Release mail (to original and/or alternate recipients)
- Password-less quarantine access from notification mails
- Track notification and release datetime
- Show Quarantined mails per day
- Learn as spam or not spam into Rspamd Fuzzy storage (admin)

Admin users have full access. Users have limited access and only to their data.

### Authentication
- Basic authentication
- Database authentication
- LDAP authentication
- OpenID Connect authentication (and RP-Initiated Logout)

### Access Control
- Admin users can read/release all emails and edit all maps
- Normal users can read/release only their emails (+ aliases) and edit their maps
- DB Admin users / LDAP Admin users / OpenID Connect Admin users
- /admin web endpoint for admins

### Users
- Add/Delete Local (DB) user
- Edit user
- Search
- Login as user
- Login throttling per IP

### Aliases
User mail aliases can be added in order for the user to have access to multiple recipient addresses.

- Add/Delete mail aliases
- Search

### Maps
The Web interface provides map management and URL endpoints for Rspamd
- Basic Maps with common fields of Rspamd multimap module (mail_from, rcpt_to, mime_from, ip)
- Combined Maps with two fields combination for custom lua plugins provided by Rqwatch
(mail_from/rcpt_to, mime_from/rcpt_to etc)
- Personal User Maps (Combined only) based on user rcpt_to address
- Custom Maps with a custom field. Can hold any type of field that Rspamd supports (asn, url, email, ip, text etc)
- Multi entry inserts
- Enable/Disable/Delete per entry per map
- Search entries
- Edit entries

Rspamd downloads map files locally from the web server and this does not put additional
stress on the database.

### Map Hits
Rqwatch records which maps and map entries matched each mail, from its Rspamd symbols.
- Map hits report: mails per map today, in 7 and 31 days, last hit, idle maps (admin)
- Outcome of a map's mails by action, released and notified, with a 31-day trend chart (admin)
- Hits and Last hit per entry, idle entries filter, and the mails of each entry
  (users for their personal maps)
- Mail detail page links each symbol to its map and entry
- Top local and mapped symbols report, by filters
- Backfill from the stored symbols of past mail

See [Map Hits](docs/CONFIGURE.md#map-hits) for setup.

### Fuzzy Learning
Admins can learn a quarantined mail as spam, or as not spam to fix a false
positive, into the Rspamd [Fuzzy storage](https://docs.rspamd.com/workers/fuzzy_storage/),
so that similar mails get a fuzzy symbol that raises or lowers their score.
- Learn/Unlearn/Add weight from the mail detail page
- Configurable lists (flag, symbol, default weight), with the weight editable on each learn
- Fuzzy page listing all learned mails and the ones that share hashes, with Unlearn
- Warning right after a learn whose content was already learned
- Learning runs on the API server that stores the mail, via the Mail API in [Distributed](docs/DISTRIBUTED.md) mode
- Learned hashes are recorded, so Unlearn removes exactly what was learned, even after the mail is purged, and keeps hashes other learned mails still share
- Fuzzy storage shared across Rspamd servers through Redis

See [Rspamd Fuzzy Learning](docs/CONFIGURE.md#rspamd-fuzzy-learning) for setup.

### Redis Caching (highly recommended)
- Session support (+ sentinel)
- Config caching
- Rspamd statistics caching
- DNS lookups caching
- Login throttling
- Spooling of mail metadata when DB refused a write

## API for Rspamd - RSPAMD API (metadata_importer)
- Mail metadata and raw email (depending on configuration) is inserted to database and local storage, using the metadata_exporter plugin of Rspamd
- Dedicated Authentication and IP RSPAMD_API access list

## Mail API
The Mail API is used in [Distributed](docs/DISTRIBUTED.md) mode, where Web components connect to it.
- Release Mail via remote API
- Get Mail via remote API
- Fuzzy learn/unlearn via remote API
- Web client validates remote API SSL/TLS
- Web client is authenticated to remote API
- Dedicated Authentication and IP access control list

## CLI
- Update map files if needed (cron)
- Mail notifications to users (cron)
- Quarantine cleanup (cron)
- Update DB schema (upgrades)
- User add
- Upgrade tool: upgrades to the latest release, or master ([How to upgrade](docs/UPGRADE_NOTES.md#how-to-upgrade))

# [Installation](docs/INSTALL.md)

# [Upgrade](docs/UPGRADE_NOTES.md)

# [Configuration](docs/CONFIGURE.md)

# [Screenshots](docs/SCREENSHOTS.md)

# INFO

## Similar software
**Rqwatch** was initially inspired by
<a href="https://mailwatch.org" target="_blank">MailWatch</a>, which is used with
<a href="https://github.com/MailScanner" target="_blank">MailScanner</a>.\
Although we wanted a similar look and functionality
(since we have used it for many years),
it's a completely different project - a rewrite without any code from there.

<a href="https://mailcow.email/" target="_blank">mailcow</a> has a quarantine system; ideas taken from there too
(<a href="https://github.com/mailcow/mailcow-dockerized/blob/master/data/conf/rspamd/local.d/metadata_exporter.conf" target="_blank">metadata_exporter</a>)\
<a href="https://github.com/sys4/rspamd-quarantine" target="_blank">rspamd-quarantine</a> (python - never used it)\
<a href="https://github.com/fedmik/rspamd-quarantine" target="_blank">rspamd-quarantine</a> (PHP - never used it)

## [Changelog](CHANGELOG.md)

## [Roadmap](ROADMAP.md)

## [Third-Party Software Notice](NOTICE.md)

## [License: Mozilla Public License Version 2.0](LICENSE)

## Security

Every push is checked with static and taint analysis, security rules, a dependency audit
and unit, integration and end-to-end tests.
[SECURITY.md](SECURITY.md) has the list, and how to report a vulnerability.
