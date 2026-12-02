#!/bin/sh

# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
#
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.

# Layer check (deptrac), from the project root: each directory of app/ is a
# layer that may use only the ones below it, as qa/deptrac.yaml sets out.
# What goes upward today is listed there by class. Exits non-zero on a new
# upward use, and on a listed one that no longer happens. Extra arguments go
# to deptrac. It runs on $PHP if set, else on the default version's PHP when
# installed, else on php (qa/find-php.sh). Local only (composer deptrac,
# composer static), not CI.
set -eu

. qa/find-php.sh
php_default

version=$("${PHP}" -r 'require "vendor/autoload.php"; echo Composer\InstalledVersions::getPrettyVersion("deptrac/deptrac");')
php_version=$("${PHP}" -r 'echo PHP_VERSION;')
echo "=== Layers, deptrac ${version}, PHP ${php_version}"
status=0
"${PHP}" vendor/bin/deptrac analyse --config-file=qa/deptrac.yaml --cache-file=qa/.deptrac.cache --no-progress "$@" || status=$?
if [ "${status}" -eq 0 ]; then
	echo "=== Layers: clean"
else
	echo "=== Layers: failed (exit ${status})" >&2
fi
exit "${status}"
