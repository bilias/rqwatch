# Installation

<!--ts-->
* [Installation](#installation)
   * [Setup](#setup)
   * [Requirements](#requirements)
   * [Installation](#installation-1)
      * [PHP](#php)
      * [Users and groups](#users-and-groups)
      * [Rqwatch Installation](#rqwatch-installation)
      * [Rqwatch Dependencies](#rqwatch-dependencies)
      * [PHP-FPM](#php-fpm)
      * [Web Server](#web-server)
      * [Database Server](#database-server)
      * [Database creation](#database-creation)
      * [Admin user](#admin-user)
      * [Quarantine location](#quarantine-location)
* [Upgrade](#upgrade)
* [Configuration](#configuration)
<!--te-->

## Setup
Development and production environments are primarily tested on Rocky Linux 9 (RHEL 9), using PHP 8.4, MariaDB 10.6 (or later) and Valkey 8 (Redis should be fine too); CI also tests PHP 8.5.\
However, Rqwatch should run on any system with minor adjustments, as it requires no exotic components.

## Requirements

**PHP 8.4** (8.5 is also supported; 8.3 still runs but is no longer supported or tested, and will stop working in a later release) with:

- php-fpm

- php-cli

- php-mysqlnd

- php-pdo

- php-pecl-mailparse

- php-mbstring

- php-xml

- php-ldap

- php-pecl-redis6

- php-gmp (the dependencies do not install without it; used when GeoIP support is enabled)

- glibc-gconv-extra (EL9: iconv's character sets beyond the basic ones, used to decode 8-bit mail headers in KOI8-R, Windows-125x and others; minimal installs lack it)

- composer

- git

**Rspamd 3.14.2+**

**Postfix** (or another MTA scanned by Rspamd), with long queue IDs: see [Postfix](#postfix)

## Installation
All commands below are run as root/sudo unless told otherwise.

### PHP
Enable EPEL and CodeReady Linux Builder repositories:
```
dnf install epel-release
dnf config-manager --set-enabled crb
```

We use PHP from [Remi's RPM Repository](https://blog.remirepo.net/pages/Config-en): it provides every supported PHP version,
and EL9's own PHP 8.3 has a problem with `php-pecl-mailparse`, which is required for mail parsing.

```
dnf install https://rpms.remirepo.net/enterprise/remi-release-9.rpm
dnf makecache
dnf module enable php:remi-8.4

dnf install php-fpm php-cli php-mysqlnd php-pdo \
php-pecl-mailparse php-mbstring php-xml \
php-ldap php-pecl-redis6 php-gmp composer git glibc-gconv-extra
```

For Ubuntu 24.04, which ships only PHP 8.3, use [Ondřej Surý's PPA](https://launchpad.net/~ondrej/+archive/ubuntu/php):
```
apt-get update
apt install software-properties-common
add-apt-repository ppa:ondrej/php
apt-get update
apt install git composer \
php8.4-fpm php8.4-cli php8.4-mysql php8.4-mailparse php8.4-mbstring \
php8.4-xml php8.4-ldap php8.4-redis php8.4-gmp
# make sure the CLI is 8.4 (the PPA may pull in a newer default for composer)
update-alternatives --set php /usr/bin/php8.4
```

### Users and groups
Create a group and a user for Rqwatch:
```
groupadd -r rqwatch
useradd -r -m -s /sbin/nologin -c "Rqwatch" -g rqwatch rqwatch
```

Create a group shared by Rqwatch and the web server:
```
groupadd -r rqwatch_web
usermod -G rqwatch_web rqwatch

usermod -G rqwatch_web apache
# For Ubuntu there is no apache user, only www-data
usermod -G rqwatch_web www-data
```

### Rqwatch Installation
```
cd /var/www/html
git clone https://github.com/bilias/rqwatch/

chmod 750 /var/www/html/rqwatch
chown -R root:root /var/www/html/rqwatch
chgrp rqwatch_web /var/www/html/rqwatch /var/www/html/rqwatch/web

cd rqwatch/
```

Checkout [latest Rqwatch release](https://github.com/bilias/rqwatch/releases/latest)
```
# Get latest release tagged version
git describe --tags --abbrev=0

git checkout v2.2.1
```

```
chown -R rqwatch:rqwatch tmp logs web/maps

cp .env-example .env
```
Replace every `CHANGE_ME_...` value in `.env` with a secret of your own: Rqwatch refuses to
start on a published one (see [.env Configuration file](CONFIGURE.md#env-configuration-file)).

I prefer root user as the owner for (sensitive) config files.\
rqwatch user can only read there and not make modifications.
```
chown root:rqwatch .env config/config.*
chmod 640 .env config/config.*
```

### Rqwatch Dependencies
Temporarily give write access to rqwatch user in order to create `vendor/` and `composer.lock`:
```
chown rqwatch /var/www/html/rqwatch
```
```
su - rqwatch -s /bin/bash

cd /var/www/html/rqwatch/

git config --global --add safe.directory /var/www/html/rqwatch

composer install --no-dev

composer check-platform-reqs --no-dev

composer dump-autoload -o # optional, only with OPcache enabled
```

Remove write permissions:
```
chown root /var/www/html/rqwatch
```

### PHP-FPM
```
cd /etc/php-fpm.d
# For Ubuntu
cd /etc/php/8.4/fpm/pool.d

cat <<EOF > rqwatch.conf
[rqwatch]
user = rqwatch
group = rqwatch

listen = /run/php-fpm/rqwatch.sock
; For Ubuntu
;listen = /run/php/rqwatch.sock

listen.acl_users = apache
; For Ubuntu
;listen.acl_users = www-data

listen.mode = 0660
listen.allowed_clients = 127.0.0.1
pm = dynamic
pm.max_children = 50
pm.start_servers = 5
pm.min_spare_servers = 5
pm.max_spare_servers = 35
slowlog = /var/www/html/rqwatch/logs/php-slow.log
request_slowlog_timeout = 3s
php_admin_value[error_log] = /var/www/html/rqwatch/logs/php-error.log
php_admin_flag[log_errors] = on
; errors go to the log above, never into a page. Rqwatch turns this off itself
; once it runs; here it also covers an error before that
php_admin_flag[display_errors] = off
php_value[session.save_handler] = files
php_value[session.save_path]    = /var/www/html/rqwatch/fpm/session
php_admin_flag[expose_php] = off
; adjust this depending on the maximum allowed mail size
; see postfix mailbox_size_limit/message_size_limit
php_value[post_max_size] = 64M
php_value[upload_max_filesize] = 64M
php_admin_value[memory_limit] = 128M
php_value[date.timezone]  = Europe/Athens
php_admin_value[upload_tmp_dir] = /quarantine/tmp
EOF
```
Modify `upload_tmp_dir` to match a folder inside your [QUARANTINE_DIR](/docs/CONFIGURE.md#quarantine-settings).\
See [Quarantine location](/docs/INSTALL.md#quarantine-location).

Modify `date.timezone` to match your local [timezone](https://www.php.net/manual/en/timezones.php).

```
mkdir -p /var/www/html/rqwatch/fpm/session
chown -R rqwatch:rqwatch /var/www/html/rqwatch/fpm
chmod 700 /var/www/html/rqwatch/fpm

systemctl enable --now php-fpm
# For Ubuntu
systemctl enable --now php8.4-fpm
```

### Web Server
```
dnf install httpd mod_ssl
# For Ubuntu
apt install apache2

cp /var/www/html/rqwatch/contrib/apache-rqwatch.conf /etc/httpd/conf.d/rqwatch.conf
# For Ubuntu
cp /var/www/html/rqwatch/contrib/apache-rqwatch.conf /etc/apache2/sites-available/rqwatch.conf
```
Edit `/etc/httpd/conf.d/rqwatch.conf` and define allowed IPs for `/api` and `/maps`.\
Map files contain whitelists and personal map entries; only Rspamd should be able to fetch them.\
If using Local mode (single-host) setup, then only `127.0.0.1` should be able to connect.\
If in Distributed mode, both `127.0.0.1` and Rqwatch Web Servers must be able to connect to the servers running the API (Rspamd servers).

For Ubuntu change\
`SetHandler "proxy:unix:/run/php-fpm/rqwatch.sock|fcgi://localhost"`\
to\
`SetHandler "proxy:unix:/run/php/rqwatch.sock|fcgi://localhost"`
```
systemctl enable --now httpd

# For Ubuntu
a2dissite 000-default
a2enmod rewrite
a2enmod proxy_fcgi
a2ensite rqwatch
systemctl enable --now apache2
```

### Database Server
For Distributed mode, Rqwatch connects to a remote MySQL/MariaDB server accessible by all Rqwatch servers. Galera Cluster is also supported.\
Only MariaDB client is needed:
```
dnf install mariadb
# For Ubuntu
apt install mariadb-client
```

For Local mode (single-host) setup:
```
dnf install mariadb-server
# For Ubuntu
apt install mariadb-server
```

```
systemctl enable --now mariadb
mariadb-secure-installation
```
If you are running everything on a single host, you probably need to define `bind-address=127.0.0.1` in `[mysqld]` for MySQL/MariaDB.

### Database creation
```
mysql -p -u root
```

```sql
CREATE DATABASE /*!32312 IF NOT EXISTS*/ `rqwatch` /*!40100 DEFAULT CHARACTER SET utf8mb4 */;

GRANT ALL on rqwatch.* to rqwatch@localhost identified by 'CHANGE_ME_LqdziZSMQB8sNJPXKgEcIgvLZ15IZSb7fB';
```
Don't use this dummy password, and don't forget to **update DB_ details in .env**

Initialize the database (this will also drop all tables if they were previously created):
```
mysql -p < contrib/db-init.sql
```

### Admin user
After finishing [Configuration](/docs/CONFIGURE.md) you can create an admin user with
`user:add` CLI command.\
See [CLI](/docs/CONFIGURE.md#cli) for details.

### Quarantine location
Before specifying [QUARANTINE_DIR](/docs/CONFIGURE.md#quarantine-settings) in
[.env](/docs/CONFIGURE.md#env-configuration-file) you should create a directory
that will store quarantined emails:

```
mkdir /quarantine

chown rqwatch:rqwatch /quarantine

chmod 750 /quarantine
```

It is also recommended to use a tmp folder there to avoid copying files between different filesystems.\
See `upload_tmp_dir` in [PHP-FPM](/docs/INSTALL.md#user-content-php-fpm)
```
mkdir /quarantine/tmp

chown rqwatch:rqwatch /quarantine/tmp

chmod 750 /quarantine/tmp
```

### Postfix
Rqwatch identifies each mail by its MTA queue ID. Postfix's default short queue IDs
are built from the time and the queue file's inode, so the same ID comes back:
two mails can carry it on the same day. Enable Postfix's long queue IDs, which do
not repeat:
```
postconf -e enable_long_queue_ids=yes

postfix reload
```

Rqwatch accepts both forms (letters and digits, up to 30 characters), so mails
stored before the change keep working. Since 2.1.3 a reused queue ID no longer
overwrites another mail's quarantine file either way.

# [Upgrade](/docs/UPGRADE.md)

# [Configuration](/docs/CONFIGURE.md)
You should now read [Configuration](/docs/CONFIGURE.md) to finish setup.\
Pay attention to:
- [Rspamd metadata_export](/docs/CONFIGURE.md#rspamd-metadata_export)
- [.env Configuration file](/docs/CONFIGURE.md#env-configuration-file)
- [config.local.php (and config.php) Configuration file](/docs/CONFIGURE.md#configlocalphp-and-configphp-configuration-file)
