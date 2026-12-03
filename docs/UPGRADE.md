# Upgrade

If installation has been done by git, which is the recommended way, then upgrade should
be quite easy.

**First** do the **Before upgrading** steps of the [Upgrade notes](UPGRADE_NOTES.md):
some changes must be made before the new code is installed.

First verify that you're on correct origin:
```
[rqwatch]$ git remote -v
origin	https://github.com/bilias/rqwatch/ (fetch)
origin	https://github.com/bilias/rqwatch/ (push)
```

## Update to [latest 2.x Rqwatch release](https://github.com/bilias/rqwatch/releases/latest)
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
