#!/bin/sh

# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
#
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.

# Composer dependency check (composer-dependency-analyser), from the project
# root: composer.json must list every package and
# PHP extension the code uses, and none it does not. The scanned paths and
# the exceptions, each with its reason, are in
# qa/composer-dependency-analyser.php. The running PHP needs the extensions
# the code uses: a missing one shows as unknown functions or classes. Extra
# arguments go to composer-dependency-analyser (--verbose, --dump-usages
# symfony/mime). It runs on $PHP if set, else on the default version's PHP
# when installed, else on php (qa/find-php.sh). Exits non-zero on any finding.
set -eu

. qa/find-php.sh
php_default

version=$("${PHP}" -r 'require "vendor/autoload.php"; echo Composer\InstalledVersions::getPrettyVersion("shipmonk/composer-dependency-analyser");')
php_version=$("${PHP}" -r 'echo PHP_VERSION;')
echo "=== Composer dependencies, composer-dependency-analyser ${version}, PHP ${php_version}"
status=0
"${PHP}" vendor/bin/composer-dependency-analyser --config qa/composer-dependency-analyser.php "$@" || status=$?
if [ "${status}" -eq 0 ]; then
	echo "=== Composer dependencies: clean"
else
	echo "=== Composer dependencies: failed (exit ${status})" >&2
fi
exit "${status}"
