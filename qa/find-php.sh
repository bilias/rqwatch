# shellcheck shell=sh
# POSIX sh, as its sh callers need, though qa/lib.sh sources it from bash too:
# shellcheck disable=SC2292
# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.
#
# The PHP binary of a version, for the scripts that run a given PHP version:
# qa/each-php.sh, the PHPStan and Psalm wrappers (their target), and the
# runs that name no version (qa/lib.sh's harnesses, qa/deps.sh); sourced,
# not run, from the project root.

# the PHP version of local runs that name none: the default of QA_PHP in
# qa/each-php.sh, and Infection, coverage, fuzzing and the dependency check
default_php=8.4

# major.minor of a PHP binary, empty if it does not run
php_version() {
	"$1" -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;' 2>/dev/null || true
}

# the first binary that reports version $1, empty if none: phpX.Y
# (Debian/Ubuntu), phpXY (Remi), /opt/remi/phpXY/root/usr/bin/php or php
find_php() {
	nodot=$(echo "$1" | tr -d .)
	for candidate in "php$1" "php${nodot}" "/opt/remi/php${nodot}/root/usr/bin/php" php; do
		command -v "${candidate}" >/dev/null 2>&1 || continue
		version=$(php_version "${candidate}")
		if [ "${version}" = "$1" ]; then
			echo "${candidate}"
			return
		fi
	done
}

# $PHP for a run on PHP version $1, such as a PHPStan or Psalm target: as
# set by the caller, else that version's PHP, as CI runs each target, else
# php. For the analysis the target, not the running PHP, decides the
# results; the banners show both
php_for_target() {
	PHP="${PHP:-$(find_php "$1")}"
	PHP="${PHP:-php}"
}

# $PHP for a run that names no version: as set by the caller, else the
# default version's PHP, else php
php_default() {
	php_for_target "${default_php}"
}
