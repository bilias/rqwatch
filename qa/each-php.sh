#!/bin/sh
# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.
#
# Runs a test harness once per supported PHP version, with $PHP set to that
# version's binary (qa/lib.sh uses it for every step), e.g.
#   sh qa/each-php.sh bash qa/unit-tests.sh -v
# QA_PHP lists the versions, default "8.4" (default_php in
# qa/find-php.sh). Each is found by qa/find-php.sh
# as phpX.Y (Debian/Ubuntu), phpXY (Remi), /opt/remi/phpXY/root/usr/bin/php or
# php, whichever reports that version; an entry that is not X.Y is a binary used
# as given (no spaces). A version not found is skipped with a warning, or
# fails the run with QA_PHP_STRICT=1; CI runs every version. Stops at the
# first failing run. Run from the project root.
set -eu

. qa/find-php.sh

binaries=
missing=
for entry in ${QA_PHP:-${default_php}}; do
	case ${entry} in
		[0-9]*.[0-9]*) php=$(find_php "${entry}") ;;
		*) php=${entry}; version=$(php_version "${php}"); [ -n "${version}" ] || php= ;;
	esac
	if [ -n "${php}" ]; then
		binaries="${binaries} ${php}"
	else
		missing="${missing} ${entry}"
	fi
done

if [ -n "${missing}" ]; then
	echo "each-php: PHP not found, not tested here:${missing}" >&2
	[ "${QA_PHP_STRICT:-0}" = 1 ] && exit 1
fi
if [ -z "${binaries}" ]; then
	echo "each-php: no PHP to run; install one or set QA_PHP" >&2
	exit 1
fi

for php in ${binaries}; do
	version=$("${php}" -r 'echo PHP_VERSION;')
	echo "=== PHP ${version} (${php}): $*"
	PHP="${php}" "$@"
done

if [ -n "${missing}" ]; then
	echo "each-php: not tested here:${missing} (CI runs every version)" >&2
fi
