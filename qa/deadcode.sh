#!/bin/sh

# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
#
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.

# Dead code report, from the project root: PHPStan with
# qa/phpstan-deadcode.neon, which is qa/phpstan.neon plus
# shipmonk/dead-code-detector. It reports unused classes, methods and
# constants, and code only the tests use; what is kept on purpose is ignored
# there, each with its reason. It analyses for qa/phpstan.neon's phpVersion
# and runs on $PHP if set, else on that version's PHP when installed, else on
# php (qa/find-php.sh). Local only (composer deadcode, composer static), not
# CI. Extra arguments go to phpstan. Exits non-zero on any finding.
set -eu

. qa/find-php.sh

id=$(sed -n 's/^\tphpVersion: \([0-9]*\)$/\1/p' qa/phpstan.neon)
if [ -z "${id}" ]; then
	echo "deadcode: no phpVersion in qa/phpstan.neon" >&2
	exit 2
fi
target=$(echo "${id}" | awk '{ printf "%d.%d", int($1 / 10000), int($1 / 100) % 100 }')
php_for_target "${target}"

version=$("${PHP}" -r 'require "vendor/autoload.php"; echo Composer\InstalledVersions::getPrettyVersion("shipmonk/dead-code-detector");')
php_version=$("${PHP}" -r 'echo PHP_VERSION;')
echo "=== Dead code, dead-code-detector ${version}, PHP ${php_version}, target ${target}"
status=0
"${PHP}" vendor/bin/phpstan analyse -c qa/phpstan-deadcode.neon --memory-limit=512M --error-format friendly "$@" || status=$?
if [ "${status}" -eq 0 ]; then
	echo "=== Dead code: clean"
else
	echo "=== Dead code: failed (exit ${status})" >&2
fi
exit "${status}"
