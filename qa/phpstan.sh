#!/bin/sh

# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
#
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.

# PHPStan with qa/phpstan.neon, from the project root. The target PHP
# version is phpVersion in qa/phpstan.neon, or QA_TARGET=X.Y: PHPStan has no
# option for it, so a config that includes qa/phpstan.neon sets it (its
# relative paths still resolve from qa/). It runs on $PHP if set, else on the
# target's PHP when installed, else on php (qa/find-php.sh).
# Extra arguments go to phpstan.
set -eu

. qa/find-php.sh

config=qa/phpstan.neon
if [ -n "${QA_TARGET:-}" ]; then
	case ${QA_TARGET} in
		[0-9]*.[0-9]*) ;;
		*) echo "phpstan: QA_TARGET is not a version: ${QA_TARGET}" >&2; exit 2 ;;
	esac
	target=${QA_TARGET}
	export TMPDIR="${TMPDIR:-/var/tmp}"
	dir=$(mktemp -d)
	trap 'rm -rf "${dir}"' EXIT
	config=${dir}/phpstan.neon
	id=$(echo "${target}" | awk -F. '{ printf "%d%02d00", $1, $2 }')
	printf 'includes:\n\t- %s/qa/phpstan.neon\nparameters:\n\tphpVersion: %s\n' \
		"${PWD}" "${id}" > "${config}"
else
	id=$(sed -n 's/^\tphpVersion: \([0-9]*\)$/\1/p' qa/phpstan.neon)
	if [ -z "${id}" ]; then
		echo "phpstan: no phpVersion in qa/phpstan.neon" >&2
		exit 2
	fi
	target=$(echo "${id}" | awk '{ printf "%d.%d", int($1 / 10000), int($1 / 100) % 100 }')
fi
php_for_target "${target}"

version=$("${PHP}" -r 'require "vendor/autoload.php"; echo Composer\InstalledVersions::getPrettyVersion("phpstan/phpstan");')
php_version=$("${PHP}" -r 'echo PHP_VERSION;')
echo "=== PHPStan ${version}, PHP ${php_version}, target ${target}"
status=0
"${PHP}" vendor/bin/phpstan analyse -c "${config}" --memory-limit=512M --error-format friendly "$@" || status=$?
if [ "${status}" -eq 0 ]; then
	echo "=== PHPStan: clean"
else
	echo "=== PHPStan: failed (exit ${status})" >&2
fi
exit "${status}"
