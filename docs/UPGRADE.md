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

The upgrade goes to the latest release, or to `origin/master` on an install that follows master.

From Rqwatch 2.x, as the owner of the Rqwatch directory: the `rqwatch` user, or root
where root owns it:
```
su - rqwatch -s /bin/bash

cd /var/www/html/rqwatch/

# get the latest upgrade tool
git fetch --tags origin
git checkout origin/master -- bin/upgrade.php

# see what the upgrade will do
php bin/upgrade.php --check

# upgrade
php bin/upgrade.php
```

**The upgrade tool**:
- shows the **Before upgrading** steps of the [Upgrade notes](UPGRADE_NOTES.md) and asks whether
  they are done, when there are any
- checks that PHP has what the new version needs, then gets the new code, installs the
  dependencies and runs the database migrations
- stops at the first command that fails; run it again, once the cause is fixed, to finish
- ends with the **After upgrading** steps, and links to the **Optional** ones

```
./bin/upgrade.php -h
  --check         only show the upgrade: versions, steps and commands
  --to=vX.Y.Z     stop at this release instead of the latest
  --remote=NAME   the git remote of Rqwatch (default: origin)
  --no-fetch      use what was fetched before, and run this copy of the tool
  --dev           install the dev packages too
  --no-dev        leave the dev packages out
                  (default: as vendor/ has them now; none for a new vendor/)
```

In distributed mode, upgrade every server (API servers first).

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
