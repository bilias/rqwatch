#!/bin/sh

# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
#
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.

# Psalm with qa/psalm.xml, from the project root, run by $PHP (default php).
# The target PHP version is phpVersion in qa/psalm.xml, or QA_TARGET=X.Y
# (--php-version). Extra arguments go to psalm.
set -eu

PHP="${PHP:-php}"
if [ -n "${QA_TARGET:-}" ]; then
	case ${QA_TARGET} in
		[0-9]*.[0-9]*) ;;
		*) echo "psalm: QA_TARGET is not a version: ${QA_TARGET}" >&2; exit 2 ;;
	esac
	target=${QA_TARGET}
	set -- --php-version="${target}" "$@"
else
	target=$(sed -n 's/^\tphpVersion="\([0-9.]*\)"$/\1/p' qa/psalm.xml)
	if [ -z "${target}" ]; then
		echo "psalm: no phpVersion in qa/psalm.xml" >&2
		exit 2
	fi
fi

version=$("${PHP}" -r 'require "vendor/autoload.php"; echo Composer\InstalledVersions::getPrettyVersion("vimeo/psalm");')
php_version=$("${PHP}" -r 'echo PHP_VERSION;')
echo "=== Psalm ${version}, PHP ${php_version}, target ${target}"
status=0
"${PHP}" vendor/bin/psalm -c qa/psalm.xml --no-progress --no-cache "$@" || status=$?
if [ "${status}" -eq 0 ]; then
	echo "=== Psalm: clean"
else
	echo "=== Psalm: failed (exit ${status})" >&2
fi
exit "${status}"
