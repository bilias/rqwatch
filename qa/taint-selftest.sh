#!/bin/sh

# Rqwatch
# Copyright (C) 2026 Giannis Kapetanakis
#
# This Source Code Form is subject to the terms of the Mozilla Public
# License, v. 2.0. If a copy of the MPL was not distributed with this
# file, You can obtain one at http://mozilla.org/MPL/2.0/.

# Taint self-test, from the project root: Psalm's taint analysis on the
# planted probes in qa/taint-selftest/ must report exactly what their
# "// expect" markers say. A clean composer psalm-taint cannot tell a
# working setup from a broken one (a plugin or Psalm update, a lost
# @psalm-taint-escape); this can. It analyses for the same target PHP
# version as the other Psalm runs (qa/psalm-target.sh), and runs on $PHP if
# set, else on the target's PHP when installed, else on php (qa/find-php.sh).
set -eu

. qa/psalm-target.sh
. qa/find-php.sh
php_for_target "${target}"

export TMPDIR="${TMPDIR:-/var/tmp}"
dir=$(mktemp -d)
trap 'rm -rf "$dir"' EXIT
report=${dir}/report.json  # Psalm picks the format by extension

version=$("${PHP}" -r 'require "vendor/autoload.php"; echo Composer\InstalledVersions::getPrettyVersion("vimeo/psalm");')
php_version=$("${PHP}" -r 'echo PHP_VERSION;')
echo "=== Taint self-test, Psalm ${version}, PHP ${php_version}, target ${target}: qa/taint-selftest/probes.php"

# exits non-zero when it reports the probes, which it must; extra arguments
# go to psalm
"${PHP}" vendor/bin/psalm -c qa/taint-selftest/psalm.xml --taint-analysis --no-cache \
	--no-progress --report="${report}" --report-show-info=false \
	--php-version="${target}" "$@" >/dev/null || true

# prints the clean line itself, with the number of probes
status=0
"${PHP}" qa/taint-selftest.php < "${report}" || status=$?
if [ "${status}" -ne 0 ]; then
	echo "=== Taint self-test: failed (exit ${status})" >&2
fi
exit "${status}"
