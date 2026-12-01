#!/bin/sh

# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
#
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.

# Psalm with qa/psalm.xml, from the project root, run by $PHP (default php).
# The target PHP version comes from qa/psalm-target.sh (QA_TARGET=X.Y, or
# phpVersion in qa/psalm.xml). Extra arguments go to psalm.
set -eu

PHP="${PHP:-php}"
. qa/psalm-target.sh

version=$("${PHP}" -r 'require "vendor/autoload.php"; echo Composer\InstalledVersions::getPrettyVersion("vimeo/psalm");')
php_version=$("${PHP}" -r 'echo PHP_VERSION;')
echo "=== Psalm ${version}, PHP ${php_version}, target ${target}"
status=0
"${PHP}" vendor/bin/psalm -c qa/psalm.xml --no-progress --no-cache --php-version="${target}" "$@" || status=$?
if [ "${status}" -eq 0 ]; then
	echo "=== Psalm: clean"
else
	echo "=== Psalm: failed (exit ${status})" >&2
fi
exit "${status}"
