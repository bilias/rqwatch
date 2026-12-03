# Upgrade

If installation has been done by git, which is the recommended way, then upgrade should
be quite easy.

First verify that you're on correct origin:
```
[rqwatch]$ git remote -v
origin	https://github.com/bilias/rqwatch/ (fetch)
origin	https://github.com/bilias/rqwatch/ (push)
```

## Automatic

From Rqwatch 2.x, as the `rqwatch` user:
```
su - rqwatch -s /bin/bash

cd /var/www/html/rqwatch/

git fetch --tags origin

# the newest upgrade tool
git checkout origin/master -- bin/upgrade.php

# see what the upgrade will do: it changes nothing
php bin/upgrade.php --check

# upgrade
php bin/upgrade.php
```

The upgrade goes to the latest release, or to `origin/master` on an install that follows master.
It:
- shows the **Before upgrading** steps of the [Upgrade notes](UPGRADE_NOTES.md) and asks whether
  they are done, when there are any
- gets the new code, checks the PHP requirements, installs the dependencies and runs the
  database migrations
- stops at the first command that fails and shows the commands that are left
- ends with the **After upgrading** steps, and links to the **Optional** ones

`--to=vX.Y.Z` stops at an earlier release. In distributed mode, upgrade every server.

## Manual

**First** do the **Before upgrading** steps of the [Upgrade notes](UPGRADE_NOTES.md):
some changes must be made before the new code is installed.

### Update to [latest 2.x Rqwatch release](https://github.com/bilias/rqwatch/releases/latest)
```
su - rqwatch -s /bin/bash

cd /var/www/html/rqwatch/

git fetch --tags origin

# Find the latest 2.x release tagged version
git describe --tags --abbrev=0

git checkout v2.2.1

# upgrade dependencies
composer install --no-dev

# verify php modules
composer check-platform-reqs --no-dev

# Check and perform Database updates
./bin/cli.php db:migrate

# optional, only with OPcache enabled
composer dump-autoload -o
```

Then do the **After upgrading** steps of the [Upgrade notes](UPGRADE_NOTES.md).
